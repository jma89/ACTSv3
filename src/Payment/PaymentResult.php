<?php

declare(strict_types=1);

namespace Acts\Payment;

/** Verified outcome of a payment response. */
final class PaymentResult
{
    public function __construct(
        public readonly bool $approved,
        public readonly string $gatewayTxId,
        public readonly int $amountCents = 0,
        /** Last4 as returned by the processor (metadata only). */
        public readonly ?string $cardLast4 = null,
        public readonly string $reason = '',
    ) {
    }
}