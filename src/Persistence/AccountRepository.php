<?php

declare(strict_types=1);

namespace Acts\Persistence;

use PDO;

/** Persistence for staff accounts (one account per profile). */
final class AccountRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return int new account id */
    public function create(int $profileId, string $username, string $passwordHash): int
    {
        $this->db->prepare('INSERT INTO accounts (profile_id, username, password_hash) VALUES (?, ?, ?)')
            ->execute([$profileId, $username, $passwordHash]);
        return (int) $this->db->lastInsertId();
    }
}