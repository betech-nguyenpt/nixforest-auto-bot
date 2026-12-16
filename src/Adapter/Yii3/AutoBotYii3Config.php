<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Adapter\Yii3;

use Nixforest\AutoBot\AutoBotFactory;
use Nixforest\AutoBot\BotEngine;
use Nixforest\AutoBot\Contracts\ContentFilterInterface;
use Nixforest\AutoBot\Contracts\LlmProviderInterface;
use Nixforest\AutoBot\Contracts\MemberProviderInterface;
use Nixforest\AutoBot\Contracts\PublisherInterface;
use Nixforest\AutoBot\Contracts\StorageInterface;
use Nixforest\AutoBot\Prompt\PromptRuleCompiler;
use Nixforest\AutoBot\Storage\PdoStorage;
use PDO;
use Psr\Log\LoggerInterface;

/**
 * Helper for registering `nixforest/auto-bot` services inside Yii 3 DI configuration (`config/common/di/*.php`).
 *
 * Works with either your own custom `StorageInterface` implementation or `PdoStorage` initialized
 * from a `\PDO` instance / Yiisoft DB `ConnectionInterface::getActivePDO()`.
 */
final class AutoBotYii3Config
{
    /**
     * Builds a `PdoStorage` instance and optionally guarantees table creation (`ensureSchema()`).
     *
     * @param array<string, mixed> $params
     */
    public static function createPdoStorage(
        PDO $pdo,
        array $params = [],
        bool $ensureSchema = false,
    ): PdoStorage {
        $prefix = (string) ($params['table_prefix'] ?? 'autobot_');
        $storage = new PdoStorage($pdo, $prefix);

        if ($ensureSchema) {
            $storage->ensureSchema();
        }

        return $storage;
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function createLlm(array $params = []): LlmProviderInterface
    {
        return AutoBotFactory::createLlm($params);
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function createPromptCompiler(array $params = []): PromptRuleCompiler
    {
        return AutoBotFactory::createPromptCompiler($params);
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function createEngine(
        PublisherInterface $publisher,
        StorageInterface|PDO|null $storage = null,
        array $params = [],
        ?MemberProviderInterface $members = null,
        ?ContentFilterInterface $contentFilter = null,
        ?LoggerInterface $logger = null,
    ): BotEngine {
        return AutoBotFactory::createEngine(
            publisher: $publisher,
            storage: $storage,
            config: $params,
            members: $members,
            contentFilter: $contentFilter,
            logger: $logger,
        );
    }
}
