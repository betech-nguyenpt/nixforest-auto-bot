<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Llm;

use Nixforest\AutoBot\Contracts\LlmProviderInterface;
use Nixforest\AutoBot\Model\LlmResponse;

/**
 * Zero-cost fallback LLM provider for template-only rules or environments without AI API keys.
 */
final readonly class NullLlmProvider implements LlmProviderInterface
{
    public function isAvailable(): bool
    {
        return false;
    }

    public function complete(string $systemPrompt, string $userPrompt): LlmResponse
    {
        return new LlmResponse(content: '', model: 'null');
    }
}
