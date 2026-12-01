<?php

declare(strict_types=1);

namespace Acts\Payment;

/**
 * Processor abstraction (docs/slot-waitlist-payments.md, section 3).
 * Any processor snaps in by implementing this interface and registering a
 * factory; the active one is chosen via system_properties.payment_gateway.
 */
interface PaymentGateway
{
    public function name(): string;

    /** @return FlowType[] flows this implementation supports */
    public function supportedFlows(): array;

    /** Begin a charge. Redirect -> returns URL; ServerPost -> returns target +
     *  fields (or performs the API call). Card data never enters our process. */
    public function initiate(PaymentIntent $intent, FlowType $flow): InitiationResult;

    /** Synchronous response (return-URL params or posted form).
     *  MUST verify signature/hash before trusting anything. */
    public function handleResponse(ServerRequest $req): PaymentResult;

    /** Optional async notification; null if not applicable or verification failed. */
    public function handleWebhook(ServerRequest $req): ?PaymentResult;

    public function refund(string $gatewayTxId, string $amount): RefundResult;
}