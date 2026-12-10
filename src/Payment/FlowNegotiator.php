<?php

declare(strict_types=1);

namespace Acts\Payment;

/**
 * Flow negotiation (docs/slot-waitlist-payments.md, section 3): the chosen
 * flow = gateway.supportedFlows() ∩ the configured preference
 * (system_properties.payment_flow). No preference -> the gateway's primary
 * (first supported) flow. An empty intersection is a loud error, never a
 * silent fallback - a misconfigured processor must fail at the edge, not
 * surprise the customer mid-payment.
 */
final class FlowNegotiator
{
    /** @param list<FlowType> $supportedFlows */
    public static function negotiate(array $supportedFlows, ?string $preferred): FlowType
    {
        if ($supportedFlows === []) {
            throw new \RuntimeException('the gateway supports no payment flows');
        }
        if ($preferred === null || trim($preferred) === '') {
            return $supportedFlows[0];
        }
        $wanted = FlowType::tryFrom(trim($preferred));
        if ($wanted === null) {
            throw new \RuntimeException("unknown configured flow preference '{$preferred}' (expected: redirect | server_post)");
        }
        if (!in_array($wanted, $supportedFlows, true)) {
            $supported = implode(', ', array_map(static fn (FlowType $f): string => $f->value, $supportedFlows));
            throw new \RuntimeException("configured flow '{$wanted->value}' is not supported by this gateway (supported: {$supported})");
        }

        return $wanted;
    }
}
