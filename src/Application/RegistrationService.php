<?php

declare(strict_types=1);

namespace Acts\Application;

use Acts\Domain\StatusCalculator;
use Acts\Domain\VoucherApplier;
use Acts\Persistence\SlotRepository;
use PDO;

/**
 * Application service for the registration money flow
 * (docs/slot-waitlist-payments.md, sections 1-4):
 *
 *   register -> issue invoice -> pay / redeem voucher / refund
 *     -> status recompute -> slot rebalance, all in one transaction.
 *
 * Conventions (confirmed with owner 2026-12-01; handover "known loose ends"):
 * - Every registration gets its single open invoice at registration time;
 *   exactly one non-void invoice per registration, discounts later adjust
 *   amount_due. A payment seconds after registering always has an anchor.
 * - Refunds are stored as payments rows with a NEGATIVE amount (signed);
 *   their ledger posting is the exact reversal of the payment
 *   (receivable +X, cash -X). There is no 'refund' ledger entry type.
 *
 * Money is integer cents in this layer; DECIMAL(10,2) only at the DB boundary.
 */
final class RegistrationService
{
    private SlotRepository $slots;

    public function __construct(private readonly PDO $db)
    {
        $this->slots = new SlotRepository($db);
    }

    /**
     * Create an unpaid registration for (profile, occurrence) and issue its
     * single open invoice for the undiscounted base - today the occurrence
     * price; option selections are added to the base when that milestone lands.
     *
     * @return int new registration id
     */
    public function register(int $profileId, int $occurrenceId): int
    {
        return $this->runInTransaction(function () use ($profileId, $occurrenceId): int {
            $st = $this->db->prepare('SELECT price FROM occurrences WHERE id = ?');
            $st->execute([$occurrenceId]);
            $price = $st->fetchColumn();
            if ($price === false) {
                throw new \RuntimeException("occurrence {$occurrenceId} not found");
            }
            $baseCents = SlotRepository::cents($price);

            $st = $this->db->prepare('SELECT id FROM registrations WHERE profile_id = ? AND occurrence_id = ?');
            $st->execute([$profileId, $occurrenceId]);
            if ($st->fetchColumn() !== false) {
                throw new \RuntimeException("profile {$profileId} is already registered for occurrence {$occurrenceId}");
            }

            $this->db->prepare(
                'INSERT INTO registrations (profile_id, occurrence_id, status, amount_owed, amount_paid)
                 VALUES (?, ?, "unpaid", ?, 0)'
            )->execute([$profileId, $occurrenceId, SlotRepository::money($baseCents)]);
            $registrationId = (int) $this->db->lastInsertId();

            // Invoice issuance policy: issued now, so every later payment and
            // every discount adjustment has exactly one invoice to act on.
            $this->db->prepare('INSERT INTO invoices (registration_id, amount_due, amount_paid) VALUES (?, ?, 0)')
                ->execute([$registrationId, SlotRepository::money($baseCents)]);

            return $registrationId;
        });
    }

    /**
     * Record a payment of $cents (> 0) against the registration's invoice.
     * Ledger: `cash +X / receivable -X` (docs section 7).
     *
     * @param \DateTimeImmutable|null $at as-of timestamp; null = now (deterministic tests)
     */
    public function pay(
        int $registrationId,
        int $cents,
        string $method,
        string $gatewayTxId,
        ?string $gatewayName = null,
        ?\DateTimeImmutable $at = null,
    ): void {
        if ($cents <= 0) {
            throw new \InvalidArgumentException('payment amount must be positive cents');
        }

        $this->runInTransaction(function () use ($registrationId, $cents, $method, $gatewayTxId, $gatewayName, $at): void {
            $this->recordMoney(
                registrationId: $registrationId,
                deltaCents: $cents,
                method: $method,
                gatewayTxId: $gatewayTxId,
                gatewayName: $gatewayName,
                ledgerEntries: [
                    ['cash', $cents, 'payment'],
                    ['receivable', -$cents, 'payment'],
                ],
                at: $at,
            );
        });
    }

