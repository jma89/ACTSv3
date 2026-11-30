<?php

declare(strict_types=1);

namespace Acts\Tests\Domain;

use Acts\Domain\DiscountCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DiscountCalculatorTest extends TestCase
{
    private DiscountCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new DiscountCalculator();
    }

    #[DataProvider('discountCases')]
    public function testTotalDiscountAndOwed(
        int $baseCents,
        array $discounts,
        int $expectedDiscountCents,
        int $expectedOwedCents,
    ): void {
        self::assertSame($expectedDiscountCents, $this->calculator->totalDiscountCents($baseCents, $discounts));
        self::assertSame($expectedOwedCents, $this->calculator->owedCents($baseCents, $discounts));
    }

    /** @return array<string, array{0: int, 1: list<array{type: string, value: int}>, 2: int, 3: int}> */
    public static function discountCases(): array
    {
        return [
            'no discounts'                            => [10_000, [], 0, 10_000],
            'single amount discount'                  => [10_000, [['type' => 'amount', 'value' => 5_000]], 5_000, 5_000],
            'percent truncates toward zero'           => [999, [['type' => 'percent', 'value' => 10]], 99, 900],
            'percent of round base'                   => [10_000, [['type' => 'percent', 'value' => 10]], 1_000, 9_000],
            'two amounts both against the same base'  => [10_000, [
                ['type' => 'amount', 'value' => 4_000],
                ['type' => 'amount', 'value' => 3_000],
            ], 7_000, 3_000],
            'percent plus amount'                     => [10_000, [
                ['type' => 'percent', 'value' => 10],
                ['type' => 'amount', 'value' => 5_000],
            ], 6_000, 4_000],
            'total capped at base; owed floors at zero' => [10_000, [
                ['type' => 'amount', 'value' => 8_000],
                ['type' => 'amount', 'value' => 5_000],
            ], 10_000, 0],
            'zero base yields zero discount'          => [0, [['type' => 'percent', 'value' => 50]], 0, 0],
        ];
    }
}
