<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Tests;

use DateTimeImmutable;
use Nixforest\AutoBot\BotEngine;
use Nixforest\AutoBot\Config\BotRule;
use Nixforest\AutoBot\Config\GuardrailConfig;
use Nixforest\AutoBot\Config\SourceConfig;
use Nixforest\AutoBot\Config\TriggerConfig;
use Nixforest\AutoBot\Contracts\ContentFilterInterface;
use Nixforest\AutoBot\Contracts\CrawlerInterface;
use Nixforest\AutoBot\Contracts\LlmProviderInterface;
use Nixforest\AutoBot\Contracts\MemberProviderInterface;
use Nixforest\AutoBot\Contracts\PublisherInterface;
use Nixforest\AutoBot\Model\BotEvent;
use Nixforest\AutoBot\Model\CrawledItem;
use Nixforest\AutoBot\Model\LlmResponse;
use Nixforest\AutoBot\Model\MemberInfo;
use Nixforest\AutoBot\Model\PublishResult;
use Nixforest\AutoBot\Model\QueueItem;
use Nixforest\AutoBot\Storage\InMemoryStorage;
use PHPUnit\Framework\TestCase;

use function str_replace;

final class BotEngineTest extends TestCase
{
    public function testWelcomeEventPublishesReplyWithTagAndDeduplicates(): void
    {
        $storage = new InMemoryStorage();
        $publisher = $this->createFakePublisher();

        $rule = $storage->saveRule(new BotRule(
            id: null,
            name: 'Welcome New Member',
            enabled: true,
            ownerUserId: 1,
            targetChannelId: 10,
            trigger: new TriggerConfig(type: TriggerConfig::TYPE_EVENT, eventName: 'member.joined'),
            source: new SourceConfig(
                type: SourceConfig::TYPE_WELCOME,
                bodyTemplate: 'Chào mừng {{mention}} ({{fullname}}) gia nhập Nixforest!',
                replyMode: SourceConfig::REPLY_MODE_COMMENT,
            ),
            guardrails: new GuardrailConfig(maxPostsPerDay: 10, draftMode: false),
            targetThreadId: 55,
        ));

        $engine = new BotEngine($storage, $publisher);
        $event = new BotEvent('member.joined', [
            'user_id' => 101,
            'username' => 'minh_le',
            'fullname' => 'Minh Lê',
        ]);

        $summary1 = $engine->handleEvent($event);
        self::assertSame(1, $summary1->publishedCount);
        self::assertCount(1, $publisher->replies);
        self::assertSame(10, $publisher->replies[0]['channel_id']);
        self::assertSame(55, $publisher->replies[0]['thread_id']);
        self::assertSame('Chào mừng @minh_le (Minh Lê) gia nhập Nixforest!', $publisher->replies[0]['content']);

        // Re-dispatching for the same user must skip as duplicate
        $summary2 = $engine->handleEvent($event);
        self::assertSame(0, $summary2->publishedCount);
        self::assertSame(1, $summary2->skippedDuplicates);
        self::assertCount(1, $publisher->replies);
        self::assertNotNull($rule->id);
    }

    public function testAutoReplySkipsSelfAuthorAndMatchesKeywords(): void
    {
        $storage = new InMemoryStorage();
        $publisher = $this->createFakePublisher();

        $storage->saveRule(new BotRule(
            id: null,
            name: 'FAQ Support Bot',
            enabled: true,
            ownerUserId: 88,
            targetChannelId: 3,
            trigger: new TriggerConfig(
                type: TriggerConfig::TYPE_EVENT,
                eventName: 'keyword.matched',
                keywords: ['quy định', 'nội quy'],
            ),
            source: new SourceConfig(
                type: SourceConfig::TYPE_TEMPLATE,
                bodyTemplate: 'Chào {{mention}}, bạn xem tại /community-guidelines nhé.',
                replyMode: SourceConfig::REPLY_MODE_COMMENT,
            ),
            guardrails: new GuardrailConfig(maxPostsPerDay: 5),
        ));

        $engine = new BotEngine($storage, $publisher);

        // Non-matching text
        $engine->handleEvent(new BotEvent('keyword.matched', [
            'channel_id' => 3,
            'thread_id' => 12,
            'comment_id' => 1001,
            'author_user_id' => 5,
            'username' => 'guest1',
            'text' => 'Xin chào mọi người',
        ]));
        self::assertCount(0, $publisher->replies);

        // Bot's own message -> must be ignored to avoid infinite reply loops
        $engine->handleEvent(new BotEvent('keyword.matched', [
            'channel_id' => 3,
            'thread_id' => 12,
            'comment_id' => 1002,
            'author_user_id' => 88,
            'username' => 'support_bot',
            'text' => 'Xem nội quy tại đây',
        ]));
        self::assertCount(0, $publisher->replies);

        // Wrong channel -> ignored
        $engine->handleEvent(new BotEvent('keyword.matched', [
            'channel_id' => 9,
            'thread_id' => 12,
            'comment_id' => 1003,
            'author_user_id' => 5,
            'username' => 'guest1',
            'text' => 'Cho hỏi nội quy là gì?',
        ]));
        self::assertCount(0, $publisher->replies);

        // Valid matching message
        $summary = $engine->handleEvent(new BotEvent('keyword.matched', [
            'channel_id' => 3,
            'thread_id' => 12,
            'comment_id' => 1004,
            'author_user_id' => 5,
            'username' => 'guest1',
            'text' => 'Cho hỏi nội quy nhóm ở đâu?',
        ]));
        self::assertSame(1, $summary->publishedCount);
        self::assertCount(1, $publisher->replies);
        self::assertSame('Chào @guest1, bạn xem tại /community-guidelines nhé.', $publisher->replies[0]['content']);
    }

