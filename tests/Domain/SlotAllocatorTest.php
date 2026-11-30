<?php

declare(strict_types=1);

namespace Acts\Tests\Domain;

use Acts\Domain\Registration;
use Acts\Domain\RegistrationStatus;
use Acts\Domain\SlotAllocator;
use PHPUnit\Framework\TestCase;

final class SlotAllocatorTest extends TestCase
{
    private SlotAllocator $allocator;

    protected function setUp(): void
    {
        $this->allocator = new SlotAllocator();
    }

    /** @return array<int, int> registration id => slot number */
    private function slotsFor(int $capacity, Registration ...$registrations): array
    {
        return $this->allocator->allocate($capacity, array_values($registrations));
    }

    public function testNoRegistrationsYieldNoSlots(): void
    {
        self::assertSame([], $this->slotsFor(5));
    }

    public function testUnlimitedCapacityUsesNoSlotNumbers(): void
    {
        $a = $this->registration(1, RegistrationStatus::DepositPaid, '2026-06-01T10:00:00Z');
        self::assertSame([], $this->slotsFor(0, $a));
    }

    public function testUnqualifiedRegistrationsHoldNoSlots(): void
    {
        $a = $this->registration(1, RegistrationStatus::Unpaid);
        $b = $this->registration(2, RegistrationStatus::Partial);
        self::assertSame([], $this->slotsFor(5, $a, $b));
    }

    public function testSlotsAssignedInFifoOrderOfDepositPayment(): void
    {
        // Deliberately shuffled input; order must come from depositPaidAt.
        $late   = $this->registration(3, RegistrationStatus::DepositPaid, '2026-06-03T09:00:00Z');
        $early  = $this->registration(1, RegistrationStatus::FullyPaid,   '2026-06-01T08:00:00Z');
        $middle = $this->registration(2, RegistrationStatus::DepositPaid, '2026-06-02T12:30:00Z');

        self::assertSame([1 => 1, 2 => 2, 3 => 3], $this->slotsFor(5, $late, $early, $middle));
    }

    public function testExcessQualifiedRegistrationsAreWaitlisted(): void
    {
        $regs = [
            $this->registration(1, RegistrationStatus::DepositPaid, '2026-06-01T08:00:00Z'),
            $this->registration(2, RegistrationStatus::DepositPaid, '2026-06-02T08:00:00Z'),
            $this->registration(3, RegistrationStatus::FullyPaid,   '2026-06-03T08:00:00Z'),
            $this->registration(4, RegistrationStatus::DepositPaid, '2026-06-04T08:00:00Z'),
            $this->registration(5, RegistrationStatus::DepositPaid, '2026-06-05T08:00:00Z'),
        ];

        self::assertSame([1 => 1, 2 => 2, 3 => 3], $this->slotsFor(3, ...$regs));
    }

    public function testDepositTimeTiesBrokenByRegistrationId(): void
    {
        $b = $this->registration(2, RegistrationStatus::DepositPaid, '2026-06-01T08:00:00Z');
        $a = $this->registration(1, RegistrationStatus::DepositPaid, '2026-06-01T08:00:00Z');

        self::assertSame([1 => 1, 2 => 2], $this->slotsFor(5, $b, $a));
    }

    public function testStatusDoesNotAffectOrderOnceQualified(): void
    {
        $fullyPaidEarly  = $this->registration(1, RegistrationStatus::FullyPaid,   '2026-06-01T08:00:00Z');
        $depositPaidLate = $this->registration(2, RegistrationStatus::DepositPaid, '2026-06-02T08:00:00Z');

        self::assertSame([1 => 1, 2 => 2], $this->slotsFor(5, $depositPaidLate, $fullyPaidEarly));
    }

    public function testRefundBelowDepositPromotesNextWaiter(): void
    {
        // Before the refund: reg 1 holds the only slot; reg 2 waits.
        $before = [
            $this->registration(1, RegistrationStatus::DepositPaid, '2026-06-01T08:00:00Z'),
            $this->registration(2, RegistrationStatus::DepositPaid, '2026-06-02T08:00:00Z'),
        ];
        self::assertSame([1 => 1], $this->slotsFor(1, ...$before));

        // After reg 1 refunds below the deposit, reg 2 is promoted.
        $after = [
            $this->registration(1, RegistrationStatus::Partial),
            $this->registration(2, RegistrationStatus::DepositPaid, '2026-06-02T08:00:00Z'),
        ];
        self::assertSame([2 => 1], $this->slotsFor(1, ...$after));
    }

    public function testCapacityIncreasePromotesTheWaitlist(): void
    {
        $regs = [
            $this->registration(1, RegistrationStatus::DepositPaid, '2026-06-01T08:00:00Z'),
            $this->registration(2, RegistrationStatus::DepositPaid, '2026-06-02T08:00:00Z'),
        ];

        self::assertSame([1 => 1], $this->slotsFor(1, ...$regs));
        self::assertSame([1 => 1, 2 => 2], $this->slotsFor(2, ...$regs));
    }

    private function registration(
        int $id,
        RegistrationStatus $status,
        ?string $depositPaidAtIso = null,
    ): Registration {
        return new Registration(
            id: $id,
            profileId: $id * 10,
            occurrenceId: 1,
            status: $status,
            amountOwedCents: 50_000,
            amountPaidCents: match ($status) {
                RegistrationStatus::Unpaid => 0,
                RegistrationStatus::Partial => 5_000,
                RegistrationStatus::DepositPaid => 10_000,
                RegistrationStatus::FullyPaid => 50_000,
            },
            depositPaidAt: $depositPaidAtIso === null ? null : new \DateTimeImmutable($depositPaidAtIso),
            slotNumber: null,
        );
    }
}
