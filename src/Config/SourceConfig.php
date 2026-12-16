<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Config;

use function is_array;

/**
 * Defines where a bot rule gets its content and how it transforms or replies.
 */
final readonly class SourceConfig
{
    public const TYPE_TEMPLATE = 'template';
    public const TYPE_QUEUE = 'queue';
    public const TYPE_RSS = 'rss';
    public const TYPE_WEB = 'web';
    public const TYPE_FACEBOOK = 'facebook';
    public const TYPE_BIRTHDAY = 'birthday';
    public const TYPE_WELCOME = 'welcome';

    public const REPLY_MODE_THREAD = 'thread';
    public const REPLY_MODE_COMMENT = 'comment';

    /**
     * @param string $type Source kind: 'template', 'queue', 'rss', 'web', 'facebook', 'birthday', or 'welcome'.
     * @param string|null $url Target URL for RSS/Atom or web article crawling.
     * @param string|null $selector CSS selector for extracting article links from a listing page.
     * @param string|null $titleSelector CSS selector for article title on detail pages.
     * @param string|null $contentSelector CSS selector for article main content on detail pages.
     * @param string|null $pageId Facebook Page ID when type is 'facebook'.
     * @param string|null $accessToken Optional API token or credential reference.
     * @param string|null $prompt System/transform prompt sent to LLM when summarizing, translating, or replying.
     * @param string $titleTemplate Fallback/template string for post titles using {{key}} placeholders.
     * @param string $bodyTemplate Fallback/template string for post/reply bodies using {{key}} placeholders.
     * @param string $replyMode Whether output creates a new 'thread' or a 'comment' on targetThreadId / event thread.
     * @param array<string, mixed> $extra Additional provider-specific options.
     */
    public function __construct(
        public string $type = self::TYPE_TEMPLATE,
        public ?string $url = null,
        public ?string $selector = null,
        public ?string $titleSelector = null,
        public ?string $contentSelector = null,
        public ?string $pageId = null,
        public ?string $accessToken = null,
        public ?string $prompt = null,
        public string $titleTemplate = '{{title}}',
        public string $bodyTemplate = '{{content}}',
        public string $replyMode = self::REPLY_MODE_THREAD,
        public array $extra = [],
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            type: (string) ($data['type'] ?? self::TYPE_TEMPLATE),
            url: isset($data['url']) ? (string) $data['url'] : null,
            selector: isset($data['selector']) ? (string) $data['selector'] : null,
            titleSelector: isset($data['title_selector']) ? (string) $data['title_selector'] : (isset($data['titleSelector']) ? (string) $data['titleSelector'] : null),
            contentSelector: isset($data['content_selector']) ? (string) $data['content_selector'] : (isset($data['contentSelector']) ? (string) $data['contentSelector'] : null),
            pageId: isset($data['page_id']) ? (string) $data['page_id'] : (isset($data['pageId']) ? (string) $data['pageId'] : null),
            accessToken: isset($data['access_token']) ? (string) $data['access_token'] : (isset($data['accessToken']) ? (string) $data['accessToken'] : null),
            prompt: isset($data['prompt']) ? (string) $data['prompt'] : null,
            titleTemplate: (string) ($data['title_template'] ?? $data['titleTemplate'] ?? '{{title}}'),
            bodyTemplate: (string) ($data['body_template'] ?? $data['bodyTemplate'] ?? '{{content}}'),
            replyMode: (string) ($data['reply_mode'] ?? $data['replyMode'] ?? self::REPLY_MODE_THREAD),
            extra: is_array($data['extra'] ?? null) ? $data['extra'] : [],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'url' => $this->url,
            'selector' => $this->selector,
            'title_selector' => $this->titleSelector,
            'content_selector' => $this->contentSelector,
            'page_id' => $this->pageId,
            'access_token' => $this->accessToken,
            'prompt' => $this->prompt,
            'title_template' => $this->titleTemplate,
            'body_template' => $this->bodyTemplate,
            'reply_mode' => $this->replyMode,
            'extra' => $this->extra,
        ];
    }
}
