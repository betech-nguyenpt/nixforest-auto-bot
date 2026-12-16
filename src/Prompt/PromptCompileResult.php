<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Prompt;

use Nixforest\AutoBot\Config\BotRule;

/**
 * Output produced by PromptRuleCompiler::compile().
 */
final readonly class PromptCompileResult
{
    /**
     * @param list<string> $warnings
     */
    public function __construct(
        public BotRule $rule,
        public string $explanation,
        public bool $usedFallback = false,
        public array $warnings = [],
    ) {}
}
