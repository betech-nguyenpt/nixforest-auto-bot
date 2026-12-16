<?php

declare(strict_types=1);

namespace Nixforest\AutoBot;

use DateTimeImmutable;
use Nixforest\AutoBot\Config\BotRule;
use Nixforest\AutoBot\Config\SourceConfig;
use Nixforest\AutoBot\Config\TriggerConfig;
use Nixforest\AutoBot\Contracts\ContentFilterInterface;
use Nixforest\AutoBot\Contracts\CrawlerInterface;
use Nixforest\AutoBot\Contracts\LlmProviderInterface;
use Nixforest\AutoBot\Contracts\MemberProviderInterface;
use Nixforest\AutoBot\Contracts\PublisherInterface;
use Nixforest\AutoBot\Contracts\StorageInterface;
use Nixforest\AutoBot\Llm\NullLlmProvider;
use Nixforest\AutoBot\Model\BotEvent;
use Nixforest\AutoBot\Model\BotRunSummary;
use Nixforest\AutoBot\Model\CrawledItem;
use Nixforest\AutoBot\Model\PublishResult;
use Nixforest\AutoBot\Model\QueueItem;
use Nixforest\AutoBot\Prompt\TemplateRenderer;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function json_encode;
use function max;
use function mb_stripos;
use function min;
use function sha1;
use function trim;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Core framework-agnostic orchestration engine for Nixforest AutoBot.
 * Handles scheduled runs (cron/queue/birthdays/crawlers), real-time domain events
 * (welcome/auto-reply), deduplication, daily rate guardrails, and draft approvals.
 */
final class BotEngine
{
    /** @var list<CrawlerInterface> */
    private array $crawlers;

    private readonly LlmProviderInterface $llm;
    private readonly LoggerInterface $logger;

    /**
     * @param list<CrawlerInterface> $crawlers
     */
    public function __construct(
        private readonly StorageInterface $storage,
        private readonly PublisherInterface $publisher,
        private readonly ?MemberProviderInterface $members = null,
        ?LlmProviderInterface $llm = null,
        array $crawlers = [],
        private readonly ?ContentFilterInterface $contentFilter = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->llm = $llm ?? new NullLlmProvider();
        $this->crawlers = $crawlers;
        $this->logger = $logger ?? new NullLogger();
    }

    public function addCrawler(CrawlerInterface $crawler): void
    {
        $this->crawlers[] = $crawler;
    }

    /**
     * Evaluates all enabled scheduled (cron / queue) bot rules due at $now.
     *
     * @param bool $force When true, bypasses the cron expression due check (useful for manual "Run Now").
     */
    public function runScheduled(?DateTimeImmutable $now = null, bool $dryRun = false, ?int $onlyRuleId = null, bool $force = false): BotRunSummary
    {
        $now ??= new DateTimeImmutable();
        $summary = new BotRunSummary();

        foreach ($this->storage->getEnabledRules() as $rule) {
            if ($onlyRuleId !== null && $rule->id !== $onlyRuleId) {
                continue;
            }
            if ($rule->trigger->type !== TriggerConfig::TYPE_CRON && $rule->trigger->type !== TriggerConfig::TYPE_QUEUE) {
                continue;
            }
            if (!$force && !$rule->trigger->isDue($now)) {
                continue;
            }

            $summary->rulesEvaluated++;
            $ruleId = (int) ($rule->id ?? 0);

            try {
                $this->executeScheduledRule($rule, $now, $dryRun, $summary);
                if (!$dryRun && $ruleId > 0) {
                    $this->storage->recordRunLog($ruleId, 'ok', [
                        'published' => $summary->publishedCount,
                        'drafted' => $summary->draftedCount,
                    ], null, $now);
                }
            } catch (Throwable $e) {
                $msg = 'Rule #' . $ruleId . ' (' . $rule->name . ') failed: ' . $e->getMessage();
                $summary->errors[] = $msg;
                $this->logger->error($msg);
                if (!$dryRun && $ruleId > 0) {
                    $this->storage->recordRunLog($ruleId, 'error', [], $e->getMessage(), $now);
                }
            }
        }

        return $summary;
    }

