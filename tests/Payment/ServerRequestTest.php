<?php

declare(strict_types=1);

namespace Acts\Tests\Payment;

use Acts\Payment\ServerRequest;
use PHPUnit\Framework\TestCase;

/**
 * ServerRequest value object: the framework-agnostic request view.
 * The webhook settle channel (owner decision 2026-12-10) needs the EXACT
 * raw body bytes (X-ANET-Signature = HMAC-SHA512 over the body) plus the
 * signature header; the param() merge behavior pins the return-URL/POST
 * channel for the existing callers.
 */
final class ServerRequestTest extends TestCase
{
    public function testParamMergesPostOverQuery(): void
    {
        $req = new ServerRequest(query: ['a' => '1', 'shared' => 'query'], post: ['shared' => 'post']);

        $this->assertSame('1', $req->param('a'));
        $this->assertSame('post', $req->param('shared'), 'POST wins over query');
        $this->assertNull($req->param('missing'));
    }

    public function testHeaderLookupIsCaseInsensitive(): void
    {
        // The edge adapter may pass header names in any case; lookups normalize.
        $req = new ServerRequest(headers: ['X-ANET-Signature' => 'abc123']);

        $this->assertSame('abc123', $req->header('x-anet-signature'));
        $this->assertSame('abc123', $req->header('X-ANET-SIGNATURE'));
        $this->assertNull($req->header('content-type'));
    }

    public function testBodyReturnsExactBytesAndDefaultsToNull(): void
    {
        $req = new ServerRequest(rawBody: '{"a":1}');

        $this->assertSame('{"a":1}', $req->body(), 'webhook signature verification needs byte-exact body');
        $this->assertNull((new ServerRequest())->body());
        $this->assertNull((new ServerRequest())->header('x-anet-signature'));
    }
}
