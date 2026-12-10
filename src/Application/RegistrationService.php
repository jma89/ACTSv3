<?php

declare(strict_types=1);

namespace Acts\Application;

use Acts\Domain\StatusCalculator;
use Acts\Domain\VoucherApplier;
use Acts\Payment\FlowType;
use Acts\Payment\InitiationResult;
use Acts\Payment\PaymentGateway;
use Acts\Payment\PaymentIntent;
use Acts\Payment\PaymentResult;
use Acts\Persistence\OccurrenceRepository;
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
 * Gateway wiring (docs section 3): an OPTIONAL PaymentGateway can be injected
 * (the constructor param keeps every existing call site unchanged).
 * initiatePayment() builds the PaymentIntent from the open invoice's
 * remaining balance; settleGatewayPayment() records a VERIFIED PaymentResult
 * with idempotency on (gateway_name, gateway_tx_id); refundViaGateway()
 * guards first, then moves the money, then records the signed refund.
 *
 * Money is integer cents in this layer; DECIMAL(10,2) only at the DB boundary.
 */
final class RegistrationService
{
    private SlotRepository $slots;
    private OccurrenceRepository $occurrences;

    public function __construct(
        private readonly PDO $db,
        private readonly ?PaymentGateway $gateway = null,
    ) {
        $this->slots = new SlotRepository($db);
        $this->occurrences = new OccurrenceRepository($db);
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
            $baseCents = $this->occurrences->priceCents($occurrenceId); // throws when missing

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
     * Begin a gateway payment for the registration's open invoice: builds the
     * PaymentIntent from the invoice's REMAINING balance (and the profile's
     * name/email - never card data) and delegates to the injected gateway.
     *
     * The returned InitiationResult carries where to POST the form token;
     * the customer completes the payment on the processor's hosted page, and
     * the verified result comes back through settleGatewayPayment(). Flow
     * negotiation via system_properties lives in the Web layer
     * (Acts\Web\PaymentFlowController + FlowNegotiator, docs section 3);
     * this service is Redirect-only by design.
     *
     * @throws \RuntimeException when no gateway is configured, the
     *         registration has no invoice, or the invoice is already settled
     */
    public function initiatePayment(int $registrationId, string $returnUrl, ?string $cancelUrl = null): InitiationResult
    {
        if ($this->gateway === null) {
            throw new \RuntimeException('no payment gateway configured');
        }

        $st = $this->db->prepare("SELECT id, amount_due, amount_paid FROM invoices WHERE registration_id = ? AND status <> 'void'");
        $st->execute([$registrationId]);
        $inv = $st->fetch();
        if ($inv === false) {
            throw new \RuntimeException("registration {$registrationId} has no invoice");
        }

        $remaining = SlotRepository::cents($inv['amount_due']) - SlotRepository::cents($inv['amount_paid']);
        if ($remaining <= 0) {
            throw new \RuntimeException("invoice for registration {$registrationId} is already settled");
        }

        $st = $this->db->prepare(
            'SELECT o.name AS occurrence_name, p.first_name, p.last_name, p.email
               FROM registrations r
               JOIN occurrences o ON o.id = r.occurrence_id
               LEFT JOIN profiles p ON p.id = r.profile_id
              WHERE r.id = ?'
        );
        $st->execute([$registrationId]);
        $ctx = (array) $st->fetch();

        // Customer prefill: names/email only - never card data.
        $customer = [];
        if (($ctx['first_name'] ?? null) !== null) {
            $customer['firstName'] = (string) $ctx['first_name'];
            $customer['lastName']  = (string) $ctx['last_name'];
        }
        if (($ctx['email'] ?? null) !== null) {
            $customer['email'] = (string) $ctx['email'];
        }

        $occName     = (string) ($ctx['occurrence_name'] ?? '');
        $description = $occName !== '' ? "{$occName} (registration {$registrationId})" : "Registration {$registrationId}";

        $intent = new PaymentIntent(
            amountCents: $remaining,
            orderDescription: $description,
            invoiceNumber: (string) $inv['id'],
            returnUrl: $returnUrl,
            cancelUrl: $cancelUrl,
            customer: $customer,
        );

        return $this->gateway->initiate($intent, FlowType::Redirect);
    }

