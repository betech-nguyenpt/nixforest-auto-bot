<?php

declare(strict_types=1);

namespace Nixforest\AutoBot;

use InvalidArgumentException;
use Nixforest\AutoBot\Contracts\ContentFilterInterface;
use Nixforest\AutoBot\Contracts\CrawlerInterface;
use Nixforest\AutoBot\Contracts\LlmProviderInterface;
use Nixforest\AutoBot\Contracts\MemberProviderInterface;
use Nixforest\AutoBot\Contracts\PublisherInterface;
use Nixforest\AutoBot\Contracts\StorageInterface;
use Nixforest\AutoBot\Crawler\FacebookGraphCrawler;
use Nixforest\AutoBot\Crawler\RssCrawler;
use Nixforest\AutoBot\Crawler\SafeHttpClient;
use Nixforest\AutoBot\Crawler\WebArticleCrawler;
use Nixforest\AutoBot\Llm\NeuronAiLlmProvider;
use Nixforest\AutoBot\Llm\NullLlmProvider;
use Nixforest\AutoBot\Prompt\PromptRuleCompiler;
use Nixforest\AutoBot\Storage\InMemoryStorage;
use Nixforest\AutoBot\Storage\PdoStorage;
use PDO;
use Psr\Log\LoggerInterface;

use function is_array;

/**
 * Convenience factory used by framework adapters (Laravel, Yii2, Yii3) and standalone PHP apps.
 */
final class AutoBotFactory
{
    /**
     * @param array<string, mixed> $config Keys: llm, facebook_token, table_prefix, http_user_agent, crawlers
     */
    public static function createLlm(array $config = []): LlmProviderInterface
    {
        if (isset($config['llm_provider']) && $config['llm_provider'] instanceof LlmProviderInterface) {
            return $config['llm_provider'];
        }

        $llmConfig = is_array($config['llm'] ?? null) ? $config['llm'] : [];
        $driver = (string) ($llmConfig['driver'] ?? $config['llm_driver'] ?? 'none');

        if ($driver === '' || $driver === 'none' || $driver === 'null') {
            return new NullLlmProvider();
        }

        return NeuronAiLlmProvider::fromConfig($driver, [
            'api_key' => $llmConfig['api_key'] ?? $config['llm_api_key'] ?? '',
            'model' => $llmConfig['model'] ?? $config['llm_model'] ?? '',
            'url' => $llmConfig['url'] ?? $config['llm_url'] ?? '',
            'max_tokens' => $llmConfig['max_tokens'] ?? 4096,
        ]);
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function createStorage(StorageInterface|PDO|null $storage = null, array $config = []): StorageInterface
    {
        if ($storage instanceof StorageInterface) {
            return $storage;
        }
        if ($storage instanceof PDO) {
            $prefix = (string) ($config['table_prefix'] ?? 'autobot_');
            return new PdoStorage($storage, $prefix);
        }
        return new InMemoryStorage();
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function createPromptCompiler(array $config = []): PromptRuleCompiler
    {
        return new PromptRuleCompiler(self::createLlm($config));
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function createEngine(
        PublisherInterface $publisher,
        StorageInterface|PDO|null $storage = null,
        array $config = [],
        ?MemberProviderInterface $members = null,
        ?ContentFilterInterface $contentFilter = null,
        ?LoggerInterface $logger = null,
    ): BotEngine {
        $resolvedStorage = self::createStorage($storage, $config);
        $llm = self::createLlm($config);

        $userAgent = (string) ($config['http_user_agent'] ?? 'NixforestAutoBot/1.0 (+https://nixforest.com)');
        $httpClient = new SafeHttpClient(userAgent: $userAgent);
        $fbToken = (string) ($config['facebook_token'] ?? '');

        /** @var list<CrawlerInterface> $crawlers */
        $crawlers = [
            new RssCrawler($httpClient),
            new WebArticleCrawler($httpClient),
            new FacebookGraphCrawler($httpClient, defaultAccessToken: $fbToken !== '' ? $fbToken : null),
        ];

        if (isset($config['crawlers']) && is_array($config['crawlers'])) {
            foreach ($config['crawlers'] as $extraCrawler) {
                if (!$extraCrawler instanceof CrawlerInterface) {
                    throw new InvalidArgumentException('Custom crawlers must implement CrawlerInterface.');
                }
                $crawlers[] = $extraCrawler;
            }
        }

        return new BotEngine(
            storage: $resolvedStorage,
            publisher: $publisher,
            members: $members,
            llm: $llm,
            crawlers: $crawlers,
            contentFilter: $contentFilter,
            logger: $logger,
        );
    }
}
