<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Crawler;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use InvalidArgumentException;
use League\HTMLToMarkdown\HtmlConverter;
use Nixforest\AutoBot\Config\GuardrailConfig;
use Nixforest\AutoBot\Config\SourceConfig;
use Nixforest\AutoBot\Contracts\CrawlerInterface;
use Nixforest\AutoBot\Model\CrawledItem;
use Symfony\Component\DomCrawler\Crawler;

use function count;
use function in_array;
use function min;
use function str_starts_with;
use function strtolower;
use function trim;

/**
 * Crawls web blog listing pages or individual HTML articles using Symfony DomCrawler,
 * converts extracted content to clean Markdown, and protects all fetches via SafeHttpClient.
 */
final readonly class WebArticleCrawler implements CrawlerInterface
{
    private HtmlConverter $markdownConverter;

    public function __construct(
        private SafeHttpClient $httpClient,
        ?HtmlConverter $markdownConverter = null,
    ) {
        $this->markdownConverter = $markdownConverter ?? new HtmlConverter([
            'header_style' => 'atx',
            'strip_tags' => true,
            'remove_nodes' => 'script style nav footer aside iframe noscript',
        ]);
    }

    public function supports(string $sourceType): bool
    {
        return $sourceType === SourceConfig::TYPE_WEB;
    }

    /**
     * @return list<CrawledItem>
     */
    public function fetch(SourceConfig $source, GuardrailConfig $guardrails): array
    {
        $url = trim((string) $source->url);
        if ($url === '') {
            throw new InvalidArgumentException('Web crawler URL is required.');
        }

        $response = $this->httpClient->get($url, $guardrails->domainAllowlist);
        $dom = new Crawler($response->body, $response->effectiveUrl);

        $linkSelector = trim((string) $source->selector);
        if ($linkSelector === '') {
            // Single-article mode
            $article = $this->extractArticle($dom, $response->effectiveUrl, $source);
            return $article !== null ? [$article] : [];
        }

        // Listing-page mode: collect matching links, resolve relative URLs, fetch articles
        $maxFetch = min(10, $guardrails->maxItemsPerRun * 2);
        $articleUrls = [];
        $baseUri = new Uri($response->effectiveUrl);

        $dom->filter($linkSelector)->each(static function (Crawler $node) use (&$articleUrls, $baseUri, $maxFetch): void {
            if (count($articleUrls) >= $maxFetch) {
                return;
            }
            $href = $node->nodeName() === 'a'
                ? $node->attr('href')
                : ($node->filter('a')->count() > 0 ? $node->filter('a')->first()->attr('href') : null);

            $href = trim((string) $href);
            if ($href === '' || $href === '#' || str_starts_with(strtolower($href), 'javascript:')) {
                return;
            }

            $resolved = (string) UriResolver::resolve($baseUri, new Uri($href));
            if (!in_array($resolved, $articleUrls, true)) {
                $articleUrls[] = $resolved;
            }
        });

        $items = [];
        foreach ($articleUrls as $articleUrl) {
            if (count($items) >= $guardrails->maxItemsPerRun) {
                break;
            }
            $articleResponse = $this->httpClient->get($articleUrl, $guardrails->domainAllowlist);
            $articleDom = new Crawler($articleResponse->body, $articleResponse->effectiveUrl);
            $item = $this->extractArticle($articleDom, $articleResponse->effectiveUrl, $source);
            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $items;
    }

    private function extractArticle(Crawler $dom, string $url, SourceConfig $source): ?CrawledItem
    {
        $title = '';
        $titleSelector = trim((string) $source->titleSelector);
        $candidates = $titleSelector !== '' ? [$titleSelector, 'h1', 'title'] : ['h1', 'article h2', 'title'];
        foreach ($candidates as $sel) {
            if ($dom->filter($sel)->count() > 0) {
                $title = trim($dom->filter($sel)->first()->text(''));
                if ($title !== '') {
                    break;
                }
            }
        }

        $contentHtml = '';
        $contentSelector = trim((string) $source->contentSelector);
        $contentCandidates = $contentSelector !== '' ? [$contentSelector, 'article', 'main', 'body'] : ['article', 'main', 'body'];
        foreach ($contentCandidates as $sel) {
            if ($dom->filter($sel)->count() > 0) {
                $contentHtml = trim($dom->filter($sel)->first()->html(''));
                if ($contentHtml !== '') {
                    break;
                }
            }
        }

        if ($title === '' && $contentHtml === '') {
            return null;
        }

        $markdown = $contentHtml !== '' ? trim($this->markdownConverter->convert($contentHtml)) : '';

        return new CrawledItem(
            externalId: $url,
            title: $title !== '' ? $title : $url,
            url: $url,
            contentMarkdown: $markdown,
            raw: ['source_url' => $url],
        );
    }
}
