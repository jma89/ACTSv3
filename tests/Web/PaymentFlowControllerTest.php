<?php

declare(strict_types=1);

namespace Acts\Tests\Web;

use Acts\Web\PaymentFlowController;
use PHPUnit\Framework\TestCase;

/**
 * The pure/static surface of the HTTP layer, unit-testable without a DB:
 * our own tracking reference embedded in processor URLs (Accept Hosted
 * docs: "URL-encode any name-value pairs embedded in the URL"). The
 * DB-touching controller paths are covered by tests/Integration/
 * PaymentFlowTest (host), per the project's unit/integration split.
 */
final class PaymentFlowControllerTest extends TestCase
{
    public function testInvoiceRefIsAppendedToPlainBaseUrls(): void
    {
        $this->assertSame(
            'https://camp.test/return?inv=42',
            PaymentFlowController::withInvoiceRef('https://camp.test/return', 42),
        );
        $this->assertSame(
            'http://127.0.0.1:8000/return?inv=42',
            PaymentFlowController::withInvoiceRef('http://127.0.0.1:8000/return', 42),
            'scheme/host/port/path survive the rebuild (the harness uses the IP literal)',
        );
    }

    public function testExistingQueryAndParamsArePreserved(): void
    {
        $this->assertSame(
            'https://camp.test/return?x=1&inv=42',
            PaymentFlowController::withInvoiceRef('https://camp.test/return?x=1', 42),
        );
        $this->assertSame(
            'https://camp.test/return?inv=42',
            PaymentFlowController::withInvoiceRef('https://camp.test/return?inv=9', 42),
            'our reference always wins over a stale one',
        );
        $this->assertSame(
            'https://camp.test/return?a=hello+world&inv=42',
            PaymentFlowController::withInvoiceRef('https://camp.test/return?a=hello+world', 42),
            'existing values round-trip (http_build_query form-encodes: + = space; decodes identically in parse_str/browsers)',
        );
    }

    public function testCancelledFlagIsEmbeddedForCancelUrls(): void
    {
        $this->assertSame(
            'https://camp.test/cancel?inv=42&cancelled=1',
            PaymentFlowController::withInvoiceRef('https://camp.test/cancel', 42, cancelled: true),
        );
    }
}
