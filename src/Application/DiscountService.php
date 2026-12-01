<?php

declare(strict_types=1);

namespace Acts\Application;

use Acts\Domain\DiscountCalculator;
use Acts\Domain\StatusCalculator;
use Acts\Persistence\SlotRepository;
use PDO;

/**
 * Application service for discount application (docs/slot-waitlist-payments.md,
 * section 5).
 *
 * apply()    scope + limit checks, then condition evaluation (all AND-ed via
 *            DiscountConditionEvaluator); a manual_approval condition routes to
 *            a pending row (no financial effect), otherwise immediate apply.
 * approve()  flips a pending row to applied - the registrar's decision; the
 *            relational conditions are NOT re-evaluated (the approval is the
 *            override), scope + limits still are. Recomputes owed against the
 *            undiscounted base, adjusts the invoice, posts
 *            `discount +D / receivable -D`, recomputes status and rebalances.
 * reject()   flips a pending row to rejected; no financial effect. The
 *            decider is recorded in approved_by_account_id/approved_at as the
 *            decision audit (there is no separate rejected_by column).
 * remove()   deletes an applied row, recomputes owed, posts the exact ledger
 *            reversal (`receivable +D / discount -D`) and decrements uses.
 *
 * Every operation runs in one transaction with the registration and discount
 * rows locked. One registration_discounts row per (registration, discount):
 * any existing row blocks a new application (a rejected discount cannot be
 * retried - out of scope for now). Money is integer cents in this layer.
 */
final class DiscountService
{
    private SlotRepository $slots;

    public function __construct(private readonly PDO $db)
    {
        $this->slots = new SlotRepository($db);
    }

    /** Apply a discount: immediate, or pending when manual_approval is required. */
    public function apply(int $registrationId, int $discountId): void
    {
        $this->runInTransaction(function () use ($registrationId, $discountId): void {
            [$reg, $occ, $disc] = $this->loadLocked($registrationId, $discountId);
            $this->assertScopeAndLimits($disc, (int) $occ['event_id'], (int) $occ['id']);

            $conditions = $this->conditionsOf($discountId);
            $eval = new DiscountConditionEvaluator($this->db);
            foreach ($conditions as $c) {
                if ($c['condition_type'] === 'manual_approval') {
                    continue; // a workflow, not an evaluation
                }
                $params = $c['params'] === null ? [] : (json_decode((string) $c['params'], true) ?? []);
                $met = match ($c['condition_type']) {
                    'sibling_registration' => $eval->siblingRegistration((int) $reg['profile_id'], (int) $occ['id'], $params),
                    'other_occurrence_registration' => $eval->otherOccurrenceRegistration((int) $reg['profile_id'], (int) $occ['id']),
                    default => throw new \RuntimeException("unknown condition type: {$c['condition_type']}"),
                };
                if (!$met) {
                    throw new \RuntimeException("discount condition not met: {$c['condition_type']}");
                }
            }

            $this->assertNoExistingRow($registrationId, $discountId);

            if ($this->hasCondition($conditions, 'manual_approval')) {
                // Pending: no owed change, no uses, no ledger until a decision.
                $this->insertRow($registrationId, $discountId, 'pending_approval', null, 0);
                return;
            }

            $this->applyNow($registrationId, $discountId, $reg, $occ, $disc, null);
        });
    }

    /** Registrar approves a pending application. */
    public function approve(int $registrationId, int $discountId, int $accountId): void
    {
        $this->runInTransaction(function () use ($registrationId, $discountId, $accountId): void {
            [$reg, $occ, $disc] = $this->loadLocked($registrationId, $discountId);
            $this->assertScopeAndLimits($disc, (int) $occ['event_id'], (int) $occ['id']);

            $row = $this->findRow($registrationId, $discountId);
            if ($row === null || $row['status'] !== 'pending_approval') {
                throw new \RuntimeException('no pending approval for this registration/discount');
            }

            $this->applyNow($registrationId, $discountId, $reg, $occ, $disc, $accountId);
        });
    }

