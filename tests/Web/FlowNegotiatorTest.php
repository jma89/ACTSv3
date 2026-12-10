<?php

declare(strict_types=1);

namespace Acts\Tests\Web;

use Acts\Payment\FlowNegotiator;
use Acts\Payment\FlowType;
use PHPUnit\Framework\TestCase;

/**
 * Flow negotiation (docs/slot-waitlist-payments.md section 3): the chosen
 * flow = gateway.supportedFlows() ∩ the configured preference
 * (system_properties.payment_flow); no preference -> the gateway's primary
 * (first supported) flow. An empty intersection is a loud error, never a
 * silent fallback.
 */
final class FlowNegotiatorTest extends TestCase
{
    public function testNoPreferenceYieldsTheGatewayPrimary(): void
    {
        $this->assertSame(FlowType::Redirect, FlowNegotiator::negotiate([FlowType::Redirect], null));
        $this->assertSame(FlowType::Redirect, FlowNegotiator::negotiate([FlowType::Redirect], ''));
        $this->assertSame(
            FlowType::Redirect,
            FlowNegotiator::negotiate([FlowType::Redirect, FlowType::ServerPost], null),
            'first supported flow = primary when no preference is configured',
        );
    }

    public function testMatchingPreferenceWins(): void
    {
        $this->assertSame(
            FlowType::ServerPost,
            FlowNegotiator::negotiate([FlowType::Redirect, FlowType::ServerPost], 'server_post'),
        );
        $this->assertSame(
            FlowType::Redirect,
            FlowNegotiator::negotiate([FlowType::Redirect, FlowType::ServerPost], 'redirect'),
            'whitespace around the configured value is tolerated',
        );
    }

    public function testUnsupportedPreferenceIsLoud(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not supported');
        FlowNegotiator::negotiate([FlowType::Redirect], 'server_post');
    }

    public function testUnknownPreferenceIsLoud(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unknown');
        FlowNegotiator::negotiate([FlowType::Redirect], 'telepathy');
    }

    public function testGatewayWithNoFlowsIsLoud(): void
    {
        $this->expectException(\RuntimeException::class);
        FlowNegotiator::negotiate([], null);
    }
}
