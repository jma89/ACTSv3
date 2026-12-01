<?php

declare(strict_types=1);

namespace Acts\Payment;

/**
 * Result of initiate(): where to send the browser and what to POST.
 * Redirect flow: target is the processor's hosted form URL and fields carry
 * the (signed) form token; ServerPost: target + processor fields.
 *
 * @param array<string, string> $fields
 */
final class InitiationResult
{
    public function __construct(
        public readonly FlowType $flow,
        public readonly string $target,
        public readonly array $fields = [],
    ) {
    }
}