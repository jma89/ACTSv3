<?php

declare(strict_types=1);

namespace Acts\Application;

use PDO;

/**
 * Evaluates discount qualification conditions that require relational data
 * (docs/slot-waitlist-payments.md, section 5). Pure reads - never writes.
 */
final class DiscountConditionEvaluator
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * sibling_registration: the profile is a slave on an unbroken link and at
     * least one OTHER slave of the same master has a registration for the
     * target occurrence. With params {"scope":"event"} the sibling's
     * registration may be on any occurrence of that event.
     */
    public function siblingRegistration(int $profileId, int $occurrenceId, array $params = []): bool
    {
        $scope = $params['scope'] ?? 'occurrence';

        $st = $this->db->prepare(
            'SELECT master_profile_id FROM profile_links
              WHERE slave_profile_id = ? AND broken_at IS NULL'
        );
        $st->execute([$profileId]);
        $masters = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if ($masters === []) {
            return false;
        }

        $masterPlaceholders = implode(',', array_fill(0, count($masters), '?'));
        $st = $this->db->prepare(
            "SELECT DISTINCT pl.slave_profile_id
               FROM profile_links pl
              WHERE pl.master_profile_id IN ($masterPlaceholders)
                AND pl.broken_at IS NULL
                AND pl.slave_profile_id <> ?"
        );
        $st->execute([...$masters, $profileId]);
        $siblingIds = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if ($siblingIds === []) {
            return false;
        }

        $siblingPlaceholders = implode(',', array_fill(0, count($siblingIds), '?'));
        if ($scope === 'event') {
            $sql = "SELECT COUNT(*)
                      FROM registrations r
                      JOIN occurrences o ON o.id = r.occurrence_id
                     WHERE r.profile_id IN ($siblingPlaceholders)
                       AND o.event_id = (SELECT event_id FROM occurrences WHERE id = ?)";
        } else {
            $sql = "SELECT COUNT(*)
                      FROM registrations
                     WHERE profile_id IN ($siblingPlaceholders)
                       AND occurrence_id = ?";
        }
        $st = $this->db->prepare($sql);
        $st->execute([...$siblingIds, $occurrenceId]);

        return (int) $st->fetchColumn() > 0;
    }

    /**
     * other_occurrence_registration (multi-week): the profile holds another
     * registration for a different occurrence of the same event.
     */
    public function otherOccurrenceRegistration(int $profileId, int $occurrenceId): bool
    {
        $st = $this->db->prepare(
            "SELECT COUNT(*)
               FROM registrations r
               JOIN occurrences o ON o.id = r.occurrence_id
              WHERE r.profile_id = ?
                AND r.occurrence_id <> ?
                AND o.event_id = (SELECT event_id FROM occurrences WHERE id = ?)"
        );
        $st->execute([$profileId, $occurrenceId, $occurrenceId]);

        return (int) $st->fetchColumn() > 0;
    }
}
