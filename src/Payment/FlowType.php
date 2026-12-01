<?php

declare(strict_types=1);

namespace Acts\Payment;

/** Payment flow negotiation (docs/slot-waitlist-payments.md, section 3). */
enum FlowType: string
{
    case Redirect   = 'redirect';     // full redirect to processor-hosted page
    case ServerPost = 'server_post';  // server posts payment data to processor
}