<?php

declare(strict_types=1);

namespace Acts\Payment;

/**
 * What the merchant wants charged. Card data never appears here - in the
 * Redirect flow the customer enters it on the processor's hosted page.
 *
 * @param array<string, string> $customer optional prefill: firstName,
 *        lastName (billTo) and email - names only, never card data
 */
final class PaymentIntent
{
    public function __construct(
        public readonly int $amountCents,
        public readonly string $orderDescription,
        public readonly string $invoiceNumber,
        public readonly string $returnUrl,
        public readonly ?string $cancelUrl = null,
        public readonly array $customer = [],
    ) {
    }
}