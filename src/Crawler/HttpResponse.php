<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Crawler;

/**
 * Immutable HTTP response returned by SafeHttpClient.
 */
final readonly class HttpResponse
{
    /**
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        public int $statusCode,
        public string $body,
        public string $effectiveUrl,
        public array $headers = [],
    ) {}
}
