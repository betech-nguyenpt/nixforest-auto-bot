<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Config;

use function is_array;

/**
 * Complete configuration rule for a single automated bot workflow.
 */
final readonly class BotRule
{
    public function __construct(
        public ?int $id,
        public string $name,
        public bool $enabled,
        public int $ownerUserId,
        public int $targetChannelId,
        public TriggerConfig $trigger,
        public SourceConfig $source,
        public GuardrailConfig $guardrails,
        public ?int $targetThreadId = null,
        public ?string $originalPrompt = null,
        public int $createdBy = 0,
    ) {}

    public function withId(int $id): self
    {
        return new self(
            id: $id,
            name: $this->name,
            enabled: $this->enabled,
            ownerUserId: $this->ownerUserId,
            targetChannelId: $this->targetChannelId,
            trigger: $this->trigger,
            source: $this->source,
            guardrails: $this->guardrails,
            targetThreadId: $this->targetThreadId,
            originalPrompt: $this->originalPrompt,
            createdBy: $this->createdBy,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: isset($data['id']) ? (int) $data['id'] : null,
            name: (string) ($data['name'] ?? 'Unnamed Bot'),
            enabled: (bool) ($data['enabled'] ?? true),
            ownerUserId: (int) ($data['owner_user_id'] ?? $data['ownerUserId'] ?? 0),
            targetChannelId: (int) ($data['target_channel_id'] ?? $data['targetChannelId'] ?? 0),
            trigger: TriggerConfig::fromArray(is_array($data['trigger'] ?? null) ? $data['trigger'] : []),
            source: SourceConfig::fromArray(is_array($data['source'] ?? null) ? $data['source'] : []),
            guardrails: GuardrailConfig::fromArray(is_array($data['guardrails'] ?? null) ? $data['guardrails'] : []),
            targetThreadId: isset($data['target_thread_id']) ? (int) $data['target_thread_id'] : (isset($data['targetThreadId']) ? (int) $data['targetThreadId'] : null),
            originalPrompt: isset($data['original_prompt']) ? (string) $data['original_prompt'] : (isset($data['originalPrompt']) ? (string) $data['originalPrompt'] : null),
            createdBy: (int) ($data['created_by'] ?? $data['createdBy'] ?? 0),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'enabled' => $this->enabled,
            'owner_user_id' => $this->ownerUserId,
            'target_channel_id' => $this->targetChannelId,
            'target_thread_id' => $this->targetThreadId,
            'original_prompt' => $this->originalPrompt,
            'created_by' => $this->createdBy,
            'trigger' => $this->trigger->toArray(),
            'source' => $this->source->toArray(),
            'guardrails' => $this->guardrails->toArray(),
        ];
    }
}
