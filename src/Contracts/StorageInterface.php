<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Contracts;

use DateTimeImmutable;
use Nixforest\AutoBot\Config\BotRule;
use Nixforest\AutoBot\Model\QueueItem;

/**
 * Persistence port for bot rules, deduplication history, content queue, and audit logs.
 */
interface StorageInterface
{
    /**
     * @return list<BotRule>
     */
    public function getEnabledRules(): array;

    public function getRuleById(int $ruleId): ?BotRule;

    public function saveRule(BotRule $rule): BotRule;

    public function hasProcessed(int $ruleId, string $dedupKey): bool;

    public function markProcessed(int $ruleId, string $dedupKey, ?DateTimeImmutable $processedAt = null): void;

    public function countPublishedToday(int $ruleId, DateTimeImmutable $now): int;

    public function enqueueItem(QueueItem $item): QueueItem;

    public function getQueueItemById(int $itemId): ?QueueItem;

    /**
     * @return list<QueueItem>
     */
    public function pullDueQueueItems(int $ruleId, DateTimeImmutable $now, int $limit): array;

    public function updateQueueItemStatus(int $itemId, string $status, ?string $error = null): void;

    /**
     * @param array<string, mixed> $stats
     */
    public function recordRunLog(
        int $ruleId,
        string $status,
        array $stats,
        ?string $error = null,
        ?DateTimeImmutable $ranAt = null,
    ): void;
}
