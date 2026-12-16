<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Config;

use function array_values;
use function is_array;
use function max;
use function strtolower;
use function trim;

/**
 * Defines safety limits, SSRF domain allowlists, and moderation/draft controls for a bot rule.
 */
final readonly class GuardrailConfig
{
    /**
     * @param int $maxPostsPerDay Maximum number of posts/replies a single rule may publish per day.
     * @param int $maxItemsPerRun Maximum number of items processed in a single scheduled execution.
     * @param bool $draftMode When true, generated posts are saved as drafts in the review queue instead of auto-publishing.
     * @param list<string> $domainAllowlist Optional allowed hostnames for web/RSS crawlers.
     * @param bool $requireModerationCheck When true, generated content passes through the configured ContentFilterInterface.
     */
    public function __construct(
        public int $maxPostsPerDay = 5,
        public int $maxItemsPerRun = 3,
        public bool $draftMode = false,
        public array $domainAllowlist = [],
        public bool $requireModerationCheck = true,
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $allowlist = [];
        $rawList = $data['domain_allowlist'] ?? $data['domainAllowlist'] ?? [];
        if (is_array($rawList)) {
            foreach ($rawList as $domain) {
                $d = strtolower(trim((string) $domain));
                if ($d !== '') {
                    $allowlist[] = $d;
                }
            }
        }

        return new self(
            maxPostsPerDay: max(1, (int) ($data['max_posts_per_day'] ?? $data['maxPostsPerDay'] ?? 5)),
            maxItemsPerRun: max(1, (int) ($data['max_items_per_run'] ?? $data['maxItemsPerRun'] ?? 3)),
            draftMode: (bool) ($data['draft_mode'] ?? $data['draftMode'] ?? false),
            domainAllowlist: array_values($allowlist),
            requireModerationCheck: (bool) ($data['require_moderation_check'] ?? $data['requireModerationCheck'] ?? true),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'max_posts_per_day' => $this->maxPostsPerDay,
            'max_items_per_run' => $this->maxItemsPerRun,
            'draft_mode' => $this->draftMode,
            'domain_allowlist' => $this->domainAllowlist,
            'require_moderation_check' => $this->requireModerationCheck,
        ];
    }
}
