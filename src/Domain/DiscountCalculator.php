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
        if ($baseCents <= 0) {
            return 0;
        }

        $total = 0;
        foreach ($discounts as $discount) {
            // Every discount is computed against the same undiscounted base, so the
            // result is independent of the order codes were entered.
            $total += match ($discount['type']) {
                'percent' => intdiv($baseCents * $discount['value'], 100),
                'amount' => $discount['value'],
            };
        }

        return min($total, $baseCents);
    }

    /** max(0, base - total discount) */
    public function owedCents(int $baseCents, array $discounts): int
    {
        return max(0, $baseCents - $this->totalDiscountCents($baseCents, $discounts));
    }
}