    public function testScheduledBirthdaysAndContentQueue(): void
    {
        $storage = new InMemoryStorage();
        $publisher = $this->createFakePublisher();
        $now = new DateTimeImmutable('2026-12-14 08:00:00 UTC');

        // 1. Birthday rule
        $storage->saveRule(new BotRule(
            id: null,
            name: 'Daily Birthday',
            enabled: true,
            ownerUserId: 1,
            targetChannelId: 2,
            trigger: new TriggerConfig(type: TriggerConfig::TYPE_CRON, cronExpression: '0 8 * * *'),
            source: new SourceConfig(
                type: SourceConfig::TYPE_BIRTHDAY,
                titleTemplate: 'Chúc mừng sinh nhật {{fullname}}!',
                bodyTemplate: 'Happy birthday {{mention}}! Chúc bạn tuổi mới nhiều sức khỏe.',
            ),
            guardrails: new GuardrailConfig(maxPostsPerDay: 5, maxItemsPerRun: 5),
        ));

        // 2. Content queue rule
        $queueRule = $storage->saveRule(new BotRule(
            id: null,
            name: 'Scheduled Tip Queue',
            enabled: true,
            ownerUserId: 1,
            targetChannelId: 4,
            trigger: new TriggerConfig(type: TriggerConfig::TYPE_QUEUE, cronExpression: '0 8 * * *'),
            source: new SourceConfig(type: SourceConfig::TYPE_QUEUE),
            guardrails: new GuardrailConfig(maxPostsPerDay: 5, maxItemsPerRun: 2),
        ));

        $storage->enqueueItem(new QueueItem(
            id: null,
            ruleId: (int) $queueRule->id,
            title: 'Tip #1: Dùng Ctrl+E để tìm kiếm',
            body: 'Nội dung bài viết soạn sẵn #1',
            targetChannelId: 4,
            status: QueueItem::STATUS_PENDING,
            scheduledAt: new DateTimeImmutable('2026-12-14 07:00:00 UTC'),
        ));
        $storage->enqueueItem(new QueueItem(
            id: null,
            ruleId: (int) $queueRule->id,
            title: 'Tip #2: Chưa tới giờ đăng',
            body: 'Nội dung tương lai',
            targetChannelId: 4,
            status: QueueItem::STATUS_PENDING,
            scheduledAt: new DateTimeImmutable('2026-12-15 08:00:00 UTC'),
        ));

        $members = new class () implements MemberProviderInterface {
            public function getBirthdayMembers(DateTimeImmutable $date): array
            {
                return [
                    new MemberInfo(7, 'linh_tran', 'Trần Thảo Linh', birthday: new DateTimeImmutable('1995-12-14')),
                ];
            }

            public function getMemberById(int $userId): ?MemberInfo
            {
                return null;
            }
        };

        $engine = new BotEngine($storage, $publisher, $members);
        $summary = $engine->runScheduled($now);

        self::assertSame(2, $summary->rulesEvaluated);
        self::assertSame(2, $summary->publishedCount);
        self::assertCount(2, $publisher->threads);
        self::assertSame('Chúc mừng sinh nhật Trần Thảo Linh!', $publisher->threads[0]['title']);
        self::assertSame('Tip #1: Dùng Ctrl+E để tìm kiếm', $publisher->threads[1]['title']);

        // Running again at the same minute must not duplicate birthday or already-published queue item
        $summary2 = $engine->runScheduled($now);
        self::assertSame(0, $summary2->publishedCount);
        self::assertSame(1, $summary2->skippedDuplicates);
    }

