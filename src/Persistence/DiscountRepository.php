<?php

declare(strict_types=1);

namespace Acts\Persistence;

use PDO;

/**
 * Persistence for discount codes, their qualification conditions and the
 * per-registration application rows (docs/slot-waitlist-payments.md,
 * section 5). Pure data access - scope/limit policy, condition evaluation
 * and ledger posting stay in DiscountService. Money is integer cents here;
 * DECIMAL(10,2) only at the DB boundary.
 */
final class DiscountRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Create a discount code.
     *
     * @param int $value percentage (1-100) for 'percent', integer cents for 'amount'
     * @return int new discount id
     */
    public function create(
        string $code,
        string $name,
        string $discountType,
        int $value,
        ?int $eventId = null,
        bool $allOccurrences = true,
        ?int $maxUses = null,
        bool $isActive = true,
        ?string $startDate = null,
        ?string $endDate = null,
    ): int {
        $valueSql = $discountType === 'percent' ? sprintf('%.2F', $value) : SlotRepository::money($value);
        $this->db->prepare(
            'INSERT INTO discounts (code, name, discount_type, discount_value, event_id, all_occurrences,
                                    max_uses, is_active, start_date, end_date)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $code,
            $name,
            $discountType,
            $valueSql,
            $eventId,
            $allOccurrences ? 1 : 0,
            $maxUses,
            $isActive ? 1 : 0,
            $startDate,
            $endDate,
        ]);
        return (int) $this->db->lastInsertId();
    }

    /** Add a qualification condition; params is stored as JSON (e.g. {"scope":"event"}). */
    public function addCondition(int $discountId, string $conditionType, ?array $params = null): void
    {
        $this->db->prepare('INSERT INTO discount_conditions (discount_id, condition_type, params) VALUES (?, ?, ?)')
            ->execute([$discountId, $conditionType, $params === null ? null : json_encode($params)]);
    }

    /** Discount row locked for update (SELECT ... FOR UPDATE); throws when missing. */
    public function lock(int $discountId): array
    {
        $st = $this->db->prepare('SELECT * FROM discounts WHERE id = ? FOR UPDATE');
        $st->execute([$discountId]);
        $row = $st->fetch();
        if ($row === false) {
            throw new \RuntimeException("discount {$discountId} not found");
        }
        return $row;
    }

    /** @return list<array<string, mixed>> the discount's conditions */
    public function conditions(int $discountId): array
    {
        $st = $this->db->prepare('SELECT condition_type, params FROM discount_conditions WHERE discount_id = ?');
        $st->execute([$discountId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** True when the discount explicitly lists the occurrence (all_occurrences = 0 case). */
    public function isScopedToOccurrence(int $discountId, int $occurrenceId): bool
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM discount_occurrences WHERE discount_id = ? AND occurrence_id = ?');
        $st->execute([$discountId, $occurrenceId]);
        return (int) $st->fetchColumn() > 0;
    }

    /** The application row for (registration, discount), most recent first. */
    public function findApplication(int $registrationId, int $discountId): ?array
    {
        $st = $this->db->prepare(
            'SELECT * FROM registration_discounts WHERE registration_id = ? AND discount_id = ? ORDER BY id DESC LIMIT 1'
        );
        $st->execute([$registrationId, $discountId]);
        $row = $st->fetch();
        return $row === false ? null : $row;
    }

    /** Insert an application row (pending_approval or applied). */
    public function createApplication(int $registrationId, int $discountId, string $status, ?int $accountId, int $appliedCents): void
    {
        $this->db->prepare(
            'INSERT INTO registration_discounts (registration_id, discount_id, status, approved_by_account_id, approved_at, applied_amount)
             VALUES (?, ?, ?, ?, NOW(), ?)'
        )->execute([$registrationId, $discountId, $status, $accountId, SlotRepository::money($appliedCents)]);
    }

    /** Flip a pending application to applied with its base-anchored snapshot. */
    public function markApproved(int $applicationId, ?int $accountId, int $appliedCents): void
    {
        $this->db->prepare(
            'UPDATE registration_discounts
                SET status = "applied", approved_by_account_id = ?, approved_at = NOW(), applied_amount = ?
              WHERE id = ?'
        )->execute([$accountId, SlotRepository::money($appliedCents), $applicationId]);
    }

    /** Flip a pending application to rejected (the decision audit). */
    public function markRejected(int $applicationId, int $accountId): void
    {
        $this->db->prepare(
            'UPDATE registration_discounts
                SET status = "rejected", approved_by_account_id = ?, approved_at = NOW()
              WHERE id = ?'
        )->execute([$accountId, $applicationId]);
    }

    public function deleteApplication(int $applicationId): void
    {
        $this->db->prepare('DELETE FROM registration_discounts WHERE id = ?')->execute([$applicationId]);
    }

    public function incrementUses(int $discountId): void
    {
        $this->db->prepare('UPDATE discounts SET uses = uses + 1 WHERE id = ?')->execute([$discountId]);
    }

    public function decrementUses(int $discountId): void
    {
        $this->db->prepare('UPDATE discounts SET uses = uses - 1 WHERE id = ?')->execute([$discountId]);
    }

    /** Currently applied discounts of a registration, in DiscountCalculator input form. */
    public function appliedDiscounts(int $registrationId): array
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
}