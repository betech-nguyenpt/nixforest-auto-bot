<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Tests;

use DateTimeImmutable;
use Nixforest\AutoBot\Config\BotRule;
use Nixforest\AutoBot\Config\TriggerConfig;
use Nixforest\AutoBot\Prompt\TemplateRenderer;
use PHPUnit\Framework\TestCase;

final class ConfigAndTemplateTest extends TestCase
{
    public function testTriggerCronIsDueRespectsTimezone(): void
    {
        $trigger = new TriggerConfig(
            type: TriggerConfig::TYPE_CRON,
            cronExpression: '30 8 * * *',
            timezone: 'Asia/Ho_Chi_Minh',
        );

        // 01:30 UTC == 08:30 Asia/Ho_Chi_Minh -> due
        $utcDue = new DateTimeImmutable('2026-12-14 01:30:00 UTC');
        self::assertTrue($trigger->isDue($utcDue));

        // 08:30 UTC == 15:30 Asia/Ho_Chi_Minh -> not due
        $utcNotDue = new DateTimeImmutable('2026-12-14 08:30:00 UTC');
        self::assertFalse($trigger->isDue($utcNotDue));
    }

    public function testTriggerInvalidCronReturnsFalse(): void
    {
        $trigger = new TriggerConfig(
            type: TriggerConfig::TYPE_CRON,
            cronExpression: 'invalid cron',
        );

        self::assertFalse($trigger->isDue(new DateTimeImmutable()));
    }

    public function testBotRuleRoundTripSerialization(): void
    {
        $rule = BotRule::fromArray([
            'id' => 7,
            'name' => 'Weekly Digest',
            'enabled' => true,
            'owner_user_id' => 99,
            'target_channel_id' => 5,
            'target_thread_id' => 42,
            'original_prompt' => 'Post weekly digest every Monday',
            'trigger' => [
                'type' => 'cron',
                'cron_expression' => '0 9 * * 1',
                'timezone' => 'Asia/Ho_Chi_Minh',
            ],
            'source' => [
                'type' => 'rss',
                'url' => 'https://example.com/feed.xml',
                'prompt' => 'Summarize in Vietnamese',
                'reply_mode' => 'thread',
            ],
            'guardrails' => [
                'max_posts_per_day' => 10,
                'max_items_per_run' => 4,
                'draft_mode' => true,
                'domain_allowlist' => ['Example.com'],
            ],
        ]);

        $array = $rule->toArray();
        $rehydrated = BotRule::fromArray($array);

        self::assertSame(7, $rehydrated->id);
        self::assertSame('Weekly Digest', $rehydrated->name);
        self::assertSame(99, $rehydrated->ownerUserId);
        self::assertSame(5, $rehydrated->targetChannelId);
        self::assertSame(42, $rehydrated->targetThreadId);
        self::assertSame('0 9 * * 1', $rehydrated->trigger->cronExpression);
        self::assertSame('rss', $rehydrated->source->type);
        self::assertTrue($rehydrated->guardrails->draftMode);
        self::assertSame(['example.com'], $rehydrated->guardrails->domainAllowlist);
    }

    public function testTemplateRendererSupportsNestedAndFallbackValues(): void
    {
        $output = TemplateRenderer::render(
            'Chào mừng {{mention}} ({{user.role|Thành viên mới}}) gia nhập vào {{date}}!',
            [
                'mention' => '@an_nguyen',
                'user' => ['role' => ''],
                'date' => '2026-12-14',
            ],
        );

        self::assertSame('Chào mừng @an_nguyen (Thành viên mới) gia nhập vào 2026-12-14!', $output);
    }
}
