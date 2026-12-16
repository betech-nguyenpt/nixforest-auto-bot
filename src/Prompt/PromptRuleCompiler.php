<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Prompt;

use Cron\CronExpression;
use Nixforest\AutoBot\Config\BotRule;
use Nixforest\AutoBot\Config\GuardrailConfig;
use Nixforest\AutoBot\Config\SourceConfig;
use Nixforest\AutoBot\Config\TriggerConfig;
use Nixforest\AutoBot\Contracts\LlmProviderInterface;
use Nixforest\AutoBot\Llm\NullLlmProvider;
use Throwable;

use function array_values;
use function in_array;
use function is_array;
use function json_decode;
use function max;
use function mb_strtolower;
use function mb_substr;
use function min;
use function parse_url;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use function trim;

/**
 * Compiles a natural-language user prompt (Vietnamese or English) into a validated BotRule.
 * Uses the configured LlmProviderInterface when available and falls back to deterministic
 * rule heuristics when running offline / without API keys.
 */
final readonly class PromptRuleCompiler
{
    private const ALLOWED_TRIGGER_TYPES = [
        TriggerConfig::TYPE_CRON,
        TriggerConfig::TYPE_EVENT,
        TriggerConfig::TYPE_QUEUE,
    ];

    private const ALLOWED_SOURCE_TYPES = [
        SourceConfig::TYPE_TEMPLATE,
        SourceConfig::TYPE_QUEUE,
        SourceConfig::TYPE_RSS,
        SourceConfig::TYPE_WEB,
        SourceConfig::TYPE_FACEBOOK,
        SourceConfig::TYPE_BIRTHDAY,
        SourceConfig::TYPE_WELCOME,
    ];

    private LlmProviderInterface $llm;

    public function __construct(?LlmProviderInterface $llm = null)
    {
        $this->llm = $llm ?? new NullLlmProvider();
    }

    public function compile(
        string $prompt,
        int $ownerUserId,
        int $targetChannelId,
        ?int $targetThreadId = null,
        string $timezone = 'Asia/Ho_Chi_Minh',
        int $createdBy = 0,
    ): PromptCompileResult {
        $cleanPrompt = trim($prompt);
        $warnings = [];

        if ($cleanPrompt !== '' && $this->llm->isAvailable()) {
            try {
                $aiResponse = $this->llm->complete(
                    $this->buildCompilerSystemPrompt($timezone),
                    $cleanPrompt,
                );
                $decoded = $this->extractJsonObject($aiResponse->content);
                if (is_array($decoded)) {
                    $rule = $this->buildValidatedRule(
                        raw: $decoded,
                        originalPrompt: $cleanPrompt,
                        ownerUserId: $ownerUserId,
                        targetChannelId: $targetChannelId,
                        targetThreadId: $targetThreadId,
                        defaultTimezone: $timezone,
                        createdBy: $createdBy,
                        warnings: $warnings,
                    );
                    $explanation = trim((string) ($decoded['explanation'] ?? $rule->name));

                    return new PromptCompileResult(
                        rule: $rule,
                        explanation: $explanation !== '' ? $explanation : $rule->name,
                        usedFallback: false,
                        warnings: $warnings,
                    );
                }
                $warnings[] = 'LLM did not return valid JSON; fell back to heuristic rule parser.';
            } catch (Throwable $e) {
                $warnings[] = 'LLM compilation error (' . $e->getMessage() . '); fell back to heuristic rule parser.';
            }
        } elseif ($cleanPrompt !== '') {
            $warnings[] = 'No LLM provider configured; compiled using built-in prompt heuristics.';
        }

        return $this->compileHeuristic(
            prompt: $cleanPrompt,
            ownerUserId: $ownerUserId,
            targetChannelId: $targetChannelId,
            targetThreadId: $targetThreadId,
            timezone: $timezone,
            createdBy: $createdBy,
            warnings: $warnings,
        );
    }

    /**
     * @param array<string, mixed> $raw
     * @param list<string> $warnings
     */
    private function buildValidatedRule(
        array $raw,
        string $originalPrompt,
        int $ownerUserId,
        int $targetChannelId,
        ?int $targetThreadId,
        string $defaultTimezone,
        int $createdBy,
        array &$warnings,
    ): BotRule {
        $rawTrigger = is_array($raw['trigger'] ?? null) ? $raw['trigger'] : [];
        $rawSource = is_array($raw['source'] ?? null) ? $raw['source'] : [];
        $rawGuardrails = is_array($raw['guardrails'] ?? null) ? $raw['guardrails'] : [];

        $triggerType = (string) ($rawTrigger['type'] ?? TriggerConfig::TYPE_CRON);
        if (!in_array($triggerType, self::ALLOWED_TRIGGER_TYPES, true)) {
            $triggerType = TriggerConfig::TYPE_CRON;
            $warnings[] = 'Normalized unsupported trigger type to cron.';
        }

        $cronExpr = isset($rawTrigger['cron_expression']) ? trim((string) $rawTrigger['cron_expression']) : null;
        if (($triggerType === TriggerConfig::TYPE_CRON || $triggerType === TriggerConfig::TYPE_QUEUE) && ($cronExpr === null || !$this->isValidCron($cronExpr))) {
            $cronExpr = '0 8 * * *';
            $warnings[] = 'Invalid or missing cron expression; defaulted to daily 08:00.';
        }

        $eventName = isset($rawTrigger['event_name']) ? trim((string) $rawTrigger['event_name']) : null;
        if ($triggerType === TriggerConfig::TYPE_EVENT && ($eventName === null || $eventName === '')) {
            $eventName = 'mention.received';
        }

        $keywords = [];
        if (isset($rawTrigger['keywords']) && is_array($rawTrigger['keywords'])) {
            foreach ($rawTrigger['keywords'] as $kw) {
                $val = trim((string) $kw);
                if ($val !== '') {
                    $keywords[] = $val;
                }
            }
        }

        $sourceType = (string) ($rawSource['type'] ?? SourceConfig::TYPE_TEMPLATE);
        if (!in_array($sourceType, self::ALLOWED_SOURCE_TYPES, true)) {
            $sourceType = SourceConfig::TYPE_TEMPLATE;
            $warnings[] = 'Normalized unsupported source type to template.';
        }

        $url = isset($rawSource['url']) ? trim((string) $rawSource['url']) : null;
        if ($url === '') {
            $url = null;
        }
        if ($url !== null && !$this->isHttpUrl($url)) {
            $warnings[] = 'Ignored invalid non-HTTP source URL.';
            $url = null;
        }

        $replyMode = (string) ($rawSource['reply_mode'] ?? SourceConfig::REPLY_MODE_THREAD);
        if (!in_array($replyMode, [SourceConfig::REPLY_MODE_THREAD, SourceConfig::REPLY_MODE_COMMENT], true)) {
            $replyMode = SourceConfig::REPLY_MODE_THREAD;
        }

        $allowlist = [];
        if (isset($rawGuardrails['domain_allowlist']) && is_array($rawGuardrails['domain_allowlist'])) {
            foreach ($rawGuardrails['domain_allowlist'] as $domain) {
                $d = strtolower(trim((string) $domain));
                if ($d !== '') {
                    $allowlist[] = $d;
                }
            }
        }
        if ($allowlist === [] && $url !== null) {
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if ($host !== '') {
                $allowlist[] = $host;
            }
        }

        $name = trim((string) ($raw['name'] ?? ''));
        if ($name === '') {
            $name = mb_substr($originalPrompt, 0, 60) ?: 'AutoBot Rule';
        }

        return new BotRule(
            id: null,
            name: $name,
            enabled: true,
            ownerUserId: $ownerUserId,
            targetChannelId: $targetChannelId,
            trigger: new TriggerConfig(
                type: $triggerType,
                cronExpression: $triggerType === TriggerConfig::TYPE_EVENT ? null : $cronExpr,
                eventName: $triggerType === TriggerConfig::TYPE_EVENT ? $eventName : null,
                keywords: array_values($keywords),
                timezone: trim((string) ($rawTrigger['timezone'] ?? $defaultTimezone)) ?: $defaultTimezone,
            ),
            source: new SourceConfig(
                type: $sourceType,
                url: $url,
                selector: isset($rawSource['selector']) ? (trim((string) $rawSource['selector']) ?: null) : null,
                titleSelector: isset($rawSource['title_selector']) ? (trim((string) $rawSource['title_selector']) ?: null) : null,
                contentSelector: isset($rawSource['content_selector']) ? (trim((string) $rawSource['content_selector']) ?: null) : null,
                pageId: isset($rawSource['page_id']) ? (trim((string) $rawSource['page_id']) ?: null) : null,
                prompt: isset($rawSource['prompt']) ? (trim((string) $rawSource['prompt']) ?: null) : null,
                titleTemplate: trim((string) ($rawSource['title_template'] ?? '{{title}}')) ?: '{{title}}',
                bodyTemplate: trim((string) ($rawSource['body_template'] ?? '{{content}}')) ?: '{{content}}',
                replyMode: $replyMode,
            ),
            guardrails: new GuardrailConfig(
                maxPostsPerDay: min(50, max(1, (int) ($rawGuardrails['max_posts_per_day'] ?? 5))),
                maxItemsPerRun: min(20, max(1, (int) ($rawGuardrails['max_items_per_run'] ?? 3))),
                draftMode: (bool) ($rawGuardrails['draft_mode'] ?? false),
                domainAllowlist: array_values($allowlist),
                requireModerationCheck: true,
            ),
            targetThreadId: $targetThreadId,
            originalPrompt: $originalPrompt,
            createdBy: $createdBy,
        );
    }

    /**
     * @param list<string> $warnings
     */
    private function compileHeuristic(
        string $prompt,
        int $ownerUserId,
        int $targetChannelId,
        ?int $targetThreadId,
        string $timezone,
        int $createdBy,
        array $warnings,
    ): PromptCompileResult {
        $lower = mb_strtolower($prompt);
        $draftMode = str_contains($lower, 'nháp') || str_contains($lower, 'draft') || str_contains($lower, 'duyệt');
        $cronExpr = $this->inferCronExpression($lower);

        // Extract first URL if present
        $url = null;
        if (preg_match('/https?:\/\/[^\s"\'<>]+/i', $prompt, $m) === 1) {
            $url = rtrim($m[0], '.,;!)');
        }

        // 1. Welcome new member
        if (str_contains($lower, 'welcome') || str_contains($lower, 'chào mừng') || str_contains($lower, 'thành viên mới') || str_contains($lower, 'gia nhập')) {
            $replyMode = $targetThreadId !== null && $targetThreadId > 0
                ? SourceConfig::REPLY_MODE_COMMENT
                : SourceConfig::REPLY_MODE_THREAD;
            $rule = new BotRule(
                id: null,
                name: 'Welcome New Member',
                enabled: true,
                ownerUserId: $ownerUserId,
                targetChannelId: $targetChannelId,
                trigger: new TriggerConfig(type: TriggerConfig::TYPE_EVENT, eventName: 'member.joined', timezone: $timezone),
                source: new SourceConfig(
                    type: SourceConfig::TYPE_WELCOME,
                    prompt: $prompt !== '' ? $prompt : null,
                    titleTemplate: '👋 Chào mừng {{fullname}} gia nhập cộng đồng!',
                    bodyTemplate: 'Xin chào {{mention}}! Chúc bạn có những trao đổi thật hữu ích cùng mọi người.',
                    replyMode: $replyMode,
                ),
                guardrails: new GuardrailConfig(maxPostsPerDay: 20, maxItemsPerRun: 1, draftMode: $draftMode),
                targetThreadId: $targetThreadId,
                originalPrompt: $prompt,
                createdBy: $createdBy,
            );

            return new PromptCompileResult($rule, 'Tự động chào mừng thành viên mới khi gia nhập.', true, $warnings);
        }

        // 2. Birthday wishes
        if (str_contains($lower, 'sinh nhật') || str_contains($lower, 'birthday')) {
            $rule = new BotRule(
                id: null,
                name: 'Birthday Wishes Bot',
                enabled: true,
                ownerUserId: $ownerUserId,
                targetChannelId: $targetChannelId,
                trigger: new TriggerConfig(type: TriggerConfig::TYPE_CRON, cronExpression: $cronExpr, timezone: $timezone),
                source: new SourceConfig(
                    type: SourceConfig::TYPE_BIRTHDAY,
                    prompt: $prompt !== '' ? $prompt : null,
                    titleTemplate: '🎂 Chúc mừng sinh nhật {{fullname}}!',
                    bodyTemplate: 'Chúc mừng sinh nhật {{mention}}! Chúc bạn tuổi mới nhiều sức khỏe và thành công.',
                    replyMode: $targetThreadId ? SourceConfig::REPLY_MODE_COMMENT : SourceConfig::REPLY_MODE_THREAD,
                ),
                guardrails: new GuardrailConfig(maxPostsPerDay: 10, maxItemsPerRun: 5, draftMode: $draftMode),
                targetThreadId: $targetThreadId,
                originalPrompt: $prompt,
                createdBy: $createdBy,
            );

            return new PromptCompileResult($rule, 'Tự động gửi lời chúc mừng sinh nhật thành viên theo lịch (' . $cronExpr . ').', true, $warnings);
        }

        // 3. Facebook Page Graph crawler
        if (str_contains($lower, 'facebook') || str_contains($lower, 'fanpage')) {
            $pageId = null;
            if (preg_match('/(?:facebook\.com\/|page[_\s]?id[:=\s]+)([a-zA-Z0-9._-]+)/i', $prompt, $pm) === 1) {
                $pageId = $pm[1];
            }
            $rule = new BotRule(
                id: null,
                name: 'Facebook Page Sync',
                enabled: true,
                ownerUserId: $ownerUserId,
                targetChannelId: $targetChannelId,
                trigger: new TriggerConfig(type: TriggerConfig::TYPE_CRON, cronExpression: $cronExpr, timezone: $timezone),
                source: new SourceConfig(
                    type: SourceConfig::TYPE_FACEBOOK,
                    pageId: $pageId,
                    prompt: $prompt !== '' ? $prompt : null,
                    titleTemplate: '{{title}}',
                    bodyTemplate: "{{content}}\n\nNguồn: {{url}}",
                ),
                guardrails: new GuardrailConfig(maxPostsPerDay: 5, maxItemsPerRun: 3, draftMode: $draftMode, domainAllowlist: ['graph.facebook.com']),
                targetThreadId: $targetThreadId,
                originalPrompt: $prompt,
                createdBy: $createdBy,
            );

            return new PromptCompileResult($rule, 'Tự động lấy bài viết mới từ Facebook Page (' . $cronExpr . ').', true, $warnings);
        }

        // 4. RSS / Web blog crawler
        if ($url !== null) {
            $isRss = str_contains(strtolower($url), 'rss')
                || str_contains(strtolower($url), 'feed')
                || str_ends_with(strtolower($url), '.xml')
                || str_contains(strtolower($url), 'atom');
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));

            $rule = new BotRule(
                id: null,
                name: 'Crawl ' . ($host !== '' ? $host : 'Web'),
                enabled: true,
                ownerUserId: $ownerUserId,
                targetChannelId: $targetChannelId,
                trigger: new TriggerConfig(type: TriggerConfig::TYPE_CRON, cronExpression: $cronExpr, timezone: $timezone),
                source: new SourceConfig(
                    type: $isRss ? SourceConfig::TYPE_RSS : SourceConfig::TYPE_WEB,
                    url: $url,
                    prompt: $prompt,
                    titleTemplate: '{{title}}',
                    bodyTemplate: "{{content}}\n\nNguồn: {{url}}",
                ),
                guardrails: new GuardrailConfig(
                    maxPostsPerDay: 5,
                    maxItemsPerRun: 3,
                    draftMode: $draftMode,
                    domainAllowlist: $host !== '' ? [$host] : [],
                ),
                targetThreadId: $targetThreadId,
                originalPrompt: $prompt,
                createdBy: $createdBy,
            );

            return new PromptCompileResult(
                $rule,
                'Tự động thu thập bài viết (' . ($isRss ? 'RSS' : 'Web') . ') từ ' . $host . ' theo lịch (' . $cronExpr . ').',
                true,
                $warnings,
            );
        }

        // 5. Auto-reply on mention / keywords
        if (str_contains($lower, 'trả lời') || str_contains($lower, 'reply') || str_contains($lower, 'mention') || str_contains($lower, 'từ khóa') || str_contains($lower, 'keyword')) {
            $keywords = [];
            if (preg_match_all('/["\']([^"\']+)["\']/', $prompt, $km) > 0) {
                foreach ($km[1] as $kw) {
                    $k = trim($kw);
                    if ($k !== '') {
                        $keywords[] = $k;
                    }
                }
            }
            $eventName = $keywords !== [] ? 'keyword.matched' : 'mention.received';

            $rule = new BotRule(
                id: null,
                name: 'Auto Reply Bot',
                enabled: true,
                ownerUserId: $ownerUserId,
                targetChannelId: $targetChannelId,
                trigger: new TriggerConfig(type: TriggerConfig::TYPE_EVENT, eventName: $eventName, keywords: $keywords, timezone: $timezone),
                source: new SourceConfig(
                    type: SourceConfig::TYPE_TEMPLATE,
                    prompt: $prompt,
                    bodyTemplate: 'Cảm ơn {{mention}} đã nhắn tin! Đội ngũ sẽ sớm phản hồi chi tiết.',
                    replyMode: SourceConfig::REPLY_MODE_COMMENT,
                ),
                guardrails: new GuardrailConfig(maxPostsPerDay: 15, maxItemsPerRun: 1, draftMode: $draftMode),
                targetThreadId: $targetThreadId,
                originalPrompt: $prompt,
                createdBy: $createdBy,
            );

            return new PromptCompileResult($rule, 'Tự động trả lời bình luận (' . $eventName . ').', true, $warnings);
        }

        // 6. Content Queue
        if (str_contains($lower, 'hàng đợi') || str_contains($lower, 'có sẵn') || str_contains($lower, 'queue')) {
            $rule = new BotRule(
                id: null,
                name: 'Content Queue Publisher',
                enabled: true,
                ownerUserId: $ownerUserId,
                targetChannelId: $targetChannelId,
                trigger: new TriggerConfig(type: TriggerConfig::TYPE_QUEUE, cronExpression: $cronExpr, timezone: $timezone),
                source: new SourceConfig(type: SourceConfig::TYPE_QUEUE),
                guardrails: new GuardrailConfig(maxPostsPerDay: 5, maxItemsPerRun: 1, draftMode: false),
                targetThreadId: $targetThreadId,
                originalPrompt: $prompt,
                createdBy: $createdBy,
            );

            return new PromptCompileResult($rule, 'Tự động đăng bài từ kho nội dung có sẵn theo lịch (' . $cronExpr . ').', true, $warnings);
        }

        // 7. Default scheduled template post
        $rule = new BotRule(
            id: null,
            name: mb_substr($prompt !== '' ? $prompt : 'Scheduled Post Bot', 0, 60),
            enabled: true,
            ownerUserId: $ownerUserId,
            targetChannelId: $targetChannelId,
            trigger: new TriggerConfig(type: TriggerConfig::TYPE_CRON, cronExpression: $cronExpr, timezone: $timezone),
            source: new SourceConfig(
                type: SourceConfig::TYPE_TEMPLATE,
                prompt: $prompt !== '' ? $prompt : null,
                titleTemplate: 'Cập nhật định kỳ ngày {{date}}',
                bodyTemplate: $prompt !== '' ? $prompt : 'Thông báo định kỳ từ hệ thống ngày {{date}}.',
            ),
            guardrails: new GuardrailConfig(maxPostsPerDay: 3, maxItemsPerRun: 1, draftMode: $draftMode),
            targetThreadId: $targetThreadId,
            originalPrompt: $prompt,
            createdBy: $createdBy,
        );

        return new PromptCompileResult($rule, 'Tự động đăng bài định kỳ theo lịch (' . $cronExpr . ').', true, $warnings);
    }

    private function inferCronExpression(string $lower): string
    {
        $hour = 8;
        $minute = 0;
        if (preg_match('/\b(\d{1,2})\s*(?::|h|giờ)\s*(\d{1,2})?\b/u', $lower, $tm) === 1) {
            $h = (int) $tm[1];
            $m = isset($tm[2]) && $tm[2] !== '' ? (int) $tm[2] : 0;
            if ($h >= 0 && $h <= 23 && $m >= 0 && $m <= 59) {
                $hour = $h;
                $minute = $m;
            }
        }

        if (str_contains($lower, 'hàng tháng') || str_contains($lower, 'mỗi tháng') || str_contains($lower, 'monthly')) {
            return $minute . ' ' . $hour . ' 1 * *';
        }
        if (str_contains($lower, 'thứ 2') || str_contains($lower, 'thứ hai') || str_contains($lower, 'monday') || str_contains($lower, 'hàng tuần') || str_contains($lower, 'weekly')) {
            return $minute . ' ' . $hour . ' * * 1';
        }
        if (str_contains($lower, 'mỗi giờ') || str_contains($lower, 'hourly')) {
            return $minute . ' * * * *';
        }

        return $minute . ' ' . $hour . ' * * *';
    }

    private function buildCompilerSystemPrompt(string $timezone): string
    {
        return <<<PROMPT
You convert a user's automation request into a strict JSON BotRule object for Nixforest AutoBot.
Return ONLY valid JSON (no prose outside JSON). Schema:
{
  "name": "string (short descriptive title)",
  "trigger": {
    "type": "cron | event | queue",
    "cron_expression": "5-field cron string when type is cron or queue, else null",
    "event_name": "member.joined | mention.received | keyword.matched when type is event, else null",
    "keywords": ["optional keyword strings"],
    "timezone": "{$timezone}"
  },
  "source": {
    "type": "welcome | birthday | template | queue | rss | web | facebook",
    "url": "http/https URL or null",
    "selector": "optional CSS selector for web links",
    "title_selector": "optional CSS selector",
    "content_selector": "optional CSS selector",
    "page_id": "Facebook Page ID or null",
    "prompt": "instruction for generating/summarizing content or null",
    "title_template": "template using {{title}}, {{fullname}}, {{date}}",
    "body_template": "template using {{content}}, {{mention}}, {{url}}",
    "reply_mode": "thread | comment"
  },
  "guardrails": {
    "max_posts_per_day": 5,
    "max_items_per_run": 3,
    "draft_mode": false,
    "domain_allowlist": []
  },
  "explanation": "1 concise sentence describing the rule in the same language as the user prompt"
}
PROMPT;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function extractJsonObject(string $raw): ?array
    {
        $cleaned = trim($raw);
        $cleaned = (string) preg_replace('/^```(?:json)?\s*/i', '', $cleaned);
        $cleaned = (string) preg_replace('/\s*```$/', '', $cleaned);
        $cleaned = trim($cleaned);

        $decoded = json_decode($cleaned, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        $start = strpos($cleaned, '{');
        $end = strrpos($cleaned, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $slice = substr($cleaned, $start, $end - $start + 1);
            $decoded = json_decode($slice, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    private function isValidCron(string $expr): bool
    {
        try {
            new CronExpression($expr);
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function isHttpUrl(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        return $scheme === 'http' || $scheme === 'https';
    }
}