    /**
     * Dispatches a host domain event (e.g. member.joined, mention.received, keyword.matched).
     */
    public function handleEvent(BotEvent $event, bool $dryRun = false): BotRunSummary
    {
        $summary = new BotRunSummary();
        $now = $event->occurredAt;

        foreach ($this->storage->getEnabledRules() as $rule) {
            if (!$rule->trigger->matchesEvent($event->name)) {
                continue;
            }

            // Prevent infinite reply loops when bots post or mention themselves
            $eventAuthorId = (int) ($event->payload['author_user_id'] ?? 0);
            if (!empty($event->payload['is_bot']) || ($eventAuthorId > 0 && $eventAuthorId === $rule->ownerUserId)) {
                continue;
            }

            if (!$this->matchesEventScopeAndKeywords($rule, $event)) {
                continue;
            }

            $summary->rulesEvaluated++;
            $ruleId = (int) ($rule->id ?? 0);

            $remaining = $this->remainingDailyBudget($rule, $now);
            if ($remaining <= 0) {
                $summary->skippedRateLimit++;
                continue;
            }

            $dedupKey = $this->buildEventDedupKey($event);
            if ($ruleId > 0 && $this->storage->hasProcessed($ruleId, $dedupKey)) {
                $summary->skippedDuplicates++;
                continue;
            }

            $vars = $this->buildEventVariables($event, $now);
            [$title, $body] = $this->renderContent($rule, $vars);
            if (trim($body) === '') {
                continue;
            }

            $targetChannelId = $event->name === 'member.joined'
                ? $rule->targetChannelId
                : (int) ($event->payload['channel_id'] ?? $rule->targetChannelId);
            $targetThreadId = $rule->source->replyMode === SourceConfig::REPLY_MODE_COMMENT
                ? (int) ($rule->targetThreadId ?? $event->payload['thread_id'] ?? 0)
                : 0;

            try {
                $this->deliverOutput(
                    rule: $rule,
                    title: $title,
                    body: $body,
                    targetChannelId: $targetChannelId,
                    targetThreadId: $targetThreadId > 0 ? $targetThreadId : null,
                    dedupKey: $dedupKey,
                    now: $now,
                    dryRun: $dryRun,
                    summary: $summary,
                    context: ['event' => $event->name, 'payload' => $event->payload],
                );
                if (!$dryRun && $ruleId > 0) {
                    $this->storage->recordRunLog($ruleId, 'ok', ['event' => $event->name], null, $now);
                }
            } catch (Throwable $e) {
                $msg = 'Event rule #' . $ruleId . ' failed: ' . $e->getMessage();
                $summary->errors[] = $msg;
                $this->logger->error($msg);
                if (!$dryRun && $ruleId > 0) {
                    $this->storage->recordRunLog($ruleId, 'error', ['event' => $event->name], $e->getMessage(), $now);
                }
            }
        }

        return $summary;
    }

    /**
     * Approves and publishes a queued draft item by ID.
     */
    public function publishDraft(int $queueItemId, ?int $overrideAuthorUserId = null): PublishResult
    {
        $item = $this->storage->getQueueItemById($queueItemId);
        if ($item === null) {
            return PublishResult::fail('Queue item not found.');
        }
        if ($item->status !== QueueItem::STATUS_DRAFT && $item->status !== QueueItem::STATUS_PENDING) {
            return PublishResult::fail('Queue item is not pending or draft (status: ' . $item->status . ').');
        }

        $rule = $this->storage->getRuleById($item->ruleId);
        $authorId = $overrideAuthorUserId ?? ($rule?->ownerUserId ?? 0);
        $channelId = $item->targetChannelId > 0 ? $item->targetChannelId : ($rule?->targetChannelId ?? 0);

        $title = $this->applyFilter($item->title, $rule?->guardrails->requireModerationCheck ?? true);
        $body = $this->applyFilter($item->body, $rule?->guardrails->requireModerationCheck ?? true);

        if ($item->targetThreadId !== null && $item->targetThreadId > 0) {
            $result = $this->publisher->publishReply($channelId, $item->targetThreadId, $authorId, $body, ['queue_item_id' => $item->id]);
        } else {
            $result = $this->publisher->publishThread($channelId, $authorId, $title, $body, ['queue_item_id' => $item->id]);
        }

        if ($result->success) {
            $this->storage->updateQueueItemStatus($queueItemId, QueueItem::STATUS_PUBLISHED);
            if ($item->dedupKey !== '' && $item->ruleId > 0) {
                $this->storage->markProcessed($item->ruleId, $item->dedupKey);
            }
        } else {
            $this->storage->updateQueueItemStatus($queueItemId, QueueItem::STATUS_FAILED, $result->error);
        }

        return $result;
    }

