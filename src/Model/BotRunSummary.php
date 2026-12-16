<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Model;

/**
 * Aggregated metrics produced by a BotEngine execution pass.
 */
final class BotRunSummary
{
    /** @var list<string> */
    public array $errors = [];

    /** @var list<array<string, mixed>> */
    public array $previewActions = [];

    public function __construct(
        public int $rulesEvaluated = 0,
        public int $publishedCount = 0,
        public int $draftedCount = 0,
        public int $skippedDuplicates = 0,
        public int $skippedRateLimit = 0,
    ) {}
}
