<?php

declare(strict_types=1);

namespace Acts\Persistence;

use PDO;

/**
 * Persistence for camp events (catalog). Money is integer cents in this
 * layer; DECIMAL(10,2) only at the DB boundary.
 */
final class EventRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return int new event id */
    public function create(string $name, int $depositCents): int
    {
        $this->db->prepare('INSERT INTO events (name, deposit_default) VALUES (?, ?)')
            ->execute([$name, SlotRepository::money($depositCents)]);
        return (int) $this->db->lastInsertId();
    }
}