    /** Registrar rejects a pending application. No financial effect. */
    public function reject(int $registrationId, int $discountId, int $accountId): void
    {
        $this->runInTransaction(function () use ($registrationId, $discountId, $accountId): void {
            $this->loadLocked($registrationId, $discountId);

            $row = $this->findRow($registrationId, $discountId);
            if ($row === null || $row['status'] !== 'pending_approval') {
                throw new \RuntimeException('no pending approval for this registration/discount');
            }

            // approved_by/at double as the decision audit (who decided, when).
            $this->db->prepare(
                'UPDATE registration_discounts
                    SET status = "rejected", approved_by_account_id = ?, approved_at = NOW()
                  WHERE id = ?'
            )->execute([$accountId, $row['id']]);
        });
    }

    /** Remove an applied discount: owed rises back, ledger reversed, uses decremented. */
    public function remove(int $registrationId, int $discountId): void
    {
        $this->runInTransaction(function () use ($registrationId, $discountId): void {
            [, $occ] = $this->loadLocked($registrationId, $discountId);

            $row = $this->findRow($registrationId, $discountId);
            if ($row === null || $row['status'] !== 'applied') {
                throw new \RuntimeException('only an applied discount can be removed');
            }

            $reversedCents = SlotRepository::cents($row['applied_amount']);
            $this->db->prepare('DELETE FROM registration_discounts WHERE id = ?')->execute([$row['id']]);
            $this->db->prepare('UPDATE discounts SET uses = uses - 1 WHERE id = ?')->execute([$discountId]);

            // Exact reversal of the apply posting (docs section 7).
            $st = $this->db->prepare("SELECT id FROM invoices WHERE registration_id = ? AND status <> 'void'");
            $st->execute([$registrationId]);
            $invoiceId = $st->fetchColumn();
            $ins = $this->db->prepare('INSERT INTO ledger_entries (entry_type, registration_id, invoice_id, amount, memo) VALUES (?, ?, ?, ?, ?)');
            $ins->execute(['receivable', $registrationId, $invoiceId === false ? null : $invoiceId, SlotRepository::money($reversedCents), 'discount removed']);
            $ins->execute(['discount', $registrationId, $invoiceId === false ? null : $invoiceId, SlotRepository::money(-$reversedCents), 'discount removed']);

            $this->recomputeOwed($registrationId, (int) $occ['id'], 'discount_removed');
        });
    }

    /* ------------------------------------------------------ internals */

    /**
     * Flip/insert the row to applied with its base-anchored snapshot, bump
     * uses, post `discount +D / receivable -D`, then recompute owed/status.
     * Caller holds the transaction and the row locks.
     */
    private function applyNow(int $registrationId, int $discountId, array $reg, array $occ, array $disc, ?int $accountId): void
    {
        $db = $this->db;

        $baseCents = SlotRepository::cents($occ['price']);
        // Snapshot against the undiscounted base (base-anchored rule).
        $snapshotCents = match ($disc['discount_type']) {
            'percent' => intdiv($baseCents * (int) round((float) $disc['discount_value']), 100),
            'amount' => SlotRepository::cents($disc['discount_value']),
        };

        $row = $this->findRow($registrationId, $discountId);
        if ($row !== null) {
            // The pending row created by apply() for manual_approval.
            $db->prepare(
                'UPDATE registration_discounts
                    SET status = "applied", approved_by_account_id = ?, approved_at = NOW(), applied_amount = ?
                  WHERE id = ?'
            )->execute([$accountId, SlotRepository::money($snapshotCents), $row['id']]);
        } else {
            $this->insertRow($registrationId, $discountId, 'applied', $accountId, $snapshotCents);
        }

        $db->prepare('UPDATE discounts SET uses = uses + 1 WHERE id = ?')->execute([$discountId]);

        // Ledger: discount +D / receivable -D (docs section 7).
        $st = $db->prepare("SELECT id FROM invoices WHERE registration_id = ? AND status <> 'void'");
        $st->execute([$registrationId]);
        $invoiceId = $st->fetchColumn();
        $ins = $db->prepare('INSERT INTO ledger_entries (entry_type, registration_id, invoice_id, amount, memo) VALUES (?, ?, ?, ?, ?)');
        $ins->execute(['discount', $registrationId, $invoiceId === false ? null : $invoiceId, SlotRepository::money($snapshotCents), 'discount applied']);
        $ins->execute(['receivable', $registrationId, $invoiceId === false ? null : $invoiceId, SlotRepository::money(-$snapshotCents), 'discount applied']);

        $this->recomputeOwed($registrationId, (int) $occ['id'], 'discount_applied');
    }

