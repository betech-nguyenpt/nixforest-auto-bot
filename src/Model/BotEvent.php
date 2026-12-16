<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Model;

use DateTimeImmutable;

/**
 * Represents a domain event dispatched by the host application to trigger event-driven bot rules.
 */
final readonly class BotEvent
{
    public DateTimeImmutable $occurredAt;

    /**
     * @param string $name Event identifier (e.g. 'member.joined', 'mention.received', 'keyword.matched').
     * @param array<string, mixed> $payload Event context (e.g. user_id, username, channel_id, thread_id, comment_id, text).
     */
    public function __construct(
        public string $name,
        public array $payload = [],
        ?DateTimeImmutable $occurredAt = null,
    ) {
        $this->occurredAt = $occurredAt ?? new DateTimeImmutable();
    }
}
