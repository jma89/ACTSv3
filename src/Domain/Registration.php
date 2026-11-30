<?php

declare(strict_types=1);

namespace Acts\Domain;

/**
 * Immutable snapshot of one registration, as consumed by the domain rules.
 *
 * Money is integer cents throughout the domain layer; conversion to/from
 * DECIMAL(10,2) happens only at the persistence boundary.
 */
final class Registration
{
    public function __construct(
        public readonly int $id,
        public readonly int $profileId,
        public readonly int $occurrenceId,
        public readonly RegistrationStatus $status,
        public readonly int $amountOwedCents,
        public readonly int $amountPaidCents,
        /** Set the moment the deposit threshold is reached; FIFO key for slots. */
        public readonly ?\DateTimeImmutable $depositPaidAt,
        /** Display-only; the allocator's ordered list is authoritative. */
        public readonly ?int $slotNumber,
    ) {
    }
}
