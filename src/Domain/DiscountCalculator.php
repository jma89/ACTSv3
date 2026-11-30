<?php

declare(strict_types=1);

namespace Acts\Domain;

/**
 * Discount amount math (docs/slot-waitlist-payments.md section 5).
 *
 * Deterministic and order-independent: every discount is computed against the
 * same undiscounted base, summed, and capped so the owed amount never goes
 * negative. Percent discounts truncate toward zero.
 */
final class DiscountCalculator
{
    /**
     * @param int $baseCents undiscounted base = occurrence price + selections
     * @param list<array{type: 'percent'|'amount', value: int}> $discounts
     *        percent: 1-100, applied to the base; amount: cents
     */
    public function totalDiscountCents(int $baseCents, array $discounts): int
    {
        throw new \BadMethodCallException('Not implemented (TDD red phase).');
    }

    /** max(0, base - total discount) */
    public function owedCents(int $baseCents, array $discounts): int
    {
        throw new \BadMethodCallException('Not implemented (TDD red phase).');
    }
}
