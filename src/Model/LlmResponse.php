<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Model;

/**
 * Result returned by LlmProviderInterface::complete().
 */
final readonly class LlmResponse
{
    /**
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public string $content,
        public int $promptTokens = 0,
        public int $completionTokens = 0,
        public string $model = '',
        public array $raw = [],
    ) {}
}