    /**
     * Recompute owed from the undiscounted base and the currently applied rows,
     * adjust registration + invoice, recompute status (history on transition
     * only) and rebalance. Caller holds the transaction.
     */
    private function recomputeOwed(int $registrationId, int $occurrenceId, string $historyReason): void
    {
        $db = $this->db;

        $st = $db->prepare('SELECT price FROM occurrences WHERE id = ?');
        $st->execute([$occurrenceId]);
        $baseCents = SlotRepository::cents($st->fetchColumn());

        $newOwed = (new DiscountCalculator())->owedCents($baseCents, $this->appliedDiscountsOf($registrationId));

        $st = $db->prepare('SELECT * FROM registrations WHERE id = ? FOR UPDATE');
        $st->execute([$registrationId]);
        $reg = $st->fetch();

        if ($newOwed === SlotRepository::cents($reg['amount_owed'])) {
            return; // nothing changed (e.g. a discount that truncates to zero)
        }

        $db->prepare('UPDATE registrations SET amount_owed = ? WHERE id = ?')
            ->execute([SlotRepository::money($newOwed), $registrationId]);

        // Invoice: due tracks owed. The status is computed in PHP - a
        // same-statement reference to amount_due would see the OLD value.
        $st = $db->prepare("SELECT id FROM invoices WHERE registration_id = ? AND status <> 'void'");
        $st->execute([$registrationId]);
        $invoiceId = $st->fetchColumn();
        if ($invoiceId !== false) {
            $paidCents = SlotRepository::cents($reg['amount_paid']);
            $db->prepare('UPDATE invoices SET amount_due = ?, status = ? WHERE id = ?')
                ->execute([SlotRepository::money($newOwed), $paidCents >= $newOwed ? 'paid' : 'open', $invoiceId]);
        }

        // Status recompute (fully_paid depends on owed); history only on transition.
        $deposit = $this->effectiveDepositCents((int) $reg['occurrence_id']);
        $status = (new StatusCalculator())->calculate(SlotRepository::cents($reg['amount_paid']), $deposit, $newOwed);
        if ($status->value !== $reg['status']) {
            $db->prepare('UPDATE registrations SET status = ? WHERE id = ?')
                ->execute([$status->value, $registrationId]);
            $db->prepare(
                'INSERT INTO registration_status_history (registration_id, from_status, to_status, reason)
                 VALUES (?, ?, ?, ?)'
            )->execute([$registrationId, $reg['status'], $status->value, $historyReason]);
        }

        $this->slots->rebalance((int) $reg['occurrence_id']); // joins this transaction
    }

    /** Currently applied discounts of a registration, in domain form. */
    private function appliedDiscountsOf(int $registrationId): array
    {
        $st = $this->db->prepare(
            'SELECT d.discount_type, d.discount_value
               FROM registration_discounts rd JOIN discounts d ON d.id = rd.discount_id
              WHERE rd.registration_id = ? AND rd.status = "applied"'
        );
        $st->execute([$registrationId]);

        return array_map(
            static fn (array $row): array => [
                'type' => $row['discount_type'],
                // percent: value IS the percentage; amount: value is dollars.
                'value' => $row['discount_type'] === 'percent'
                    ? (int) round((float) $row['discount_value'])
                    : SlotRepository::cents($row['discount_value']),
            ],
            $st->fetchAll(PDO::FETCH_ASSOC),
        );
    }

