<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Model;

use DateTimeImmutable;

/**
 * Represents a queued post or draft awaiting publishing or human approval.
 */
final readonly class QueueItem
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_FAILED = 'failed';

    /**
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public ?int $id,
        public int $ruleId,
        public string $title,
        public string $body,
        public int $targetChannelId,
        public ?int $targetThreadId = null,
        public string $dedupKey = '',
        public string $status = self::STATUS_PENDING,
        public ?DateTimeImmutable $scheduledAt = null,
        public ?DateTimeImmutable $createdAt = null,
        public array $meta = [],
    ) {}

    public function withId(int $id): self
    {
        return new self(
            id: $id,
            ruleId: $this->ruleId,
            title: $this->title,
            body: $this->body,
            targetChannelId: $this->targetChannelId,
            targetThreadId: $this->targetThreadId,
            dedupKey: $this->dedupKey,
            status: $this->status,
            scheduledAt: $this->scheduledAt,
            createdAt: $this->createdAt,
            meta: $this->meta,
        );
    }

    public function withStatus(string $status): self
    {
        return new self(
            id: $this->id,
            ruleId: $this->ruleId,
            title: $this->title,
            body: $this->body,
            targetChannelId: $this->targetChannelId,
            targetThreadId: $this->targetThreadId,
            dedupKey: $this->dedupKey,
            status: $status,
            scheduledAt: $this->scheduledAt,
            createdAt: $this->createdAt,
            meta: $this->meta,
        );
    }
}
