<?php

declare(strict_types=1);

namespace Acts\Domain;

/**
 * Canonical slot assignment for one occurrence (the slot invariant,
 * docs/slot-waitlist-payments.md section 2). Pure function: same inputs,
 * same outputs; the persistence layer diffs against current slot numbers and
 * emits slot_acquired / slot_lost / waitlist events for what changed.
 */
final class SlotAllocator
{
    /**
     * @param int $capacity number of slots for the occurrence; <= 0 means
     *                      unlimited, in which case no slot numbers are used
     * @param list<Registration> $registrations all registrations of the
     *                      occurrence, in any order
     * @return array<int, int> registration id => slot number (1-based,
     *         assigned in FIFO order of depositPaidAt, ties by id).
     *         Registrations absent from the result hold no slot.
     */
    public function allocate(int $capacity, array $registrations): array
    {
        if ($capacity <= 0) {
            // Unlimited capacity: slot numbers are not used.
            return [];
        }

        $qualified = array_values(array_filter(
            $registrations,
            static fn (Registration $r): bool =>
                $r->status === RegistrationStatus::DepositPaid
                || $r->status === RegistrationStatus::FullyPaid,
        ));

        usort($qualified, static function (Registration $a, Registration $b): int {
            // Defensive: a qualified registration should always have depositPaidAt set;
            // treat a missing timestamp as "last in line" rather than crashing.
            $timeA = $a->depositPaidAt?->getTimestamp() ?? PHP_INT_MAX;
            $timeB = $b->depositPaidAt?->getTimestamp() ?? PHP_INT_MAX;

            return $timeA <=> $timeB ?: $a->id <=> $b->id;
        });

        $slots = [];
        foreach (array_slice($qualified, 0, $capacity) as $index => $registration) {
            $slots[$registration->id] = $index + 1;
        }

        return $slots;
    }
}
