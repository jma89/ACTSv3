<?php

declare(strict_types=1);

namespace Acts\Persistence;

use PDO;

/**
 * Persistence for camper profiles and the master/slave links between them
 * (a parent profile controlling a child profile; broken_at severs the
 * control at spin-out - see the promote flow).
 */
final class ProfileRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return int new profile id */
    public function create(string $firstName, string $lastName): int
    {
        $this->db->prepare('INSERT INTO profiles (first_name, last_name) VALUES (?, ?)')
            ->execute([$firstName, $lastName]);
        return (int) $this->db->lastInsertId();
    }

    /** Link a slave (child) profile under a master; the link starts unbroken. */
    public function linkSlave(int $masterProfileId, int $slaveProfileId): void
    {
        $this->db->prepare('INSERT INTO profile_links (master_profile_id, slave_profile_id) VALUES (?, ?)')
            ->execute([$masterProfileId, $slaveProfileId]);
    }
}