    public function testCrawlerWithLlmDraftModeDryRunAndContentFilter(): void
    {
        $storage = new InMemoryStorage();
        $publisher = $this->createFakePublisher();
        $now = new DateTimeImmutable('2026-12-14 09:00:00 UTC');

        $rule = $storage->saveRule(new BotRule(
            id: null,
            name: 'Tech Blog Crawler',
            enabled: true,
            ownerUserId: 1,
            targetChannelId: 6,
            trigger: new TriggerConfig(type: TriggerConfig::TYPE_CRON, cronExpression: '0 9 * * *'),
            source: new SourceConfig(
                type: SourceConfig::TYPE_RSS,
                url: 'https://blog.example.com/rss',
                prompt: 'Tóm tắt bài viết "{{title}}" bằng tiếng Việt.',
                titleTemplate: '[Blog] {{title}}',
                bodyTemplate: "{{content}}\n\nNguồn: {{url}}",
            ),
            guardrails: new GuardrailConfig(
                maxPostsPerDay: 2,
                maxItemsPerRun: 2,
                draftMode: true,
                requireModerationCheck: true,
            ),
        ));

        $crawler = new class () implements CrawlerInterface {
            public function supports(string $sourceType): bool
            {
                return $sourceType === SourceConfig::TYPE_RSS;
            }

            public function fetch(SourceConfig $source, GuardrailConfig $guardrails): array
            {
                return [
                    new CrawledItem('post-1', 'PHP 8.4 Released', 'https://blog.example.com/php84', 'Raw body 1'),
                    new CrawledItem('post-2', 'Yii3 Security Guide', 'https://blog.example.com/yii3-sec', 'Raw body 2'),
                    new CrawledItem('post-3', 'Over Limit Item', 'https://blog.example.com/over', 'Raw body 3'),
                ];
            }
        };

        $llm = new class () implements LlmProviderInterface {
            public function isAvailable(): bool
            {
                return true;
            }

            public function complete(string $systemPrompt, string $userPrompt): LlmResponse
            {
                return new LlmResponse(content: 'Tóm tắt AI: Bài viết hay với badword cần lọc.', model: 'mock-llm');
            }
        };

        $filter = new class () implements ContentFilterInterface {
            public function filter(string $text): string
            {
                return str_replace('badword', '***', $text);
            }
        };

        $engine = new BotEngine($storage, $publisher, null, $llm, [$crawler], $filter);

        // 1. Dry run previews without saving drafts or publishing
        $dry = $engine->runScheduled($now, dryRun: true);
        self::assertSame(2, $dry->draftedCount);
        self::assertSame(1, $dry->skippedRateLimit);
        self::assertCount(2, $dry->previewActions);
        self::assertCount(0, $storage->getAllQueueItems());
        self::assertSame('Tóm tắt AI: Bài viết hay với *** cần lọc.', $dry->previewActions[0]['body']);

        // 2. Real run saves 2 drafts into the queue (3rd skipped by maxItemsPerRun=2)
        $run = $engine->runScheduled($now);
        self::assertSame(2, $run->draftedCount);
        self::assertCount(0, $publisher->threads);
        $queued = $storage->getAllQueueItems();
        self::assertCount(2, $queued);
        self::assertSame(QueueItem::STATUS_DRAFT, $queued[0]->status);
        self::assertSame('[Blog] PHP 8.4 Released', $queued[0]->title);

        // 3. Approving draft #1 publishes it via PublisherInterface
        $res = $engine->publishDraft((int) $queued[0]->id);
        self::assertTrue($res->success);
        self::assertCount(1, $publisher->threads);
        self::assertSame(QueueItem::STATUS_PUBLISHED, $storage->getQueueItemById((int) $queued[0]->id)?->status);
        self::assertNotNull($rule->id);
    }

    private function createFakePublisher(): object
    {
        return new class () implements PublisherInterface {
            /** @var list<array<string, mixed>> */
            public array $threads = [];
            /** @var list<array<string, mixed>> */
            public array $replies = [];
            private int $seq = 1;

            public function publishThread(
                int $channelId,
                int $authorUserId,
                string $title,
                string $content,
                array $context = [],
            ): PublishResult {
                $id = $this->seq++;
                $this->threads[] = [
                    'id' => $id,
                    'channel_id' => $channelId,
                    'author_user_id' => $authorUserId,
                    'title' => $title,
                    'content' => $content,
                    'context' => $context,
                ];
                return PublishResult::ok($id, '/team/thread/view/' . $id);
            }

            public function publishReply(
                int $channelId,
                int $threadId,
                int $authorUserId,
                string $content,
                array $context = [],
            ): PublishResult {
                $id = $this->seq++;
                $this->replies[] = [
                    'id' => $id,
                    'channel_id' => $channelId,
                    'thread_id' => $threadId,
                    'author_user_id' => $authorUserId,
                    'content' => $content,
                    'context' => $context,
                ];
                return PublishResult::ok($id, '/team/thread/view/' . $threadId . '#comment-' . $id);
            }
        };
    }
}
