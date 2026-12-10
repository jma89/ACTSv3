<?php

declare(strict_types=1);

namespace Acts\Web;

/**
 * Webhook endpoint result + the HTTP status the framework edge should return.
 * The webhooks docs are explicit: ACK (200) promptly anything that will not
 * change on retry, or the processor deactivates the webhook after 10 attempts;
 * only our own processing failure (Error) should 5xx, so the notification is
 * retried with backoff.
 */
final class WebhookOutcome
{
    public function __construct(
        public readonly WebhookStatus $status,
        public readonly string $reason = '',
    ) {
    }

    public function httpStatus(): int
    {
        return $this->status === WebhookStatus::Error ? 500 : 200;
    }
}
