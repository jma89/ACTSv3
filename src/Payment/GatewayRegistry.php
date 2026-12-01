<?php

declare(strict_types=1);

namespace Acts\Payment;

/** Resolves the active gateway by name (system_properties.payment_gateway). */
final class GatewayRegistry
{
    /** @param array<string, callable(): PaymentGateway> $factories */
    public function __construct(private readonly array $factories)
    {
    }

    public function make(string $name): PaymentGateway
    {
        if (!isset($this->factories[$name]) || !is_callable($this->factories[$name])) {
            throw new \RuntimeException("unknown payment gateway: {$name}");
        }
        return ($this->factories[$name])();
    }
}