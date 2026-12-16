<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Storage;

use DateTimeImmutable;
use InvalidArgumentException;
use Nixforest\AutoBot\Config\BotRule;
use Nixforest\AutoBot\Config\GuardrailConfig;
use Nixforest\AutoBot\Config\SourceConfig;
use Nixforest\AutoBot\Config\TriggerConfig;
use Nixforest\AutoBot\Contracts\StorageInterface;
use Nixforest\AutoBot\Model\QueueItem;
use PDO;

use function array_slice;
use function in_array;
use function is_array;
use function json_decode;
use function json_encode;
use function max;
use function preg_match;
use function strtolower;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Portable PDO-backed StorageInterface supporting MySQL, PostgreSQL, and SQLite.
 * Ideal for quick drop-in integration in Yii 2, Yii 3, Laravel, or standalone PHP apps.
 */
final class PdoStorage implements StorageInterface
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $tablePrefix = 'autobot_',
    ) {
        if (preg_match('/^[a-zA-Z0-9_]*$/', $this->tablePrefix) !== 1) {
            throw new InvalidArgumentException('Invalid table prefix: only alphanumeric characters and underscores are permitted.');
        }
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /**
     * Creates the 4 autobot tables if they do not exist yet (supports sqlite, mysql, pgsql).
     */
    public function ensureSchema(): void
    {
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $tRules = $this->table('rules');
        $tQueue = $this->table('queue');
        $tProc = $this->table('processed');
        $tLogs = $this->table('run_logs');

        if ($driver === 'sqlite') {
            $pk = 'INTEGER PRIMARY KEY AUTOINCREMENT';
            $text = 'TEXT';
            $dt = 'TEXT';
        } elseif ($driver === 'pgsql') {
            $pk = 'SERIAL PRIMARY KEY';
            $text = 'TEXT';
            $dt = 'TIMESTAMP';
        } else {
            $pk = 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
            $text = 'MEDIUMTEXT';
            $dt = 'DATETIME';
        }

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS {$tRules} (
                id {$pk},
                name VARCHAR(150) NOT NULL,
                owner_user_id INT NOT NULL DEFAULT 1,
                target_channel_id INT NOT NULL DEFAULT 0,
                target_thread_id INT NULL,
                trigger_type VARCHAR(32) NOT NULL DEFAULT 'cron',
                cron_expression VARCHAR(64) NULL,
                event_name VARCHAR(64) NULL,
                keywords_json TEXT NULL,
                timezone VARCHAR(64) NOT NULL DEFAULT 'UTC',
                source_type VARCHAR(32) NOT NULL DEFAULT 'template',
                source_config_json {$text} NOT NULL,
                guardrails_json TEXT NOT NULL,
                original_prompt TEXT NULL,
                enabled TINYINT NOT NULL DEFAULT 1,
                created_by INT NOT NULL DEFAULT 0,
                created_at {$dt} NOT NULL,
                updated_at {$dt} NULL
            )
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS {$tQueue} (
                id {$pk},
                rule_id INT NOT NULL,
                title VARCHAR(255) NOT NULL DEFAULT '',
                body {$text} NOT NULL,
                target_channel_id INT NOT NULL DEFAULT 0,
                target_thread_id INT NULL,
                dedup_key VARCHAR(191) NOT NULL DEFAULT '',
                queue_status VARCHAR(24) NOT NULL DEFAULT 'pending',
                meta_json TEXT NULL,
                scheduled_at {$dt} NULL,
                created_at {$dt} NOT NULL,
                updated_at {$dt} NULL
            )
        ");

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS {$tProc} (
                id {$pk},
                rule_id INT NOT NULL,
                dedup_key VARCHAR(191) NOT NULL,
                processed_date DATE NOT NULL,
                created_at {$dt} NOT NULL
            )
        ");
        if ($driver === 'sqlite' || $driver === 'pgsql') {
            $this->pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_{$this->tablePrefix}proc ON {$tProc} (rule_id, dedup_key)");
        } else {
            try {
                $this->pdo->exec("CREATE UNIQUE INDEX uq_{$this->tablePrefix}proc ON {$tProc} (rule_id, dedup_key)");
            } catch (\Throwable) {
                // Index already exists
            }
        }

        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS {$tLogs} (
                id {$pk},
                rule_id INT NOT NULL,
                run_status VARCHAR(24) NOT NULL DEFAULT 'ok',
                stats_json TEXT NULL,
                error_message TEXT NULL,
                ran_at {$dt} NOT NULL
            )
        ");
    }

    public function getEnabledRules(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM ' . $this->table('rules') . ' WHERE enabled = 1 ORDER BY id ASC');
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $rules = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $rules[] = $this->hydrateRule($row);
            }
        }
        return $rules;
    }

    public function getRuleById(int $ruleId): ?BotRule
    {
        if ($ruleId <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->table('rules') . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $ruleId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrateRule($row) : null;
    }

    public function saveRule(BotRule $rule): BotRule
    {
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $params = [
            'name' => $rule->name,
            'owner_user_id' => $rule->ownerUserId,
            'target_channel_id' => $rule->targetChannelId,
            'target_thread_id' => $rule->targetThreadId,
            'trigger_type' => $rule->trigger->type,
            'cron_expression' => $rule->trigger->cronExpression,
            'event_name' => $rule->trigger->eventName,
            'keywords_json' => (string) json_encode($rule->trigger->keywords, JSON_UNESCAPED_UNICODE),
            'timezone' => $rule->trigger->timezone,
            'source_type' => $rule->source->type,
            'source_config_json' => (string) json_encode($rule->source->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'guardrails_json' => (string) json_encode($rule->guardrails->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'original_prompt' => $rule->originalPrompt,
            'enabled' => $rule->enabled ? 1 : 0,
            'updated_at' => $now,
        ];

        if ($rule->id !== null && $rule->id > 0 && $this->getRuleById($rule->id) !== null) {
            $params['id'] = $rule->id;
            $sql = 'UPDATE ' . $this->table('rules') . ' SET
                name = :name, owner_user_id = :owner_user_id, target_channel_id = :target_channel_id,
                target_thread_id = :target_thread_id, trigger_type = :trigger_type,
                cron_expression = :cron_expression, event_name = :event_name, keywords_json = :keywords_json,
                timezone = :timezone, source_type = :source_type, source_config_json = :source_config_json,
                guardrails_json = :guardrails_json, original_prompt = :original_prompt,
                enabled = :enabled, updated_at = :updated_at WHERE id = :id';
            $this->pdo->prepare($sql)->execute($params);
            return $rule;
        }

        $params['created_by'] = $rule->createdBy > 0 ? $rule->createdBy : $rule->ownerUserId;
        $params['created_at'] = $now;
        $sql = 'INSERT INTO ' . $this->table('rules') . '
            (name, owner_user_id, target_channel_id, target_thread_id, trigger_type, cron_expression,
             event_name, keywords_json, timezone, source_type, source_config_json, guardrails_json,
             original_prompt, enabled, created_by, created_at, updated_at)
            VALUES
            (:name, :owner_user_id, :target_channel_id, :target_thread_id, :trigger_type, :cron_expression,
             :event_name, :keywords_json, :timezone, :source_type, :source_config_json, :guardrails_json,
             :original_prompt, :enabled, :created_by, :created_at, :updated_at)';
        $this->pdo->prepare($sql)->execute($params);
        $newId = (int) $this->pdo->lastInsertId();

        return $rule->withId($newId);
    }

    public function hasProcessed(int $ruleId, string $dedupKey): bool
    {
        if ($ruleId <= 0 || $dedupKey === '') {
            return false;
        }
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM ' . $this->table('processed') . ' WHERE rule_id = :rule_id AND dedup_key = :dedup_key LIMIT 1'
        );
        $stmt->execute(['rule_id' => $ruleId, 'dedup_key' => $dedupKey]);
        return $stmt->fetchColumn() !== false;
    }

    public function markProcessed(int $ruleId, string $dedupKey, ?DateTimeImmutable $processedAt = null): void
    {
        if ($ruleId <= 0 || $dedupKey === '' || $this->hasProcessed($ruleId, $dedupKey)) {
            return;
        }
        $at = $processedAt ?? new DateTimeImmutable();
        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . $this->table('processed') . ' (rule_id, dedup_key, processed_date, created_at)
             VALUES (:rule_id, :dedup_key, :processed_date, :created_at)'
        );
        $stmt->execute([
            'rule_id' => $ruleId,
            'dedup_key' => $dedupKey,
            'processed_date' => $at->format('Y-m-d'),
            'created_at' => $at->format('Y-m-d H:i:s'),
        ]);
    }

    public function countPublishedToday(int $ruleId, DateTimeImmutable $now): int
    {
        if ($ruleId <= 0) {
            return 0;
        }
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM ' . $this->table('processed') . ' WHERE rule_id = :rule_id AND processed_date = :d'
        );
        $stmt->execute(['rule_id' => $ruleId, 'd' => $now->format('Y-m-d')]);
        return (int) $stmt->fetchColumn();
    }

    public function enqueueItem(QueueItem $item): QueueItem
    {
        $now = new DateTimeImmutable();
        $scheduledAt = ($item->scheduledAt ?? $now)->format('Y-m-d H:i:s');
        $createdAt = ($item->createdAt ?? $now)->format('Y-m-d H:i:s');

        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . $this->table('queue') . '
            (rule_id, title, body, target_channel_id, target_thread_id, dedup_key, queue_status, meta_json, scheduled_at, created_at, updated_at)
            VALUES
            (:rule_id, :title, :body, :target_channel_id, :target_thread_id, :dedup_key, :queue_status, :meta_json, :scheduled_at, :created_at, :updated_at)'
        );
        $stmt->execute([
            'rule_id' => $item->ruleId,
            'title' => $item->title,
            'body' => $item->body,
            'target_channel_id' => $item->targetChannelId,
            'target_thread_id' => $item->targetThreadId,
            'dedup_key' => $item->dedupKey,
            'queue_status' => $item->status,
            'meta_json' => (string) json_encode($item->meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'scheduled_at' => $scheduledAt,
            'created_at' => $createdAt,
            'updated_at' => $now->format('Y-m-d H:i:s'),
        ]);

        return $item->withId((int) $this->pdo->lastInsertId());
    }

    public function getQueueItemById(int $itemId): ?QueueItem
    {
        if ($itemId <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM ' . $this->table('queue') . ' WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $itemId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrateQueueItem($row) : null;
    }

    public function pullDueQueueItems(int $ruleId, DateTimeImmutable $now, int $limit): array
    {
        if ($ruleId <= 0 || $limit <= 0) {
            return [];
        }

        $stmt = $this->pdo->prepare(
            'SELECT * FROM ' . $this->table('queue') . '
             WHERE rule_id = :rule_id AND queue_status = :status
               AND (scheduled_at IS NULL OR scheduled_at <= :now)
             ORDER BY scheduled_at ASC, id ASC'
        );
        $stmt->execute([
            'rule_id' => $ruleId,
            'status' => QueueItem::STATUS_PENDING,
            'now' => $now->format('Y-m-d H:i:s'),
        ]);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $items = [];
        foreach (array_slice($rows, 0, max(1, $limit)) as $row) {
            if (is_array($row)) {
                $items[] = $this->hydrateQueueItem($row);
            }
        }
        return $items;
    }

    public function updateQueueItemStatus(int $itemId, string $status, ?string $error = null): void
    {
        if ($itemId <= 0) {
            return;
        }
        $existing = $this->getQueueItemById($itemId);
        if ($existing === null) {
            return;
        }

        $meta = $existing->meta;
        if ($error !== null) {
            $meta['error'] = $error;
        }

        $stmt = $this->pdo->prepare(
            'UPDATE ' . $this->table('queue') . ' SET queue_status = :status, meta_json = :meta_json, updated_at = :updated_at WHERE id = :id'
        );
        $stmt->execute([
            'id' => $itemId,
            'status' => $status,
            'meta_json' => (string) json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
    }

    public function recordRunLog(
        int $ruleId,
        string $status,
        array $stats,
        ?string $error = null,
        ?DateTimeImmutable $ranAt = null,
    ): void {
        if ($ruleId <= 0) {
            return;
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . $this->table('run_logs') . ' (rule_id, run_status, stats_json, error_message, ran_at)
             VALUES (:rule_id, :run_status, :stats_json, :error_message, :ran_at)'
        );
        $stmt->execute([
            'rule_id' => $ruleId,
            'run_status' => $status,
            'stats_json' => (string) json_encode($stats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'error_message' => $error,
            'ran_at' => ($ranAt ?? new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
    }

    private function table(string $suffix): string
    {
        return $this->tablePrefix . $suffix;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateRule(array $row): BotRule
    {
        $keywords = json_decode((string) ($row['keywords_json'] ?? '[]'), true);
        $sourceData = json_decode((string) ($row['source_config_json'] ?? '{}'), true);
        $guardData = json_decode((string) ($row['guardrails_json'] ?? '{}'), true);

        /** @var array<string, mixed> $sourceArray */
        $sourceArray = is_array($sourceData) ? $sourceData : ['type' => (string) ($row['source_type'] ?? SourceConfig::TYPE_TEMPLATE)];
        /** @var array<string, mixed> $guardArray */
        $guardArray = is_array($guardData) ? $guardData : [];

        return new BotRule(
            id: (int) ($row['id'] ?? 0),
            name: (string) ($row['name'] ?? ''),
            enabled: ((int) ($row['enabled'] ?? 1)) === 1,
            ownerUserId: (int) ($row['owner_user_id'] ?? 1),
            targetChannelId: (int) ($row['target_channel_id'] ?? 0),
            trigger: TriggerConfig::fromArray([
                'type' => (string) ($row['trigger_type'] ?? TriggerConfig::TYPE_CRON),
                'cron_expression' => $row['cron_expression'] ?? null,
                'event_name' => $row['event_name'] ?? null,
                'keywords' => is_array($keywords) ? $keywords : [],
                'timezone' => (string) ($row['timezone'] ?? 'UTC'),
            ]),
            source: SourceConfig::fromArray($sourceArray),
            guardrails: GuardrailConfig::fromArray($guardArray),
            targetThreadId: isset($row['target_thread_id']) ? (int) $row['target_thread_id'] : null,
            originalPrompt: isset($row['original_prompt']) ? (string) $row['original_prompt'] : null,
            createdBy: (int) ($row['created_by'] ?? 0),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateQueueItem(array $row): QueueItem
    {
        $meta = json_decode((string) ($row['meta_json'] ?? '[]'), true);
        $scheduledAt = null;
        if (!empty($row['scheduled_at'])) {
            try {
                $scheduledAt = new DateTimeImmutable((string) $row['scheduled_at']);
            } catch (\Throwable) {
                $scheduledAt = null;
            }
        }
        $createdAt = null;
        if (!empty($row['created_at'])) {
            try {
                $createdAt = new DateTimeImmutable((string) $row['created_at']);
            } catch (\Throwable) {
                $createdAt = null;
            }
        }

        return new QueueItem(
            id: (int) ($row['id'] ?? 0),
            ruleId: (int) ($row['rule_id'] ?? 0),
            title: (string) ($row['title'] ?? ''),
            body: (string) ($row['body'] ?? ''),
            targetChannelId: (int) ($row['target_channel_id'] ?? 0),
            targetThreadId: isset($row['target_thread_id']) ? (int) $row['target_thread_id'] : null,
            dedupKey: (string) ($row['dedup_key'] ?? ''),
            status: (string) ($row['queue_status'] ?? QueueItem::STATUS_PENDING),
            scheduledAt: $scheduledAt,
            createdAt: $createdAt,
            meta: is_array($meta) ? $meta : [],
        );
    }
}