    private function executeScheduledRule(BotRule $rule, DateTimeImmutable $now, bool $dryRun, BotRunSummary $summary): void
    {
        $ruleId = (int) ($rule->id ?? 0);
        $remaining = $this->remainingDailyBudget($rule, $now);
        if ($remaining <= 0) {
            $summary->skippedRateLimit++;
            return;
        }

        $budget = min($rule->guardrails->maxItemsPerRun, $remaining);
        $sourceType = $rule->source->type;

        if ($sourceType === SourceConfig::TYPE_QUEUE) {
            $items = $this->storage->pullDueQueueItems($ruleId, $now, $budget);
            foreach ($items as $item) {
                if ($dryRun) {
                    $summary->publishedCount++;
                    $summary->previewActions[] = [
                        'rule_id' => $ruleId,
                        'mode' => 'queue',
                        'title' => $item->title,
                        'body' => $item->body,
                    ];
                    continue;
                }
                $res = $this->publishDraft((int) $item->id, $rule->ownerUserId);
                if ($res->success) {
                    $summary->publishedCount++;
                } else {
                    $summary->errors[] = (string) ($res->error ?? 'Failed to publish queue item #' . $item->id);
                }
            }
            return;
        }

        if ($sourceType === SourceConfig::TYPE_BIRTHDAY) {
            if ($this->members === null) {
                return;
            }
            $birthdayMembers = $this->members->getBirthdayMembers($now);
            $count = 0;
            foreach ($birthdayMembers as $member) {
                if ($count >= $budget) {
                    $summary->skippedRateLimit++;
                    break;
                }
                $dedupKey = 'birthday:' . $now->format('Y-m-d') . ':user:' . $member->id;
                if ($ruleId > 0 && $this->storage->hasProcessed($ruleId, $dedupKey)) {
                    $summary->skippedDuplicates++;
                    continue;
                }

                $vars = [
                    'user_id' => $member->id,
                    'username' => $member->username,
                    'fullname' => $member->fullname !== '' ? $member->fullname : $member->username,
                    'mention' => '@' . $member->username,
                    'date' => $now->format('Y-m-d'),
                ];
                [$title, $body] = $this->renderContent($rule, $vars);
                if (trim($body) === '') {
                    continue;
                }

                $this->deliverOutput(
                    rule: $rule,
                    title: $title,
                    body: $body,
                    targetChannelId: $rule->targetChannelId,
                    targetThreadId: $rule->source->replyMode === SourceConfig::REPLY_MODE_COMMENT ? $rule->targetThreadId : null,
                    dedupKey: $dedupKey,
                    now: $now,
                    dryRun: $dryRun,
                    summary: $summary,
                    context: ['source' => 'birthday', 'user_id' => $member->id],
                );
                $count++;
            }
            return;
        }

        $crawler = $this->findCrawler($sourceType);
        if ($crawler !== null) {
            $items = $crawler->fetch($rule->source, $rule->guardrails);
            $count = 0;
            foreach ($items as $crawled) {
                if ($count >= $budget) {
                    $summary->skippedRateLimit++;
                    break;
                }
                $dedupKey = $this->buildCrawlDedupKey($crawled);
                if ($ruleId > 0 && $this->storage->hasProcessed($ruleId, $dedupKey)) {
                    $summary->skippedDuplicates++;
                    continue;
                }

                $vars = [
                    'title' => $crawled->title,
                    'url' => $crawled->url,
                    'content' => $crawled->contentMarkdown,
                    'author' => $crawled->author ?? '',
                    'published_at' => $crawled->publishedAt?->format('Y-m-d H:i') ?? '',
                    'date' => $now->format('Y-m-d'),
                ];
                [$title, $body] = $this->renderContent($rule, $vars);
                if (trim($body) === '') {
                    continue;
                }

                $this->deliverOutput(
                    rule: $rule,
                    title: $title,
                    body: $body,
                    targetChannelId: $rule->targetChannelId,
                    targetThreadId: $rule->source->replyMode === SourceConfig::REPLY_MODE_COMMENT ? $rule->targetThreadId : null,
                    dedupKey: $dedupKey,
                    now: $now,
                    dryRun: $dryRun,
                    summary: $summary,
                    context: ['source' => $sourceType, 'url' => $crawled->url],
                );
                $count++;
            }
            return;
        }

        // Standard scheduled template post (e.g. daily announcement, monthly check-in)
        if ($sourceType === SourceConfig::TYPE_TEMPLATE) {
            $dedupKey = 'cron:' . $now->format('Y-m-d-H-i');
            if ($ruleId > 0 && $this->storage->hasProcessed($ruleId, $dedupKey)) {
                $summary->skippedDuplicates++;
                return;
            }

            $vars = [
                'date' => $now->format('Y-m-d'),
                'month' => $now->format('Y-m'),
                'year' => $now->format('Y'),
                'rule_name' => $rule->name,
            ];
            [$title, $body] = $this->renderContent($rule, $vars);
            if (trim($body) === '') {
                return;
            }

            $this->deliverOutput(
                rule: $rule,
                title: $title,
                body: $body,
                targetChannelId: $rule->targetChannelId,
                targetThreadId: $rule->source->replyMode === SourceConfig::REPLY_MODE_COMMENT ? $rule->targetThreadId : null,
                dedupKey: $dedupKey,
                now: $now,
                dryRun: $dryRun,
                summary: $summary,
                context: ['source' => 'template'],
            );
        }
    }