    /** @return array{0: array, 1: array, 2: array} registration, occurrence, discount (rows locked) */
    private function loadLocked(int $registrationId, int $discountId): array
    {
        $db = $this->db;

        $st = $db->prepare('SELECT * FROM registrations WHERE id = ? FOR UPDATE');
        $st->execute([$registrationId]);
        $reg = $st->fetch();
        if ($reg === false) {
            throw new \RuntimeException("registration {$registrationId} not found");
        }

        $st = $db->prepare('SELECT * FROM occurrences WHERE id = ?');
        $st->execute([(int) $reg['occurrence_id']]);
        $occ = $st->fetch();

        $st = $db->prepare('SELECT * FROM discounts WHERE id = ? FOR UPDATE');
        $st->execute([$discountId]);
        $disc = $st->fetch();
        if ($disc === false) {
            throw new \RuntimeException("discount {$discountId} not found");
        }

        return [$reg, $occ, $disc];
    }

    /** Scope (event/occurrence), validity window, active flag and max_uses. */
    private function assertScopeAndLimits(array $disc, int $targetEventId, int $targetOccurrenceId): void
    {
        if ((int) $disc['is_active'] !== 1) {
            throw new \RuntimeException('discount is not active');
        }

        $today = date('Y-m-d');
        if ($disc['start_date'] !== null && $today < (string) $disc['start_date']) {
            throw new \RuntimeException('discount is not yet valid');
        }
        if ($disc['end_date'] !== null && $today > (string) $disc['end_date']) {
            throw new \RuntimeException('discount has expired');
        }

        $eventId = (int) $disc['event_id'];
        if ($eventId !== 0 && $eventId !== $targetEventId) {
            throw new \RuntimeException('discount is not valid for this event');
        }

        if ((int) $disc['all_occurrences'] !== 1) {
            $st = $this->db->prepare('SELECT COUNT(*) FROM discount_occurrences WHERE discount_id = ? AND occurrence_id = ?');
            $st->execute([(int) $disc['id'], $targetOccurrenceId]);
            if ((int) $st->fetchColumn() === 0) {
                throw new \RuntimeException('discount is not valid for this occurrence');
            }
        }

        $maxUses = $disc['max_uses'] === null ? null : (int) $disc['max_uses'];
        if ($maxUses !== null && (int) $disc['uses'] >= $maxUses) {
            throw new \RuntimeException('discount has reached its maximum uses');
        }
    }

    /** @return list<array<string, mixed>> */
    private function conditionsOf(int $discountId): array
    {
        $st = $this->db->prepare('SELECT condition_type, params FROM discount_conditions WHERE discount_id = ?');
        $st->execute([$discountId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<array<string, mixed>> $conditions */
    private function hasCondition(array $conditions, string $type): bool
    {
        foreach ($conditions as $c) {
            if ($c['condition_type'] === $type) {
                return true;
            }
        }
        return false;
    }

    private function findRow(int $registrationId, int $discountId): ?array
    {
        $st = $this->db->prepare(
            'SELECT * FROM registration_discounts WHERE registration_id = ? AND discount_id = ? ORDER BY id DESC LIMIT 1'
        );
        $st->execute([$registrationId, $discountId]);
        $row = $st->fetch();
        return $row === false ? null : $row;
    }

    private function assertNoExistingRow(int $registrationId, int $discountId): void
    {
        if ($this->findRow($registrationId, $discountId) !== null) {
            throw new \RuntimeException('a discount can only be applied once per registration');
        }
    }

    private function insertRow(int $registrationId, int $discountId, string $status, ?int $accountId, int $appliedCents): void
    {
        $this->db->prepare(
            'INSERT INTO registration_discounts (registration_id, discount_id, status, approved_by_account_id, approved_at, applied_amount)
             VALUES (?, ?, ?, ?, NOW(), ?)'
        )->execute([$registrationId, $discountId, $status, $accountId, SlotRepository::money($appliedCents)]);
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