    /**
     * Refund $cents (> 0): the exact accounting reversal of a payment.
     * Stored as a payments row with a negative amount; ledger posts
     * `receivable +X / cash -X` (docs section 7).
     */
    public function refund(
        int $registrationId,
        int $cents,
        string $method,
        string $gatewayTxId,
        ?string $gatewayName = null,
        ?\DateTimeImmutable $at = null,
    ): void {
        if ($cents <= 0) {
            throw new \InvalidArgumentException('refund amount must be positive cents');
        }

        $this->runInTransaction(function () use ($registrationId, $cents, $method, $gatewayTxId, $gatewayName, $at): void {
            $this->recordMoney(
                registrationId: $registrationId,
                deltaCents: -$cents,
                method: $method,
                gatewayTxId: $gatewayTxId,
                gatewayName: $gatewayName,
                ledgerEntries: [
                    ['receivable', $cents, 'refund'],
                    ['cash', -$cents, 'refund'],
                ],
                at: $at,
            );
        });
    }

    /**
     * Redeem voucher credit against the registration's invoice.
     *
     * applied = min(voucher balance, invoice remaining, max_per_registration ?? inf)
     * (docs section 4). The scope check, voucher balance update, voucher_invoices
     * row and the money movement happen in one transaction; ledger posts
     * `voucher_liability +A / receivable -A`. Any uncovered remainder stays
     * payable by the registrant.
     */
    public function redeemVoucher(
        int $registrationId,
        int $voucherId,
        string $gatewayTxId,
        ?\DateTimeImmutable $at = null,
    ): void {
        $this->runInTransaction(function () use ($registrationId, $voucherId, $gatewayTxId, $at): void {
            $now = ($at ?? new \DateTimeImmutable())->format('Y-m-d H:i:s');

            $st = $this->db->prepare('SELECT * FROM vouchers WHERE id = ? FOR UPDATE');
            $st->execute([$voucherId]);
            $vou = $st->fetch();
            if ($vou === false) {
                throw new \RuntimeException("voucher {$voucherId} not found");
            }

            $st = $this->db->prepare(
                'SELECT o.id AS occurrence_id, o.event_id
                   FROM registrations r JOIN occurrences o ON o.id = r.occurrence_id
                  WHERE r.id = ?'
            );
            $st->execute([$registrationId]);
            $target = $st->fetch();
            if ($target === false) {
                throw new \RuntimeException("registration {$registrationId} not found");
            }

            // Listed occurrences are only consulted when all_occurrences = 0.
            $listed = [];
            if ((int) $vou['all_occurrences'] !== 1) {
                $st = $this->db->prepare('SELECT occurrence_id FROM voucher_occurrences WHERE voucher_id = ?');
                $st->execute([$voucherId]);
                $listed = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            }

            if (!(new VoucherApplier())->isApplicableToOccurrence(
                (string) $vou['status'],
                $vou['expires_at'] === null ? null : (string) $vou['expires_at'],
                (int) $vou['event_id'],
                (int) $vou['all_occurrences'] === 1,
                $listed,
                (int) $target['event_id'],
                (int) $target['occurrence_id'],
                $now,
            )) {
                throw new \RuntimeException("voucher {$voucherId} cannot be applied to this occurrence (status, expiry or scope)");
            }

            $st = $this->db->prepare(
                "SELECT id, amount_due - amount_paid AS remaining
                   FROM invoices
                  WHERE registration_id = ? AND status <> 'void'"
            );
            $st->execute([$registrationId]);
            $inv = $st->fetch();
            if ($inv === false) {
                throw new \RuntimeException("registration {$registrationId} has no invoice");
            }

            $applied = (new VoucherApplier())->computeAppliedAmount(
                SlotRepository::cents($vou['balance']),
                SlotRepository::cents($inv['remaining']),
                $vou['max_per_registration'] === null ? null : SlotRepository::cents($vou['max_per_registration']),
            );
            if ($applied <= 0) {
                throw new \RuntimeException('voucher has no balance to apply (or the invoice is settled)');
            }

            $newBalance = SlotRepository::cents($vou['balance']) - $applied;
            $this->db->prepare(
                'UPDATE vouchers
                    SET balance     = ?,
                        status      = IF(? = 0, "redeemed", status),
                        redeemed_at = IF(? = 0, ?, redeemed_at)
                  WHERE id = ?'
            )->execute([SlotRepository::money($newBalance), $newBalance, $newBalance, $now, $voucherId]);

            $this->db->prepare('INSERT INTO voucher_invoices (voucher_id, invoice_id, amount_applied) VALUES (?, ?, ?)')
                ->execute([$voucherId, $inv['id'], SlotRepository::money($applied)]);

            $this->recordMoney(
                registrationId: $registrationId,
                deltaCents: $applied,
                method: 'voucher',
                gatewayTxId: $gatewayTxId,
                gatewayName: null,
                ledgerEntries: [
                    ['voucher_liability', $applied, 'voucher redemption', $voucherId],
                    ['receivable', -$applied, 'voucher redemption'],
                ],
                at: $at,
            );
        });
    }

