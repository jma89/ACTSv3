<?php

declare(strict_types=1);

namespace Acts\Payment;

/** Outcome of a refund request. */
final class RefundResult
{
    public function __construct(
        public readonly bool $success,
        public readonly string $gatewayTxId,
        public readonly string $reason = '',
    ) {
    }
}