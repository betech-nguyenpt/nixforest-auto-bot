<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Crawler;

use DateTimeImmutable;
use InvalidArgumentException;
use Nixforest\AutoBot\Config\GuardrailConfig;
use Nixforest\AutoBot\Config\SourceConfig;
use Nixforest\AutoBot\Contracts\CrawlerInterface;
use Nixforest\AutoBot\Model\CrawledItem;
use RuntimeException;
use Throwable;

use function explode;
use function http_build_query;
use function is_array;
use function json_decode;
use function max;
use function mb_strlen;
use function mb_substr;
use function min;
use function rawurlencode;
use function trim;

/**
 * Fetches posts from a managed Facebook Page via the official Facebook Graph API.
 */
final readonly class FacebookGraphCrawler implements CrawlerInterface
{
    public function __construct(
        private SafeHttpClient $httpClient,
        private string $graphVersion = 'v21.0',
        private ?string $defaultAccessToken = null,
    ) {}

    public function supports(string $sourceType): bool
    {
        return $sourceType === SourceConfig::TYPE_FACEBOOK;
    }

    /**
     * @return list<CrawledItem>
     */
    public function fetch(SourceConfig $source, GuardrailConfig $guardrails): array
    {
        $pageId = trim((string) $source->pageId);
        if ($pageId === '') {
            throw new InvalidArgumentException('Facebook Page ID is required.');
        }

        $token = trim((string) ($source->accessToken ?: $this->defaultAccessToken));
        if ($token === '') {
            throw new InvalidArgumentException('Facebook Graph API access token is required.');
        }

        $limit = min(25, max(1, $guardrails->maxItemsPerRun));
        $query = http_build_query([
            'fields' => 'id,message,story,created_time,permalink_url',
            'limit' => $limit,
        ]);

        $url = 'https://graph.facebook.com/' . rawurlencode($this->graphVersion) . '/' . rawurlencode($pageId) . '/posts?' . $query;
        $allowlist = $guardrails->domainAllowlist !== [] ? $guardrails->domainAllowlist : ['graph.facebook.com'];

        $response = $this->httpClient->get($url, $allowlist, [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
        ]);

        $decoded = json_decode($response->body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid JSON returned from Facebook Graph API.');
        }
        if (isset($decoded['error']['message'])) {
            throw new RuntimeException('Facebook Graph API error: ' . (string) $decoded['error']['message']);
        }

        $posts = $decoded['data'] ?? [];
        if (!is_array($posts)) {
            return [];
        }

        $items = [];
        foreach ($posts as $post) {
            if (!is_array($post)) {
                continue;
            }
            $id = trim((string) ($post['id'] ?? ''));
            $message = trim((string) ($post['message'] ?? $post['story'] ?? ''));
            if ($id === '' || $message === '') {
                continue;
            }

            $permalink = trim((string) ($post['permalink_url'] ?? ('https://facebook.com/' . $id)));
            $title = $this->deriveTitle($message);

            $publishedAt = null;
            if (!empty($post['created_time'])) {
                try {
                    $publishedAt = new DateTimeImmutable((string) $post['created_time']);
                } catch (Throwable) {
                    $publishedAt = null;
                }
            }

            $items[] = new CrawledItem(
                externalId: $id,
                title: $title,
                url: $permalink,
                contentMarkdown: $message,
                publishedAt: $publishedAt,
                raw: $post,
            );
        }

        return $items;
    }

    private function deriveTitle(string $message): string
    {
        $lines = explode("\n", trim($message));
        $firstLine = trim($lines[0]);
        if (mb_strlen($firstLine) > 100) {
            return mb_substr($firstLine, 0, 97) . '...';
        }
        return $firstLine !== '' ? $firstLine : 'Facebook Post';
    }
}
