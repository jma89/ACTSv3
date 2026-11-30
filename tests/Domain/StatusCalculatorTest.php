<?php

declare(strict_types=1);

namespace Acts\Tests\Domain;

use Acts\Domain\RegistrationStatus;
use Acts\Domain\StatusCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StatusCalculatorTest extends TestCase
{
    private StatusCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new StatusCalculator();
    }

    #[DataProvider('statusCases')]
    public function testDerivesStatusFromPayment(
        int $paidCents,
        int $depositCents,
        int $owedCents,
        RegistrationStatus $expected,
    ): void {
        self::assertSame($expected, $this->calculator->calculate($paidCents, $depositCents, $owedCents));
    }

    /** @return array<string, array{0: int, 1: int, 2: int, 3: RegistrationStatus}> */
    public static function statusCases(): array
    {
        return [
            'unpaid: nothing paid'                 => [0, 10_000, 50_000, RegistrationStatus::Unpaid],
            'unpaid: nothing paid, no deposit'     => [0, 0, 50_000, RegistrationStatus::Unpaid],
            'partial: below deposit'               => [5_000, 10_000, 50_000, RegistrationStatus::Partial],
            'partial: one cent short of deposit'   => [9_999, 10_000, 50_000, RegistrationStatus::Partial],
            'deposit paid: exactly the deposit'    => [10_000, 10_000, 50_000, RegistrationStatus::DepositPaid],
            'deposit paid: just over the deposit'  => [10_001, 10_000, 50_000, RegistrationStatus::DepositPaid],
            'deposit paid: most of the balance'    => [49_999, 10_000, 50_000, RegistrationStatus::DepositPaid],
            'fully paid: exactly what is owed'     => [50_000, 10_000, 50_000, RegistrationStatus::FullyPaid],
            'fully paid: overpayment'              => [60_000, 10_000, 50_000, RegistrationStatus::FullyPaid],
            'no deposit: first cent qualifies'     => [1, 0, 50_000, RegistrationStatus::DepositPaid],
            'no deposit: fully paid'               => [50_000, 0, 50_000, RegistrationStatus::FullyPaid],
            'fully discounted: nothing is owed'    => [0, 10_000, 0, RegistrationStatus::FullyPaid],
            'zero-cost registration'               => [0, 0, 0, RegistrationStatus::FullyPaid],
        ];
    }

    #[DataProvider('qualificationCases')]
    public function testSlotQualification(int $paidCents, int $depositCents, bool $expected): void
    {
        self::assertSame($expected, $this->calculator->isSlotQualified($paidCents, $depositCents));
    }

    /** @return array<string, array{0: int, 1: int, 2: bool}> */
    public static function qualificationCases(): array
    {
        return [
            'unpaid never qualifies'                => [0, 10_000, false],
            'below deposit does not qualify'        => [9_999, 10_000, false],
            'at the deposit qualifies'              => [10_000, 10_000, true],
            'no deposit: any payment qualifies'     => [1, 0, true],
            'no deposit: no payment does not qualify' => [0, 0, false],
        ];
    }
}
