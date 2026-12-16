<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Model;

use DateTimeImmutable;

/**
 * Normalized item returned by any CrawlerInterface implementation (RSS, Web, Facebook).
 */
final readonly class CrawledItem
{
    /**
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public string $externalId,
        public string $title,
        public string $url,
        public string $contentMarkdown,
        public ?string $author = null,
        public ?DateTimeImmutable $publishedAt = null,
        public array $raw = [],
    ) {}
}