    /**
     * Record a VERIFIED gateway payment (docs section 3). The caller obtains
     * the PaymentResult from gateway->handleResponse()/handleWebhook() -
     * which verify the processor's signature/hash BEFORE trusting anything -
     * and hands the approved result here.
     *
     * Idempotent on (gateway_name, gateway_tx_id): the return URL and a
     * webhook may both arrive; the second is a no-op (UNIQUE KEY
     * uq_pay_gateway_tx is the final arbiter under concurrency). Recording
     * itself is the standard recordMoney core - invoice update, status
     * recompute, FIFO deposit timestamp, history, signed payments row,
     * balanced ledger entries, slot rebalance - in one transaction.
     */
    public function settleGatewayPayment(int $registrationId, PaymentResult $result): void
    {
        if ($this->gateway === null) {
            throw new \RuntimeException('no payment gateway configured');
        }
        if (!$result->approved) {
            throw new \RuntimeException('refusing to settle a non-approved payment result');
        }
        if ($result->amountCents <= 0) {
            throw new \InvalidArgumentException('settled amount must be positive cents');
        }

        $gatewayName = $this->gateway->name();
        $last4 = $result->cardLast4 === null ? null : substr($result->cardLast4, -4);

        $this->runInTransaction(function () use ($registrationId, $result, $gatewayName, $last4): void {
            $st = $this->db->prepare('SELECT COUNT(*) FROM payments WHERE gateway_name = ? AND gateway_tx_id = ?');
            $st->execute([$gatewayName, $result->gatewayTxId]);
            if ((int) $st->fetchColumn() > 0) {
                return; // the second arrival of the same gateway transaction
            }

            try {
                $this->recordMoney(
                    registrationId: $registrationId,
                    deltaCents: $result->amountCents,
                    method: 'cc',
                    gatewayTxId: $result->gatewayTxId,
                    gatewayName: $gatewayName,
                    ledgerEntries: [
                        ['cash', $result->amountCents, 'payment'],
                        ['receivable', -$result->amountCents, 'payment'],
                    ],
                    at: null,
                    cardLast4: $last4,
                );
            } catch (\PDOException $e) {
                if (($e->errorInfo[1] ?? null) === 1062) {
                    return; // concurrent duplicate arrival - the unique key made it a no-op
                }
                throw $e;
            }
        });
    }

    /**
     * Refund through the gateway, then record the signed refund row (handover
     * §4 item 10: negative payments row, exact-reversal ledger posting,
     * anchored to the refund's OWN gateway tx id).
     *
     * Order of operations: guards run first, then the gateway moves the money,
     * then the DB records it. The pre-checks make the common failure modes
     * throw BEFORE any money moves; a successful gateway refund whose DB
     * record later fails would leave an unrecorded refund (reconcile via the
     * gateway tx id) - accepted for the deliberately-boring architecture.
     */
    public function refundViaGateway(int $registrationId, int $cents, string $gatewayTxId): void
    {
        if ($this->gateway === null) {
            throw new \RuntimeException('no payment gateway configured');
        }
        if ($cents <= 0) {
            throw new \InvalidArgumentException('refund amount must be positive cents');
        }

        // Guard 1: the original payment belongs to this registration.
        $st = $this->db->prepare(
            'SELECT COUNT(*) FROM payments p JOIN invoices i ON i.id = p.invoice_id
              WHERE p.gateway_tx_id = ? AND i.registration_id = ?'
        );
        $st->execute([$gatewayTxId, $registrationId]);
        if ((int) $st->fetchColumn() === 0) {
            throw new \RuntimeException("no payment {$gatewayTxId} for registration {$registrationId}");
        }

        // Guard 2: never call the gateway for a refund the DB would reject -
        // a successful gateway refund followed by a rejected DB record would
        // strand an unrecorded refund.
        $st = $this->db->prepare('SELECT amount_paid FROM registrations WHERE id = ?');
        $st->execute([$registrationId]);
        $paid = $st->fetchColumn();
        if ($paid === false || SlotRepository::cents($paid) - $cents < 0) {
            throw new \RuntimeException("over-refund on registration {$registrationId}");
        }

        // Move the money (external call), then record it (local transaction).
        $refund = $this->gateway->refund($gatewayTxId, SlotRepository::money($cents));
        if (!$refund->success) {
            throw new \RuntimeException('gateway refund failed: ' . $refund->reason);
        }

        $this->refund($registrationId, $cents, 'cc', $refund->gatewayTxId, $this->gateway->name());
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
        ?string $cardLast4 = null,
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

        $deposit   = $this->occurrences->effectiveDepositCents((int) $reg['occurrence_id']);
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

        // Signed: payments positive, refunds negative. Metadata only - never PAN/CVV;
        // card_last4 only as returned by the gateway.
        $db->prepare(
            'INSERT INTO payments (profile_id, invoice_id, amount, method, gateway_name, gateway_tx_id, card_last4)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([(int) $reg['profile_id'], $invoiceId, SlotRepository::money($deltaCents), $method, $gatewayName, $gatewayTxId, $cardLast4]);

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