    /**
     * @param array<string, mixed> $variables
     * @return array{0: string, 1: string}
     */
    private function renderContent(BotRule $rule, array $variables): array
    {
        $title = TemplateRenderer::render($rule->source->titleTemplate, $variables);
        $fallbackBody = TemplateRenderer::render($rule->source->bodyTemplate, $variables);

        $prompt = trim((string) $rule->source->prompt);
        if ($prompt !== '' && $this->llm->isAvailable()) {
            $systemPrompt = 'You are a helpful community assistant bot. Follow the instruction strictly and return concise, clean Markdown.';
            $userInput = TemplateRenderer::render($prompt, $variables)
                . "\n\nContext JSON:\n"
                . (string) json_encode($variables, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $llmResult = $this->llm->complete($systemPrompt, $userInput);
            if (trim($llmResult->content) !== '') {
                return [$title, trim($llmResult->content)];
            }
        }

        return [$title, $fallbackBody];
    }

    /**
     * @param array<string, mixed> $context
     */
    private function deliverOutput(
        BotRule $rule,
        string $title,
        string $body,
        int $targetChannelId,
        ?int $targetThreadId,
        string $dedupKey,
        DateTimeImmutable $now,
        bool $dryRun,
        BotRunSummary $summary,
        array $context = [],
    ): void {
        $ruleId = (int) ($rule->id ?? 0);
        $title = $this->applyFilter($title, $rule->guardrails->requireModerationCheck);
        $body = $this->applyFilter($body, $rule->guardrails->requireModerationCheck);

        if ($dryRun) {
            if ($rule->guardrails->draftMode) {
                $summary->draftedCount++;
            } else {
                $summary->publishedCount++;
            }
            $summary->previewActions[] = [
                'rule_id' => $ruleId,
                'channel_id' => $targetChannelId,
                'thread_id' => $targetThreadId,
                'draft_mode' => $rule->guardrails->draftMode,
                'title' => $title,
                'body' => $body,
                'dedup_key' => $dedupKey,
            ];
            return;
        }

        if ($rule->guardrails->draftMode) {
            $this->storage->enqueueItem(new QueueItem(
                id: null,
                ruleId: $ruleId,
                title: $title,
                body: $body,
                targetChannelId: $targetChannelId,
                targetThreadId: $targetThreadId,
                dedupKey: $dedupKey,
                status: QueueItem::STATUS_DRAFT,
                scheduledAt: $now,
                createdAt: $now,
                meta: $context,
            ));
            if ($ruleId > 0) {
                // Prevent creating duplicate drafts for the same item on subsequent runs
                $this->storage->markProcessed($ruleId, $dedupKey, $now);
            }
            $summary->draftedCount++;
            return;
        }

        if ($targetThreadId !== null && $targetThreadId > 0) {
            $result = $this->publisher->publishReply($targetChannelId, $targetThreadId, $rule->ownerUserId, $body, $context);
        } else {
            $result = $this->publisher->publishThread($targetChannelId, $rule->ownerUserId, $title, $body, $context);
        }

        if ($result->success) {
            if ($ruleId > 0) {
                $this->storage->markProcessed($ruleId, $dedupKey, $now);
            }
            $summary->publishedCount++;
        } else {
            $summary->errors[] = (string) ($result->error ?? 'Publisher returned failure');
        }
    }

    private function applyFilter(string $text, bool $enabled): string
    {
        if (!$enabled || $this->contentFilter === null || $text === '') {
            return $text;
        }
        return $this->contentFilter->filter($text);
    }

    private function remainingDailyBudget(BotRule $rule, DateTimeImmutable $now): int
    {
        $ruleId = (int) ($rule->id ?? 0);
        if ($ruleId <= 0) {
            return $rule->guardrails->maxPostsPerDay;
        }
        $used = $this->storage->countPublishedToday($ruleId, $now);
        return max(0, $rule->guardrails->maxPostsPerDay - $used);
    }

    private function matchesEventScopeAndKeywords(BotRule $rule, BotEvent $event): bool
    {
        if ($event->name !== 'member.joined') {
            $allChannels = !empty($rule->source->extra['all_channels']);
            $eventChannelId = (int) ($event->payload['channel_id'] ?? 0);
            if (!$allChannels && $rule->targetChannelId > 0 && $eventChannelId > 0 && $eventChannelId !== $rule->targetChannelId) {
                return false;
            }
        }

        $keywords = $rule->trigger->keywords;
        if ($keywords !== []) {
            $haystack = trim((string) ($event->payload['text'] ?? $event->payload['content'] ?? '') . ' ' . (string) ($event->payload['title'] ?? ''));
            if ($haystack === '') {
                return false;
            }
            $matched = false;
            foreach ($keywords as $kw) {
                if (mb_stripos($haystack, $kw) !== false) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                return false;
            }
        }

        return true;
    }

    private function buildEventDedupKey(BotEvent $event): string
    {
        if ($event->name === 'member.joined' && isset($event->payload['user_id'])) {
            return 'event:member.joined:user:' . (int) $event->payload['user_id'];
        }
        if (isset($event->payload['comment_id'])) {
            return 'event:' . $event->name . ':comment:' . (int) $event->payload['comment_id'];
        }
        if (isset($event->payload['thread_id'])) {
            return 'event:' . $event->name . ':thread:' . (int) $event->payload['thread_id'];
        }

        return 'event:' . $event->name . ':' . sha1((string) json_encode($event->payload));
    }

    private function buildCrawlDedupKey(CrawledItem $item): string
    {
        $rawKey = trim($item->externalId) !== '' ? trim($item->externalId) : trim($item->url);
        return 'crawl:' . sha1($rawKey);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildEventVariables(BotEvent $event, DateTimeImmutable $now): array
    {
        $vars = $event->payload;
        $username = (string) ($vars['username'] ?? '');
        if ($username !== '' && !isset($vars['mention'])) {
            $vars['mention'] = '@' . $username;
        }
        if (!isset($vars['fullname']) && $username !== '') {
            $vars['fullname'] = $username;
        }
        $vars['date'] = $now->format('Y-m-d');
        $vars['event'] = $event->name;

        return $vars;
    }

    private function findCrawler(string $sourceType): ?CrawlerInterface
    {
        foreach ($this->crawlers as $crawler) {
            if ($crawler->supports($sourceType)) {
                return $crawler;
            }
        }
        return null;
    }
}
