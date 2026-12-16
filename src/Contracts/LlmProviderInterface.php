<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Contracts;

use Nixforest\AutoBot\Model\LlmResponse;

/**
 * Port abstracting LLM completion providers (Neuron AI, OpenAI, Gemini, or Null fallback).
 */
interface LlmProviderInterface
{
    public function isAvailable(): bool;

    public function complete(string $systemPrompt, string $userPrompt): LlmResponse;
}
