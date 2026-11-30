<?php

declare(strict_types=1);

namespace Acts\Domain;

/**
 * Voucher redemption rules (docs/slot-waitlist-payments.md section 4).
 */
final class VoucherApplier
{
    /**
     * How much of the invoice's remaining balance one redemption may cover.
     *
     * @param int      $voucherBalanceCents      voucher's remaining balance
     * @param int      $invoiceRemainingCents    amount_due - amount_paid
     * @param int|null $maxPerRegistrationCents  optional per-registration cap; null = no cap
     */
    public function computeAppliedAmount(
        int $voucherBalanceCents,
        int $invoiceRemainingCents,
        ?int $maxPerRegistrationCents = null,
    ): int {
        throw new \BadMethodCallException('Not implemented (TDD red phase).');
    }

    /**
     * Whether the voucher may be applied to the target occurrence right now.
     *
     * @param string $status               'active' | 'redeemed' | 'expired'
     * @param string|null $expiresAtIso    expiry timestamp, if any
     * @param int  $voucherEventId         0 = good for any event
     * @param bool $allOccurrences         true = every occurrence of the event (incl. later-added)
     * @param list<int> $listedOccurrenceIds consulted only when $allOccurrences is false
     */
    public function isApplicableToOccurrence(
        string $status,
        ?string $expiresAtIso,
        int $voucherEventId,
        bool $allOccurrences,
        array $listedOccurrenceIds,
        int $targetEventId,
        int $targetOccurrenceId,
        string $nowIso,
    ): bool {
        throw new \BadMethodCallException('Not implemented (TDD red phase).');
    }
}
