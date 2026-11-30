<?php

declare(strict_types=1);

namespace Acts\Tests\Domain;

use Acts\Domain\VoucherApplier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VoucherApplierTest extends TestCase
{
    private VoucherApplier $applier;

    protected function setUp(): void
    {
        $this->applier = new VoucherApplier();
    }

    #[DataProvider('appliedAmountCases')]
    public function testComputeAppliedAmountHonorsBalanceRemainingAndCap(
        int $balanceCents,
        int $remainingCents,
        ?int $capCents,
        int $expected,
    ): void {
        self::assertSame(
            $expected,
            $this->applier->computeAppliedAmount($balanceCents, $remainingCents, $capCents),
        );
    }

    /** @return array<string, array{0: int, 1: int, 2: ?int, 3: int}> */
    public static function appliedAmountCases(): array
    {
        return [
            'balance binds, no cap'           => [10_000, 50_000, null, 10_000],
            'invoice remainder binds, no cap' => [10_000, 4_000, null, 4_000],
            'cap binds'                       => [10_000, 50_000, 3_000, 3_000],
            'balance below cap'               => [2_000, 50_000, 3_000, 2_000],
            'zero cap covers nothing'         => [10_000, 50_000, 0, 0],
            'empty voucher covers nothing'    => [0, 50_000, null, 0],
            'paid-off invoice covers nothing' => [10_000, 0, null, 0],
        ];
    }

    #[DataProvider('applicabilityCases')]
    public function testApplicabilityToOccurrence(
        string $status,
        ?string $expiresAtIso,
        int $voucherEventId,
        bool $allOccurrences,
        array $listedOccurrenceIds,
        int $targetEventId,
        int $targetOccurrenceId,
        bool $expected,
    ): void {
        self::assertSame(
            $expected,
            $this->applier->isApplicableToOccurrence(
                status: $status,
                expiresAtIso: $expiresAtIso,
                voucherEventId: $voucherEventId,
                allOccurrences: $allOccurrences,
                listedOccurrenceIds: $listedOccurrenceIds,
                targetEventId: $targetEventId,
                targetOccurrenceId: $targetOccurrenceId,
                nowIso: '2026-07-01T00:00:00Z',
            ),
        );
    }

    /** @return array<string, array{0: string, 1: ?string, 2: int, 3: bool, 4: list<int>, 5: int, 6: int, 7: bool}> */
    public static function applicabilityCases(): array
    {
        return [
            'active, no expiry, any event'         => ['active', null, 0, true, [], 7, 42, true],
            'redeemed voucher is not applicable'   => ['redeemed', null, 0, true, [], 7, 42, false],
            'expired status is not applicable'     => ['expired', null, 0, true, [], 7, 42, false],
            'past expiry is not applicable'        => ['active', '2026-06-30T23:59:59Z', 0, true, [], 7, 42, false],
            'future expiry is applicable'          => ['active', '2026-12-31T23:59:59Z', 0, true, [], 7, 42, true],
            'event-scoped mismatch'                => ['active', null, 7, true, [], 8, 42, false],
            'event-scoped match, all occurrences'  => ['active', null, 7, true, [], 7, 42, true],
            'explicit list contains target'        => ['active', null, 7, false, [41, 42], 7, 42, true],
            'explicit list omits target'           => ['active', null, 7, false, [41], 7, 42, false],
        ];
    }
}
