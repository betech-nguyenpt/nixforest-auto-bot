<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use Nixforest\AutoBot\Adapter\Yii3\AutoBotYii3Config;
use Nixforest\AutoBot\AutoBotFactory;
use Nixforest\AutoBot\Config\BotRule;
use Nixforest\AutoBot\Config\GuardrailConfig;
use Nixforest\AutoBot\Config\SourceConfig;
use Nixforest\AutoBot\Config\TriggerConfig;
use Nixforest\AutoBot\Contracts\PublisherInterface;
use Nixforest\AutoBot\Llm\NullLlmProvider;
use Nixforest\AutoBot\Model\BotEvent;
use Nixforest\AutoBot\Model\PublishResult;
use Nixforest\AutoBot\Model\QueueItem;
use Nixforest\AutoBot\Storage\InMemoryStorage;
use Nixforest\AutoBot\Storage\PdoStorage;
use PDO;
use PHPUnit\Framework\TestCase;

final class PdoStorageAndFactoryTest extends TestCase
{
    private function createSqliteStorage(string $prefix = 'autobot_'): PdoStorage
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $storage = new PdoStorage($pdo, $prefix);
        $storage->ensureSchema();

        return $storage;
    }

    private function createFakePublisher(array &$published): PublisherInterface
    {
        return new class ($published) implements PublisherInterface {
            /** @param list<array<string, mixed>> $published */
            public function __construct(private array &$published) {}

            public function publishThread(
                int $channelId,
                int $authorUserId,
                string $title,
                string $content,
                array $context = [],
            ): PublishResult {
                $id = count($this->published) + 1;
                $this->published[] = [
                    'kind' => 'thread',
                    'id' => $id,
                    'channelId' => $channelId,
                    'authorUserId' => $authorUserId,
                    'title' => $title,
                    'content' => $content,
                ];

                return PublishResult::ok($id, "/threads/{$id}");
            }

            public function publishReply(
                int $channelId,
                int $threadId,
                int $authorUserId,
                string $content,
                array $context = [],
            ): PublishResult {
                $id = count($this->published) + 1;
                $this->published[] = [
                    'kind' => 'reply',
                    'id' => $id,
                    'channelId' => $channelId,
                    'threadId' => $threadId,
                    'authorUserId' => $authorUserId,
                    'content' => $content,
                ];

                return PublishResult::ok($id, "/threads/{$threadId}#reply-{$id}");
            }
        };
    }

    public function testEnsureSchemaIsIdempotentAndRejectsUnsafePrefix(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $storage = new PdoStorage($pdo, 'custom_bot_');
        $storage->ensureSchema();
        $storage->ensureSchema();

        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains('custom_bot_rules', $tables);
        $this->assertContains('custom_bot_queue', $tables);
        $this->assertContains('custom_bot_processed', $tables);
        $this->assertContains('custom_bot_run_logs', $tables);

        $this->expectException(InvalidArgumentException::class);
        new PdoStorage($pdo, 'bad;prefix--');
    }

    public function testSaveUpdateAndFetchRules(): void
    {
        $storage = $this->createSqliteStorage();

        $rule = new BotRule(
            id: null,
            name: 'Daily Standup Reminder',
            enabled: true,
            ownerUserId: 10,
            targetChannelId: 3,
            trigger: new TriggerConfig(type: TriggerConfig::TYPE_CRON, cronExpression: '0 9 * * *', timezone: 'UTC'),
            source: new SourceConfig(type: SourceConfig::TYPE_TEMPLATE, titleTemplate: 'Standup', bodyTemplate: 'Post updates'),
            guardrails: new GuardrailConfig(maxPostsPerDay: 2, maxItemsPerRun: 1),
            originalPrompt: 'Every day at 9am post standup reminder',
            createdBy: 10,
        );

        $saved = $storage->saveRule($rule);
        $this->assertNotNull($saved->id);

        $loaded = $storage->getRuleById($saved->id);
        $this->assertNotNull($loaded);
        $this->assertSame('Daily Standup Reminder', $loaded->name);
        $this->assertTrue($loaded->enabled);
        $this->assertSame('0 9 * * *', $loaded->trigger->cronExpression);

        $disabled = new BotRule(
            id: $saved->id,
            name: 'Daily Standup Reminder v2',
            enabled: false,
            ownerUserId: 10,
            targetChannelId: 3,
            trigger: $saved->trigger,
            source: $saved->source,
            guardrails: $saved->guardrails,
        );
        $storage->saveRule($disabled);

        $this->assertSame([], $storage->getEnabledRules());
        $this->assertSame('Daily Standup Reminder v2', $storage->getRuleById($saved->id)?->name);
        $this->assertNull($storage->getRuleById(9999));
    }

    public function testDeduplicationQueueLifecycleAndRunLogs(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $storage = new PdoStorage($pdo, 'ab_');
        $storage->ensureSchema();

        $rule = $storage->saveRule(new BotRule(
            id: null,
            name: 'Queue Rule',
            enabled: true,
            ownerUserId: 1,
            targetChannelId: 2,
            trigger: new TriggerConfig(type: TriggerConfig::TYPE_QUEUE, cronExpression: '* * * * *'),
            source: new SourceConfig(type: SourceConfig::TYPE_QUEUE),
            guardrails: new GuardrailConfig(maxPostsPerDay: 5, maxItemsPerRun: 2),
        ));
        $ruleId = (int) $rule->id;

        $this->assertFalse($storage->hasProcessed($ruleId, 'item-1'));
        $now = new DateTimeImmutable('2026-12-14 10:00:00');
        $storage->markProcessed($ruleId, 'item-1', $now);
        $storage->markProcessed($ruleId, 'item-1', $now); // idempotent
        $this->assertTrue($storage->hasProcessed($ruleId, 'item-1'));

        $dueItem = $storage->enqueueItem(new QueueItem(
            id: null,
            ruleId: $ruleId,
            title: 'Due Post',
            body: 'Ready now',
            targetChannelId: 2,
            dedupKey: 'q-1',
            status: QueueItem::STATUS_PENDING,
            scheduledAt: new DateTimeImmutable('2026-12-14 09:30:00'),
        ));
        $futureItem = $storage->enqueueItem(new QueueItem(
            id: null,
            ruleId: $ruleId,
            title: 'Future Post',
            body: 'Not yet',
            targetChannelId: 2,
            dedupKey: 'q-2',
            status: QueueItem::STATUS_PENDING,
            scheduledAt: new DateTimeImmutable('2026-12-14 12:00:00'),
        ));

        $due = $storage->pullDueQueueItems($ruleId, $now, 10);
        $this->assertCount(1, $due);
        $this->assertSame($dueItem->id, $due[0]->id);

        $storage->updateQueueItemStatus((int) $dueItem->id, QueueItem::STATUS_PUBLISHED);
        $storage->updateQueueItemStatus((int) $futureItem->id, QueueItem::STATUS_FAILED, 'timeout');

        $this->assertSame(1, $storage->countPublishedToday($ruleId, $now));
        $this->assertSame(QueueItem::STATUS_PUBLISHED, $storage->getQueueItemById((int) $dueItem->id)?->status);
        $this->assertSame(QueueItem::STATUS_FAILED, $storage->getQueueItemById((int) $futureItem->id)?->status);

        $storage->recordRunLog($ruleId, 'success', ['published' => 1], null, $now);
        $logCount = (int) $pdo->query('SELECT COUNT(*) FROM ab_run_logs')->fetchColumn();
        $this->assertSame(1, $logCount);
    }

    public function testAutoBotFactoryAndYii3ConfigWorkEndToEndWithSqlitePdo(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $storage = AutoBotYii3Config::createPdoStorage($pdo, ['table_prefix' => 'testbot_'], ensureSchema: true);
        $compiler = AutoBotYii3Config::createPromptCompiler(['llm' => ['driver' => 'none']]);

        $this->assertInstanceOf(NullLlmProvider::class, AutoBotFactory::createLlm([]));
        $this->assertInstanceOf(InMemoryStorage::class, AutoBotFactory::createStorage(null));

        $compiled = $compiler->compile(
            prompt: 'Chào mừng thành viên mới gia nhập vào kênh #5',
            ownerUserId: 2,
            targetChannelId: 5,
            targetThreadId: 99,
        );
        $storage->saveRule($compiled->rule);

        $published = [];
        $engine = AutoBotYii3Config::createEngine(
            publisher: $this->createFakePublisher($published),
            storage: $storage,
            params: ['llm' => ['driver' => 'none']],
        );

        $summary = $engine->handleEvent(new BotEvent('member.joined', [
            'user_id' => 77,
            'username' => 'alice',
            'channel_id' => 5,
        ]));

        $this->assertSame(1, $summary->rulesEvaluated);
        $this->assertSame(1, $summary->publishedCount);
        $this->assertCount(1, $published);
        $this->assertStringContainsString('alice', (string) $published[0]['content']);

        $this->expectException(InvalidArgumentException::class);
        AutoBotFactory::createEngine(
            publisher: $this->createFakePublisher($published),
            storage: $storage,
            config: ['crawlers' => ['not-a-crawler']],
        );
    }
}
