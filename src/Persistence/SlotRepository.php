<?php

declare(strict_types=1);

namespace Acts\Persistence;

use Acts\Domain\Registration;
use Acts\Domain\RegistrationStatus;
use Acts\Domain\SlotAllocator;
use PDO;

/**
 * Persistence for the slot invariant (docs/slot-waitlist-payments.md, section 2).
 *
 * rebalance() is the single write path for slot numbers: it computes the
 * canonical assignment from the domain rule and updates only the rows that
 * changed, inside a transaction with the occurrence row locked. The nightly
 * drift-healing job calls the same method; when state is already correct it
 * is a no-op.
 */
final class SlotRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** All registrations of one occurrence, as domain value objects. */
    public function fetchRegistrations(int $occurrenceId): array
    {
        $st = $this->db->prepare(
            'SELECT id, profile_id, occurrence_id, status, amount_owed, amount_paid,
                    deposit_paid_at, slot_number
               FROM registrations
              WHERE occurrence_id = ?'
        );
        $st->execute([$occurrenceId]);

        return array_map(static fn (array $row): Registration => new Registration(
            id: (int) $row['id'],
            profileId: (int) $row['profile_id'],
            occurrenceId: (int) $row['occurrence_id'],
            status: RegistrationStatus::from($row['status']),
            amountOwedCents: self::cents($row['amount_owed']),
            amountPaidCents: self::cents($row['amount_paid']),
            depositPaidAt: $row['deposit_paid_at'] === null ? null : new \DateTimeImmutable($row['deposit_paid_at']),
            slotNumber: $row['slot_number'] === null ? null : (int) $row['slot_number'],
        ), $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Re-derive the slot assignment for the occurrence and persist changes.
     *
     * Runs in its own transaction when called standalone (nightly drift
     * healing, tests); joins an already-active transaction when embedded in a
     * service money-movement transaction (docs section 1: rebalance happens
     * inside the payment/refund transaction).
     *
     * @return array<int, int> registration id => slot number (holders only)
     */
    public function rebalance(int $occurrenceId): array
    {
        $outer = $this->db->inTransaction();
        if (!$outer) {
            $this->db->beginTransaction();
        }
        try {
            $lock = $this->db->prepare('SELECT capacity FROM occurrences WHERE id = ? FOR UPDATE');
            $lock->execute([$occurrenceId]);
            $capacity = (int) $lock->fetchColumn();

            $slots = (new SlotAllocator())->allocate($capacity, $this->fetchRegistrations($occurrenceId));

            $update = $this->db->prepare('UPDATE registrations SET slot_number = ? WHERE id = ?');
            foreach ($this->fetchRegistrations($occurrenceId) as $r) {
                $wanted = $slots[$r->id] ?? null;
                if ($wanted !== $r->slotNumber) {
                    $update->execute([$wanted, $r->id]);
                }
            }

            if (!$outer) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if (!$outer) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return $slots;
    }

    /**
     * The nightly drift-healing sweep (docs/slot-waitlist-payments.md,
     * section 2): rebalance EVERY occurrence, each in its own transaction (a
     * crash mid-sweep leaves the rest for the next night). A no-op when state
     * is correct - rebalance() only writes rows that changed.
     *
     * @return array<int, array<int, int>> occurrence id => slot assignment (holders only)
     */
    public function rebalanceAll(): array
    {
        $ids = array_map('intval', $this->db->query('SELECT id FROM occurrences ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));

        $result = [];
        foreach ($ids as $id) {
            $result[$id] = $this->rebalance($id);
        }

        return $result;
    }

    /** Currently stored slot holders: registration id => slot number. */
    public function slots(int $occurrenceId): array
    {
        $st = $this->db->prepare('SELECT id, slot_number FROM registrations WHERE occurrence_id = ?');
        $st->execute([$occurrenceId]);

        $slots = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['slot_number'] !== null) {
                $slots[(int) $row['id']] = (int) $row['slot_number'];
            }
        }
        ksort($slots);

        return $slots;
    }

    /** DECIMAL string (or number) -> integer cents */
    public static function cents(mixed $v): int
    {
        return (int) round(((float) $v) * 100);
    }

    /** Integer cents -> DECIMAL(10,2) string for the DB boundary. */
    public static function money(int $cents): string
    {
        return sprintf('%.2F', $cents / 100);
    }
}
