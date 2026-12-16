<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Crawler;

use DateTimeImmutable;
use InvalidArgumentException;
use League\HTMLToMarkdown\HtmlConverter;
use Nixforest\AutoBot\Config\GuardrailConfig;
use Nixforest\AutoBot\Config\SourceConfig;
use Nixforest\AutoBot\Contracts\CrawlerInterface;
use Nixforest\AutoBot\Model\CrawledItem;
use SimplePie\SimplePie;
use Throwable;

use function html_entity_decode;
use function trim;

use const ENT_HTML5;
use const ENT_QUOTES;

/**
 * Crawls RSS 2.0 and Atom feeds via SimplePie after fetching through SafeHttpClient.
 */
final readonly class RssCrawler implements CrawlerInterface
{
    private HtmlConverter $markdownConverter;

    public function __construct(
        private SafeHttpClient $httpClient,
        ?HtmlConverter $markdownConverter = null,
    ) {
        $this->markdownConverter = $markdownConverter ?? new HtmlConverter([
            'header_style' => 'atx',
            'strip_tags' => true,
            'remove_nodes' => 'script style iframe noscript',
        ]);
    }

    public function supports(string $sourceType): bool
    {
        return $sourceType === SourceConfig::TYPE_RSS;
    }

    /**
     * @return list<CrawledItem>
     */
    public function fetch(SourceConfig $source, GuardrailConfig $guardrails): array
    {
        $url = trim((string) $source->url);
        if ($url === '') {
            throw new InvalidArgumentException('RSS source URL is required.');
        }

        $response = $this->httpClient->get($url, $guardrails->domainAllowlist);

        $feed = new SimplePie();
        $feed->enable_cache(false);
        $feed->set_raw_data($response->body);
        $feed->init();

        if ($feed->error() !== null) {
            throw new InvalidArgumentException('Invalid RSS/Atom feed: ' . (string) $feed->error());
        }

        $items = [];
        foreach ($feed->get_items() ?? [] as $entry) {
            $link = trim((string) $entry->get_permalink());
            $rawId = trim((string) $entry->get_id(false));
            $externalId = $rawId !== '' ? $rawId : $link;
            $title = html_entity_decode(trim((string) $entry->get_title()), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $rawHtml = (string) ($entry->get_content() ?: $entry->get_description() ?: '');

            $markdown = trim($rawHtml) !== '' ? trim($this->markdownConverter->convert($rawHtml)) : '';
            $authorObj = $entry->get_author();
            $author = $authorObj !== null ? trim((string) ($authorObj->get_name() ?? '')) : null;

            $publishedAt = null;
            $timestamp = $entry->get_date('U');
            if ($timestamp !== null && $timestamp !== '') {
                try {
                    $publishedAt = (new DateTimeImmutable())->setTimestamp((int) $timestamp);
                } catch (Throwable) {
                    $publishedAt = null;
                }
            }

            if ($externalId === '' && $title === '') {
                continue;
            }

            $items[] = new CrawledItem(
                externalId: $externalId !== '' ? $externalId : $title,
                title: $title !== '' ? $title : 'Untitled',
                url: $link,
                contentMarkdown: $markdown,
                author: $author !== '' ? $author : null,
                publishedAt: $publishedAt,
                raw: ['feed_url' => $response->effectiveUrl],
            );
        }

        return $items;
    }
}
