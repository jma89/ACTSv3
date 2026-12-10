<?php

declare(strict_types=1);

namespace Acts\Payment;

/**
 * Framework-agnostic view of an incoming HTTP request (return URL, posted
 * form, or webhook notification). The framework layer adapts the real
 * request to this at the edge.
 *
 * The webhook settle channel (owner decision 2026-12-10) needs the EXACT
 * raw body bytes - X-ANET-Signature is an HMAC-SHA512 over the body, so
 * any re-encoding breaks verification - plus the signature header.
 */
final class ServerRequest
{
    /** @var array<string, string> header names lowercased */
    private readonly array $headers;

    /**
     * @param array<string, string> $query
     * @param array<string, string> $post
     * @param array<string, string> $headers any case; normalized to lower here
     * @param string|null $rawBody byte-exact request body (webhooks)
     */
    public function __construct(
        private readonly array $query = [],
        private readonly array $post = [],
        array $headers = [],
        private readonly ?string $rawBody = null,
    ) {
        $this->headers = array_change_key_case($headers, CASE_LOWER);
    }

    /** Merged parameter (POST wins over query); null when absent. */
    public function param(string $name): ?string
    {
        return (array_merge($this->query, $this->post))[$name] ?? null;
    }

    /** Request header value (case-insensitive lookup); null when absent. */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** Byte-exact request body; null when not captured. */
    public function body(): ?string
    {
        return $this->rawBody;
    }
}