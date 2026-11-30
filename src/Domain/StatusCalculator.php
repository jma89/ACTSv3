<?php

declare(strict_types=1);

namespace Acts\Domain;

/**
 * Derives registration status from payment state. Status is never entered by
 * a user; it is always computed (see docs/slot-waitlist-payments.md, section 1).
 */
final class StatusCalculator
{
    /**
     * @param int $paidCents   total paid toward the registration
     * @param int $depositCents effective deposit: COALESCE(occurrence.deposit_override, event.deposit_default)
     * @param int $owedCents   amount owed after discounts (never negative)
     */
    public function calculate(int $paidCents, int $depositCents, int $owedCents): RegistrationStatus
    {
        throw new \BadMethodCallException('Not implemented (TDD red phase).');
    }

    /**
     * Whether the registration qualifies for a slot:
     * deposit > 0 -> paid >= deposit; deposit == 0 -> any payment at all.
     */
    public function isSlotQualified(int $paidCents, int $depositCents): bool
    {
        throw new \BadMethodCallException('Not implemented (TDD red phase).');
    }
}
