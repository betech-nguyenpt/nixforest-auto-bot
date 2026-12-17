<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Llm;

use InvalidArgumentException;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Providers\Anthropic\Anthropic;
use NeuronAI\Providers\Gemini\Gemini;
use NeuronAI\Providers\Ollama\Ollama;
use NeuronAI\Providers\OpenAI\OpenAI;
use Nixforest\AutoBot\Contracts\LlmProviderInterface;
use Nixforest\AutoBot\Model\LlmResponse;

use function strtolower;
use function trim;

/**
 * Multi-provider LLM adapter backed by neuron-core/neuron-ai
 * (supports Gemini, OpenAI, Anthropic Claude, and local Ollama).
 */
final readonly class NeuronAiLlmProvider implements LlmProviderInterface
{
    public function __construct(
        private ?AIProviderInterface $provider,
        private string $modelName = '',
    ) {}

    /**
     * Builds an LlmProviderInterface from a simple driver + config array.
     *
     * @param array<string, mixed> $config Keys: api_key, model, url, max_tokens
     */
    public static function fromConfig(string $driver, array $config = []): LlmProviderInterface
    {
        $normalized = strtolower(trim($driver));
        if ($normalized === '' || $normalized === 'none' || $normalized === 'null') {
            return new NullLlmProvider();
        }

        $apiKey = trim((string) ($config['api_key'] ?? ''));
        $model = trim((string) ($config['model'] ?? ''));

        return match ($normalized) {
            'gemini' => $apiKey === ''
                ? throw new InvalidArgumentException('Gemini driver requires api_key.')
                : new self(
                    new Gemini($apiKey, $model !== '' ? $model : 'gemini-2.0-flash'),
                    $model !== '' ? $model : 'gemini-2.0-flash',
                ),
            'openai' => $apiKey === ''
                ? throw new InvalidArgumentException('OpenAI driver requires api_key.')
                : new self(
                    new OpenAI($apiKey, $model !== '' ? $model : 'gpt-4o-mini'),
                    $model !== '' ? $model : 'gpt-4o-mini',
                ),
            'anthropic', 'claude' => $apiKey === ''
                ? throw new InvalidArgumentException('Anthropic driver requires api_key.')
                : new self(
                    new Anthropic(
                        key: $apiKey,
                        model: $model !== '' ? $model : 'claude-3-5-haiku-latest',
                        max_tokens: (int) ($config['max_tokens'] ?? 4096),
                    ),
                    $model !== '' ? $model : 'claude-3-5-haiku-latest',
                ),
            'ollama' => new self(
                new Ollama(
                    url: trim((string) ($config['url'] ?? 'http://localhost:11434/api')) ?: 'http://localhost:11434/api',
                    model: $model !== '' ? $model : 'llama3.1',
                ),
                $model !== '' ? $model : 'llama3.1',
            ),
            default => throw new InvalidArgumentException('Unsupported LLM driver: ' . $driver),
        };
    }

    public function isAvailable(): bool
    {
        return $this->provider !== null;
    }

    public function complete(string $systemPrompt, string $userPrompt): LlmResponse
    {
        if ($this->provider === null) {
            return new LlmResponse(content: '', model: 'null');
        }

        $this->provider->systemPrompt($systemPrompt);
        $reply = $this->provider->chat(new UserMessage($userPrompt))->message();
        $usage = $reply->getUsage();

        return new LlmResponse(
            content: (string) $reply->getContent(),
            promptTokens: $usage?->inputTokens ?? 0,
            completionTokens: $usage?->outputTokens ?? 0,
            model: $this->modelName,
        );
    }
}
