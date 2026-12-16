<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use Nixforest\AutoBot\Config\GuardrailConfig;
use Nixforest\AutoBot\Config\SourceConfig;
use Nixforest\AutoBot\Crawler\FacebookGraphCrawler;
use Nixforest\AutoBot\Crawler\RssCrawler;
use Nixforest\AutoBot\Crawler\SafeHttpClient;
use Nixforest\AutoBot\Crawler\WebArticleCrawler;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CrawlerTest extends TestCase
{
    public function testSafeHttpClientBlocksSsrfSchemesIpsDnsAndRedirects(): void
    {
        $publicDns = static fn (string $host): array => ['93.184.216.34'];
        $mock = new MockHandler([
            new Response(302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
        ]);
        $client = new SafeHttpClient(
            client: new Client(['handler' => HandlerStack::create($mock), 'http_errors' => false]),
            dnsResolver: $publicDns,
        );

        // 1. Disallowed schemes
        foreach (['file:///etc/passwd', 'ftp://example.com/a', 'gopher://127.0.0.1:6379'] as $badScheme) {
            try {
                $client->assertSafeUrl($badScheme);
                self::fail('Expected exception for scheme: ' . $badScheme);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // 2. Embedded credentials
        try {
            $client->assertSafeUrl('https://user:pass@example.com/feed');
            self::fail('Expected exception for embedded credentials.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // 3. Literal private/reserved IPs & localhost
        foreach ([
            'http://localhost/admin',
            'http://127.0.0.1/status',
            'http://10.0.0.5/internal',
            'http://169.254.169.254/latest/meta-data/',
            'http://192.168.1.1/',
            'http://[::1]/',
            'http://metadata.google.internal/computeMetadata/v1/',
        ] as $privateUrl) {
            try {
                $client->assertSafeUrl($privateUrl);
                self::fail('Expected exception for private URL: ' . $privateUrl);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // 4. Redirect to metadata IP must be blocked
        $this->expectException(InvalidArgumentException::class);
        $client->get('https://example.com/redirect-to-metadata');
    }

    public function testSafeHttpClientBlocksDnsRebindingToPrivateIpAndEnforcesAllowlist(): void
    {
        $evilDns = static fn (string $host): array => ['10.0.0.42'];
        $evilClient = new SafeHttpClient(
            client: new Client(['handler' => HandlerStack::create(new MockHandler()), 'http_errors' => false]),
            dnsResolver: $evilDns,
        );

        try {
            $evilClient->assertSafeUrl('https://rebind.example.com/feed');
            self::fail('Expected exception when hostname resolves to private IP.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('10.0.0.42', $e->getMessage());
        }

        $publicClient = new SafeHttpClient(
            client: new Client(['handler' => HandlerStack::create(new MockHandler()), 'http_errors' => false]),
            dnsResolver: static fn (string $host): array => ['93.184.216.34'],
        );

        // Allowlist matches subdomain
        $publicClient->assertSafeUrl('https://blog.nixforest.com/rss', ['nixforest.com']);
        $this->addToAssertionCount(1);

        // Unlisted domain is rejected
        $this->expectException(InvalidArgumentException::class);
        $publicClient->assertSafeUrl('https://other.org/rss', ['nixforest.com']);
    }

    public function testRssCrawlerParsesFeedItemsToMarkdown(): void
    {
        $rssXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0">
  <channel>
    <title>Nixforest Tech Blog</title>
    <link>https://blog.example.com</link>
    <description>Engineering updates</description>
    <item>
      <title>Hardening PHP &amp; Yii3</title>
      <link>https://blog.example.com/posts/yii3-security</link>
      <guid>post-guid-101</guid>
      <pubDate>Mon, 14 Dec 2026 09:00:00 +0700</pubDate>
      <description><![CDATA[<p>Hello <strong>Team</strong>! Check <a href="https://example.com">docs</a>.</p><script>alert(1)</script>]]></description>
    </item>
  </channel>
</rss>
XML;

        $http = $this->createMockHttpClient([
            new Response(200, ['Content-Type' => 'application/rss+xml'], $rssXml),
        ]);

        $crawler = new RssCrawler($http);
        self::assertTrue($crawler->supports(SourceConfig::TYPE_RSS));

        $items = $crawler->fetch(
            new SourceConfig(type: SourceConfig::TYPE_RSS, url: 'https://blog.example.com/feed.xml'),
            new GuardrailConfig(domainAllowlist: ['blog.example.com']),
        );

        self::assertCount(1, $items);
        self::assertSame('post-guid-101', $items[0]->externalId);
        self::assertSame('Hardening PHP & Yii3', $items[0]->title);
        self::assertSame('https://blog.example.com/posts/yii3-security', $items[0]->url);
        self::assertStringContainsString('**Team**', $items[0]->contentMarkdown);
        self::assertStringNotContainsString('alert(1)', $items[0]->contentMarkdown);
    }

    public function testWebArticleCrawlerListingAndDetailExtraction(): void
    {
        $listingHtml = <<<'HTML'
<!doctype html>
<html><body>
  <div class="post-list">
    <a class="post-link" href="/articles/first-post">First Post</a>
    <a class="post-link" href="https://blog.example.com/articles/second-post">Second Post</a>
  </div>
</body></html>
HTML;

        $article1Html = <<<'HTML'
<!doctype html>
<html><body>
  <nav>Menu</nav>
  <article>
    <h1>First Post Title</h1>
    <div class="entry-content"><p>Paragraph with <em>Markdown</em> formatting.</p><script>bad()</script></div>
  </article>
</body></html>
HTML;

        $article2Html = <<<'HTML'
<!doctype html>
<html><body>
  <article>
    <h1>Second Post Title</h1>
    <div class="entry-content"><p>Second article body.</p></div>
  </article>
</body></html>
HTML;

        $http = $this->createMockHttpClient([
            new Response(200, [], $listingHtml),
            new Response(200, [], $article1Html),
            new Response(200, [], $article2Html),
        ]);

        $crawler = new WebArticleCrawler($http);
        self::assertTrue($crawler->supports(SourceConfig::TYPE_WEB));

        $items = $crawler->fetch(
            new SourceConfig(
                type: SourceConfig::TYPE_WEB,
                url: 'https://blog.example.com/',
                selector: 'a.post-link',
                titleSelector: 'h1',
                contentSelector: '.entry-content',
            ),
            new GuardrailConfig(maxItemsPerRun: 2, domainAllowlist: ['blog.example.com']),
        );

        self::assertCount(2, $items);
        self::assertSame('First Post Title', $items[0]->title);
        self::assertSame('https://blog.example.com/articles/first-post', $items[0]->url);
        self::assertStringContainsString('*Markdown*', $items[0]->contentMarkdown);
        self::assertStringNotContainsString('bad()', $items[0]->contentMarkdown);
        self::assertSame('Second Post Title', $items[1]->title);
    }

    public function testFacebookGraphCrawlerParsesPostsAndHandlesErrors(): void
    {
        $history = [];
        $payload = json_encode([
            'data' => [
                [
                    'id' => '12345_67890',
                    'message' => "Ra mắt Nixforest AutoBot!\nTự động đăng bài & crawl thông minh.",
                    'created_time' => '2026-12-14T08:00:00+0000',
                    'permalink_url' => 'https://www.facebook.com/12345/posts/67890',
                ],
            ],
        ]);

        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], (string) $payload),
            new Response(200, ['Content-Type' => 'application/json'], '{"error":{"message":"Invalid OAuth access token."}}'),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $http = new SafeHttpClient(
            client: new Client(['handler' => $stack, 'http_errors' => false]),
            dnsResolver: static fn (string $host): array => ['157.240.1.1'],
        );

        $crawler = new FacebookGraphCrawler($http, defaultAccessToken: 'fb-secret-token');
        self::assertTrue($crawler->supports(SourceConfig::TYPE_FACEBOOK));

        $items = $crawler->fetch(
            new SourceConfig(type: SourceConfig::TYPE_FACEBOOK, pageId: '12345'),
            new GuardrailConfig(maxItemsPerRun: 5),
        );

        self::assertCount(1, $items);
        self::assertSame('12345_67890', $items[0]->externalId);
        self::assertSame('Ra mắt Nixforest AutoBot!', $items[0]->title);
        self::assertSame('https://www.facebook.com/12345/posts/67890', $items[0]->url);
        self::assertCount(1, $history);
        self::assertSame('Bearer fb-secret-token', $history[0]['request']->getHeaderLine('Authorization'));

        $this->expectException(RuntimeException::class);
        $crawler->fetch(
            new SourceConfig(type: SourceConfig::TYPE_FACEBOOK, pageId: '12345'),
            new GuardrailConfig(maxItemsPerRun: 5),
        );
    }

    /**
     * @param list<Response> $responses
     */
    private function createMockHttpClient(array $responses): SafeHttpClient
    {
        $mock = new MockHandler($responses);
        return new SafeHttpClient(
            client: new Client(['handler' => HandlerStack::create($mock), 'http_errors' => false]),
            dnsResolver: static fn (string $host): array => ['93.184.216.34'],
        );
    }
}
