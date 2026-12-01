<?php

declare(strict_types=1);

namespace Acts\Payment;

/**
 * Framework-agnostic view of an incoming HTTP request (return URL or posted
 * form). The framework layer adapts the real request to this at the edge.
 *
 * @param array<string, string> $query
 * @param array<string, string> $post
 */
final class ServerRequest
{
    public function __construct(
        private readonly array $query = [],
        private readonly array $post = [],
    ) {
    }

    /** Merged parameter (POST wins over query); null when absent. */
    public function param(string $name): ?string
    {
        return (array_merge($this->query, $this->post))[$name] ?? null;
    }
}