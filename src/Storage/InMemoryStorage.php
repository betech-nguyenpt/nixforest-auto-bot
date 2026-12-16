<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Storage;

use DateTimeImmutable;
use Nixforest\AutoBot\Config\BotRule;
use Nixforest\AutoBot\Contracts\StorageInterface;
use Nixforest\AutoBot\Model\QueueItem;

use function array_values;
use function count;

/**
 * In-memory implementation of StorageInterface for unit tests and dry-run simulations.
 */
final class InMemoryStorage implements StorageInterface
{
    /** @var array<int, BotRule> */
    private array $rules = [];

    /** @var array<int, array<string, DateTimeImmutable>> */
    private array $processed = [];

    /** @var array<int, array<string, int>> */
    private array $dailyPublishCounts = [];

    /** @var array<int, QueueItem> */
    private array $queue = [];

    /** @var list<array<string, mixed>> */
    public array $runLogs = [];

    private int $nextRuleId = 1;
    private int $nextQueueId = 1;

    public function getEnabledRules(): array
    {
        $enabled = [];
        foreach ($this->rules as $rule) {
            if ($rule->enabled) {
                $enabled[] = $rule;
            }
        }
        return $enabled;
    }

    public function getRuleById(int $ruleId): ?BotRule
    {
        return $this->rules[$ruleId] ?? null;
    }

    public function saveRule(BotRule $rule): BotRule
    {
        if ($rule->id === null || $rule->id <= 0) {
            $id = $this->nextRuleId++;
            $rule = $rule->withId($id);
        } else {
            if ($rule->id >= $this->nextRuleId) {
                $this->nextRuleId = $rule->id + 1;
            }
        }

        $this->rules[(int) $rule->id] = $rule;
        return $rule;
    }

    public function hasProcessed(int $ruleId, string $dedupKey): bool
    {
        return isset($this->processed[$ruleId][$dedupKey]);
    }

    public function markProcessed(int $ruleId, string $dedupKey, ?DateTimeImmutable $processedAt = null): void
    {
        $at = $processedAt ?? new DateTimeImmutable();
        $this->processed[$ruleId][$dedupKey] = $at;

        $dayKey = $at->format('Y-m-d');
        $this->dailyPublishCounts[$ruleId][$dayKey] = ($this->dailyPublishCounts[$ruleId][$dayKey] ?? 0) + 1;
    }

    public function countPublishedToday(int $ruleId, DateTimeImmutable $now): int
    {
        return $this->dailyPublishCounts[$ruleId][$now->format('Y-m-d')] ?? 0;
    }

    public function enqueueItem(QueueItem $item): QueueItem
    {
        if ($item->id === null || $item->id <= 0) {
            $item = $item->withId($this->nextQueueId++);
        } elseif ($item->id >= $this->nextQueueId) {
            $this->nextQueueId = $item->id + 1;
        }

        $this->queue[(int) $item->id] = $item;
        return $item;
    }

    public function getQueueItemById(int $itemId): ?QueueItem
    {
        return $this->queue[$itemId] ?? null;
    }

    public function pullDueQueueItems(int $ruleId, DateTimeImmutable $now, int $limit): array
    {
        $items = [];
        foreach ($this->queue as $item) {
            if ($item->ruleId !== $ruleId || $item->status !== QueueItem::STATUS_PENDING) {
                continue;
            }
            if ($item->scheduledAt !== null && $item->scheduledAt > $now) {
                continue;
            }
            $items[] = $item;
            if (count($items) >= $limit) {
                break;
            }
        }

        return array_values($items);
    }

    public function updateQueueItemStatus(int $itemId, string $status, ?string $error = null): void
    {
        if (!isset($this->queue[$itemId])) {
            return;
        }
        $existing = $this->queue[$itemId];
        $meta = $existing->meta;
        if ($error !== null) {
            $meta['error'] = $error;
        }

        $this->queue[$itemId] = new QueueItem(
            id: $existing->id,
            ruleId: $existing->ruleId,
            title: $existing->title,
            body: $existing->body,
            targetChannelId: $existing->targetChannelId,
            targetThreadId: $existing->targetThreadId,
            dedupKey: $existing->dedupKey,
            status: $status,
            scheduledAt: $existing->scheduledAt,
            createdAt: $existing->createdAt,
            meta: $meta,
        );
    }

    public function recordRunLog(
        int $ruleId,
        string $status,
        array $stats,
        ?string $error = null,
        ?DateTimeImmutable $ranAt = null,
    ): void {
        $this->runLogs[] = [
            'rule_id' => $ruleId,
            'status' => $status,
            'stats' => $stats,
            'error' => $error,
            'ran_at' => ($ranAt ?? new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * @return list<QueueItem>
     */
    public function getAllQueueItems(): array
    {
        return array_values($this->queue);
    }
}
