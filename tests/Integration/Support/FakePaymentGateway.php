<?php

declare(strict_types=1);

namespace Acts\Tests\Integration\Support;

use Acts\Payment\FlowType;
use Acts\Payment\InitiationResult;
use Acts\Payment\PaymentGateway;
use Acts\Payment\PaymentIntent;
use Acts\Payment\PaymentResult;
use Acts\Payment\RefundResult;
use Acts\Payment\ServerRequest;

/**
 * Offline stand-in for a real processor in the gateway-wiring integration
 * tests: records calls in order, replays configured results. The gateway
 * contract itself is unit-tested in tests/Payment and live-verified by the
 * probes in Z:\tmp - this fake keeps the wiring tests network- and
 * money-free.
 */
final class FakePaymentGateway implements PaymentGateway
{
    /** @var list<array<string, mixed>> every call, in order */
    public array $calls = [];

    public InitiationResult $initiationResult;
    public RefundResult $refundResult;
    public ?\RuntimeException $refundThrows = null;

    /** What handleWebhook() returns (null = not applicable/unverified, per the contract). */
    public ?PaymentResult $webhookResult = null;

    public function __construct()
    {
        $this->initiationResult = new InitiationResult(FlowType::Redirect, 'https://fake.gateway.test/pay', ['token' => 'FAKE-TOKEN']);
        $this->refundResult = new RefundResult(true, 'FAKE-REFUND-TX', 'fake refund');
    }

    public function name(): string
    {
        return 'fake_gateway';
    }

    public function supportedFlows(): array
    {
        return [FlowType::Redirect];
    }

    public function initiate(PaymentIntent $intent, FlowType $flow): InitiationResult
    {
        $this->calls[] = ['method' => 'initiate', 'intent' => $intent, 'flow' => $flow];
        return $this->initiationResult;
    }

    public function handleResponse(ServerRequest $req): PaymentResult
    {
        throw new \LogicException('FakePaymentGateway::handleResponse is not used by the wiring tests');
    }

    public function handleWebhook(ServerRequest $req): ?PaymentResult
    {
        $this->calls[] = ['method' => 'webhook'];
        return $this->webhookResult;
    }

    public function refund(string $gatewayTxId, string $amount): RefundResult
    {
        $this->calls[] = ['method' => 'refund', 'gatewayTxId' => $gatewayTxId, 'amount' => $amount];
        if ($this->refundThrows !== null) {
            throw $this->refundThrows;
        }
        return $this->refundResult;
    }
}