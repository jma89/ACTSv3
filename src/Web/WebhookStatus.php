<?php

declare(strict_types=1);

namespace Acts\Web;

/**
 * What the webhook endpoint did with a notification. The processor's retry
 * semantics make the distinction matter (webhooks docs: 10 failed attempts
 * deactivate the endpoint), so the outcome carries the HTTP status the edge
 * should answer with - see WebhookOutcome.
 */
enum WebhookStatus: string
{
    /** Verified + approved + recorded. A verified duplicate re-delivery is also Settled (the idempotent no-op happened inside settlement). */
    case Settled  = 'settled';
    /** Verified notification of a non-approval (decline/hold); nothing recorded. */
    case Declined = 'declined';
    /** Not applicable, unverifiable, or unmappable; nothing recorded, nothing to retry. */
    case Ignored  = 'ignored';
    /** OUR failure processing an actionable notification; the edge 5xxes so the processor retries. */
    case Error    = 'error';
}
