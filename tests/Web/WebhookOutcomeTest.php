<?php

declare(strict_types=1);

namespace Acts\Tests\Web;

use Acts\Web\WebhookOutcome;
use Acts\Web\WebhookStatus;
use PHPUnit\Framework\TestCase;

/**
 * Webhook outcome -> HTTP status mapping. The webhooks docs are explicit:
 * ACK (200) anything that will not change on retry, or the processor
 * deactivates the endpoint after 10 attempts; only OUR processing failure
 * (Error) should 5xx so the notification is retried.
 */
final class WebhookOutcomeTest extends TestCase
{
    public function testAcknowledgedOutcomesMapTo200(): void
    {
        foreach ([WebhookStatus::Settled, WebhookStatus::Declined, WebhookStatus::Ignored] as $status) {
            $this->assertSame(200, (new WebhookOutcome($status, 'x'))->httpStatus(), $status->value);
        }
    }

    public function testProcessingFailureMapsTo500SoTheProcessorRetries(): void
    {
        $this->assertSame(500, (new WebhookOutcome(WebhookStatus::Error, 'db down'))->httpStatus());
    }

    public function testReasonDefaultsToEmpty(): void
    {
        $this->assertSame('', (new WebhookOutcome(WebhookStatus::Ignored))->reason);
    }
}
