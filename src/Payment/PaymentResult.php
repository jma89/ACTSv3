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
        /**
         * Our own order.invoiceNumber echoed back by the processor (recorded
         * 2026-12-10: getTransactionDetails carries order.invoiceNumber).
         * The webhook settle channel maps it to the registration - the
         * notification payload alone only carries the transaction id.
         * Null when the details carry no order block.
         */
        public readonly ?string $invoiceNumber = null,
    ) {
    }
}