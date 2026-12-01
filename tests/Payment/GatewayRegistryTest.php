<?php

declare(strict_types=1);

namespace Acts\Tests\Payment;

use Acts\Payment\AuthorizeNetGateway;
use Acts\Payment\GatewayRegistry;
use PHPUnit\Framework\TestCase;

/**
 * GatewayRegistry (docs/slot-waitlist-payments.md, section 3): the active
 * gateway is resolved by name from system_properties.payment_gateway.
 */
final class GatewayRegistryTest extends TestCase
{
    public function testMakeReturnsTheRegisteredGateway(): void
    {
        $gateway = new AuthorizeNetGateway(
            'login', 'key', str_repeat('ab', 16), true,
            static fn (): array => ['status' => 200, 'body' => '{}'],
        );
        $registry = new GatewayRegistry(['authorize_net' => static fn () => $gateway]);

        $this->assertSame($gateway, $registry->make('authorize_net'));
    }

    public function testUnknownGatewayNameThrows(): void
    {
        $registry = new GatewayRegistry([]);

        $this->expectException(\RuntimeException::class);
        $registry->make('stripe');
    }
}