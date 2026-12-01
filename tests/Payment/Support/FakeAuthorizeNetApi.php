<?php

declare(strict_types=1);

namespace Acts\Tests\Payment\Support;

/**
 * Offline stand-in for the Authorize.net API: records every request and
 * replays queued JSON responses (recorded fixtures). Injected into
 * AuthorizeNetGateway via its transport seam.
 */
final class FakeAuthorizeNetApi
{
    /** @var list<array{endpoint: string, request: array}> */
    public array $calls = [];

    /** @var list<array> */
    private array $responses;

    /** @param list<array> $responses queued JSON response bodies, in order */
    public function __construct(array $responses)
    {
        $this->responses = $responses;
    }

    /** The transport callable to inject into AuthorizeNetGateway. */
    public function handler(): callable
    {
        return fn (string $endpoint, array $request): array => $this->respond($endpoint, $request);
    }

    public function respond(string $endpoint, array $request): array
    {
        $this->calls[] = ['endpoint' => $endpoint, 'request' => $request];
        if ($this->responses === []) {
            throw new \RuntimeException('FakeAuthorizeNetApi: no queued response for ' . $endpoint);
        }
        return ['status' => 200, 'body' => json_encode(array_shift($this->responses))];
    }
}