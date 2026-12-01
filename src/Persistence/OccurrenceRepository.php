<?php

declare(strict_types=1);

namespace Acts\Persistence;

use PDO;

/**
 * Persistence for occurrences (catalog). Money is integer cents in this
 * layer; DECIMAL(10,2) only at the DB boundary.
 */
final class OccurrenceRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return int new occurrence id */
    public function create(
        int $eventId,
        string $name,
        int $priceCents,
        int $capacity,
        string $startDate,
        string $endDate,
        ?int $depositOverrideCents = null,
    ): int {
        $this->db->prepare(
            'INSERT INTO occurrences (event_id, name, start_date, end_date, price, capacity, deposit_override)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $eventId,
            $name,
            $startDate,
            $endDate,
            SlotRepository::money($priceCents),
            $capacity,
            $depositOverrideCents === null ? null : SlotRepository::money($depositOverrideCents),
        ]);
        return (int) $this->db->lastInsertId();
    }

    /** Occurrence price in cents; throws when the occurrence does not exist. */
    public function priceCents(int $occurrenceId): int
    {
        $st = $this->db->prepare('SELECT price FROM occurrences WHERE id = ?');
        $st->execute([$occurrenceId]);
        $price = $st->fetchColumn();
        if ($price === false) {
            throw new \RuntimeException("occurrence {$occurrenceId} not found");
        }
        return SlotRepository::cents($price);
    }

    /** Effective deposit = COALESCE(occurrence.deposit_override, event.deposit_default). */
    public function effectiveDepositCents(int $occurrenceId): int
    {
        $st = $this->db->prepare(
            'SELECT COALESCE(o.deposit_override, e.deposit_default)
               FROM occurrences o JOIN events e ON e.id = o.event_id
              WHERE o.id = ?'
        );
        $st->execute([$occurrenceId]);
        return SlotRepository::cents($st->fetchColumn());
    }

    /** Raw occurrence row (null when missing). */
    public function fetchRow(int $occurrenceId): ?array
    {
        $st = $this->db->prepare('SELECT * FROM occurrences WHERE id = ?');
        $st->execute([$occurrenceId]);
        $row = $st->fetch();
        return $row === false ? null : $row;
    }
}