    /**
     * Money-movement core (extracted from the CampSeasonFlowTest fixture):
     * registration + invoice update, status recompute preserving the FIFO
     * deposit timestamp, status history, signed payments row, ledger posting
     * and slot rebalance. The caller must hold an open transaction; the
     * rebalance joins it (docs section 1: everything in one transaction).
     *
     * @param list<array{0: string, 1: int, 2: string, 3?: int|null}> $ledgerEntries [type, cents, memo, voucherId?]
     */
    private function recordMoney(
        int $registrationId,
        int $deltaCents,
        string $method,
        string $gatewayTxId,
        ?string $gatewayName,
        array $ledgerEntries,
        ?\DateTimeImmutable $at,
    ): void {
        $db = $this->db;
        $now = ($at ?? new \DateTimeImmutable())->format('Y-m-d H:i:s');

        $st = $db->prepare('SELECT * FROM registrations WHERE id = ? FOR UPDATE');
        $st->execute([$registrationId]);
        $reg = $st->fetch();
        if ($reg === false) {
            throw new \RuntimeException("registration {$registrationId} not found");
        }

        $st = $db->prepare("SELECT id FROM invoices WHERE registration_id = ? AND status <> 'void'");
        $st->execute([$registrationId]);
        $invoiceId = $st->fetchColumn();
        if ($invoiceId === false) {
            throw new \RuntimeException("registration {$registrationId} has no invoice");
        }

        $paid = SlotRepository::cents($reg['amount_paid']) + $deltaCents;
        if ($paid < 0) {
            throw new \RuntimeException("over-refund on registration {$registrationId}");
        }

        $deposit   = $this->effectiveDepositCents((int) $reg['occurrence_id']);
        $calc      = new StatusCalculator();
        $newStatus = $calc->calculate($paid, $deposit, SlotRepository::cents($reg['amount_owed']));

        $depositPaidAt = $reg['deposit_paid_at'];
        if ($calc->isSlotQualified($paid, $deposit)) {
            $depositPaidAt ??= $now; // keep the FIRST qualification time (FIFO key)
        } else {
            $depositPaidAt = null;   // lost qualification (refund below deposit)
        }

        $db->prepare('UPDATE registrations SET amount_paid = ?, status = ?, deposit_paid_at = ? WHERE id = ?')
            ->execute([SlotRepository::money($paid), $newStatus->value, $depositPaidAt, $registrationId]);

        $db->prepare(
            'INSERT INTO registration_status_history (registration_id, from_status, to_status, reason)
             VALUES (?, ?, ?, ?)'
        )->execute([$registrationId, $reg['status'], $newStatus->value, $deltaCents > 0 ? 'payment' : 'refund']);

        $db->prepare(
            'UPDATE invoices
                SET amount_paid = amount_paid + ?,
                    status      = IF(amount_paid + ? >= amount_due, "paid", "open")
              WHERE id = ?'
        )->execute([SlotRepository::money($deltaCents), SlotRepository::money($deltaCents), $invoiceId]);

        // Signed: payments positive, refunds negative. Metadata only - never PAN/CVV.
        $db->prepare(
            'INSERT INTO payments (profile_id, invoice_id, amount, method, gateway_name, gateway_tx_id)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([(int) $reg['profile_id'], $invoiceId, SlotRepository::money($deltaCents), $method, $gatewayName, $gatewayTxId]);

        // Derived entries only: every set is balanced by construction (zero-sum rule).
        $insert = $db->prepare(
            'INSERT INTO ledger_entries (entry_type, registration_id, invoice_id, voucher_id, amount, memo)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($ledgerEntries as $entry) {
            $insert->execute([$entry[0], $registrationId, $invoiceId, $entry[3] ?? null, SlotRepository::money($entry[1]), $entry[2]]);
        }

        $this->slots->rebalance((int) $reg['occurrence_id']); // joins this transaction
    }

    /** Effective deposit = COALESCE(occurrence.deposit_override, event.deposit_default). */
    private function effectiveDepositCents(int $occurrenceId): int
    {
        $st = $this->db->prepare(
            'SELECT COALESCE(o.deposit_override, e.deposit_default)
               FROM occurrences o JOIN events e ON e.id = o.event_id
              WHERE o.id = ?'
        );
        $st->execute([$occurrenceId]);
        return SlotRepository::cents($st->fetchColumn());
    }

    /** @template T @param callable(): T $work @return T */
    private function runInTransaction(callable $work): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
