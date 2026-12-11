<?php

declare(strict_types=1);

namespace Acts\Persistence;

use PDO;

/**
 * Key-value system properties (system_properties; the schema comment lists
 * the expected keys - org_name, contact_*, mail_*, payment_gateway,
 * payment_flow, season_close_date...). The payment HTTP layer reads
 * payment_gateway / payment_flow from here (docs section 3: "the active one
 * is chosen via system_properties.payment_gateway").
 *
 * NOTE: gateway CREDENTIALS deliberately stay in the composition root
 * (credentials file / environment), not here - the schema comment's
 * "stored encrypted" note belongs to the auth/deployment milestone.
 */
final class SystemPropertyRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** Current value; null when the key is absent (or stored NULL). */
    public function get(string $key): ?string
    {
        $st = $this->db->prepare('SELECT prop_value FROM system_properties WHERE prop_key = ?');
        $st->execute([$key]);
        $value = $st->fetchColumn();

        // fetchColumn() returns false when the ROW is absent and null when the
        // COLUMN is NULL - both mean "no value" (host-caught bug at 1c7601e:
        // (string) null used to yield '' instead of null).
        return ($value === false || $value === null) ? null : (string) $value;
    }

    /** Insert-or-update (unique prop_key; the value is bound twice - portable upsert). */
    public function set(string $key, ?string $value): void
    {
        $this->db->prepare(
            'INSERT INTO system_properties (prop_key, prop_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE prop_value = ?'
        )->execute([$key, $value, $value]);
    }
}
