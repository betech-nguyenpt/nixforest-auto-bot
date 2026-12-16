<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Adapter\Yii2;

use DateTimeImmutable;
use InvalidArgumentException;
use Nixforest\AutoBot\AutoBotFactory;
use Nixforest\AutoBot\BotEngine;
use Nixforest\AutoBot\Contracts\ContentFilterInterface;
use Nixforest\AutoBot\Contracts\LlmProviderInterface;
use Nixforest\AutoBot\Contracts\MemberProviderInterface;
use Nixforest\AutoBot\Contracts\PublisherInterface;
use Nixforest\AutoBot\Contracts\StorageInterface;
use Nixforest\AutoBot\Model\BotEvent;
use Nixforest\AutoBot\Model\BotRunSummary;
use Nixforest\AutoBot\Prompt\PromptCompileResult;
use Nixforest\AutoBot\Prompt\PromptRuleCompiler;
use Nixforest\AutoBot\Storage\PdoStorage;
use PDO;
use Psr\Log\LoggerInterface;
use Yii;
use yii\base\Component;
use yii\db\Connection;

use function is_array;
use function is_object;
use function is_string;

/**
 * Yii 2 application component integrating `nixforest/auto-bot`.
 *
 * Example `config/main.php`:
 * ```php
 * 'components' => [
 *     'autobot' => [
 *         'class' => \Nixforest\AutoBot\Adapter\Yii2\AutoBotComponent::class,
 *         'publisher' => \app\components\BotPublisher::class,
 *         'llmDriver' => 'openai',
 *         'llmApiKey' => $_ENV['OPENAI_API_KEY'] ?? '',
 *         'llmModel' => 'gpt-4o-mini',
 *     ],
 * ],
 * ```
 */
class AutoBotComponent extends Component
{
    /** @var string|array<string, mixed>|PublisherInterface */
    public string|array|PublisherInterface $publisher = '';

    /** @var string|array<string, mixed>|MemberProviderInterface|null */
    public string|array|MemberProviderInterface|null $members = null;

    /** @var string|array<string, mixed>|ContentFilterInterface|null */
    public string|array|ContentFilterInterface|null $contentFilter = null;

    /** @var string|array<string, mixed>|StorageInterface|null */
    public string|array|StorageInterface|null $storage = null;

    public string|Connection $db = 'db';
    public string $tablePrefix = 'autobot_';
    public bool $autoCreateTables = false;

    public string $llmDriver = 'null';
    public string $llmApiKey = '';
    public string $llmModel = '';
    public string $llmUrl = '';
    public int $llmMaxTokens = 4096;
    public string $facebookToken = '';
    public string $httpUserAgent = 'NixforestAutoBot/1.0 (+https://nixforest.com)';

    public ?LoggerInterface $logger = null;

    private ?StorageInterface $resolvedStorage = null;
    private ?LlmProviderInterface $resolvedLlm = null;
    private ?PromptRuleCompiler $resolvedCompiler = null;
    private ?BotEngine $resolvedEngine = null;

    public function getStorage(): StorageInterface
    {
        if ($this->resolvedStorage instanceof StorageInterface) {
            return $this->resolvedStorage;
        }

        if ($this->storage !== null) {
            $instance = $this->resolveDependency($this->storage, StorageInterface::class);
            if ($instance instanceof StorageInterface) {
                return $this->resolvedStorage = $instance;
            }
        }

        $pdo = $this->resolvePdo();
        $prefix = $this->resolveTablePrefix();
        $pdoStorage = new PdoStorage($pdo, $prefix);

        if ($this->autoCreateTables) {
            $pdoStorage->ensureSchema();
        }

        return $this->resolvedStorage = $pdoStorage;
    }

    public function getLlm(): LlmProviderInterface
    {
        if ($this->resolvedLlm instanceof LlmProviderInterface) {
            return $this->resolvedLlm;
        }

        return $this->resolvedLlm = AutoBotFactory::createLlm($this->buildFactoryConfig());
    }

    public function getCompiler(): PromptRuleCompiler
    {
        if ($this->resolvedCompiler instanceof PromptRuleCompiler) {
            return $this->resolvedCompiler;
        }

        return $this->resolvedCompiler = new PromptRuleCompiler($this->getLlm());
    }

    public function getEngine(): BotEngine
    {
        if ($this->resolvedEngine instanceof BotEngine) {
            return $this->resolvedEngine;
        }

        $publisher = $this->resolveDependency($this->publisher, PublisherInterface::class);
        if (!$publisher instanceof PublisherInterface) {
            throw new InvalidArgumentException(
                'AutoBotComponent::$publisher must be configured with a PublisherInterface implementation or DI definition.',
            );
        }

        $members = $this->members !== null
            ? $this->resolveDependency($this->members, MemberProviderInterface::class)
            : null;
        $contentFilter = $this->contentFilter !== null
            ? $this->resolveDependency($this->contentFilter, ContentFilterInterface::class)
            : null;

        return $this->resolvedEngine = AutoBotFactory::createEngine(
            publisher: $publisher,
            storage: $this->getStorage(),
            config: $this->buildFactoryConfig(),
            members: $members instanceof MemberProviderInterface ? $members : null,
            contentFilter: $contentFilter instanceof ContentFilterInterface ? $contentFilter : null,
            logger: $this->logger,
        );
    }

    public function runScheduled(
        ?DateTimeImmutable $now = null,
        bool $dryRun = false,
        ?int $onlyRuleId = null,
        bool $force = false,
    ): BotRunSummary {
        return $this->getEngine()->runScheduled($now, $dryRun, $onlyRuleId, $force);
    }

    public function handleEvent(BotEvent $event, bool $dryRun = false): BotRunSummary
    {
        return $this->getEngine()->handleEvent($event, $dryRun);
    }

    public function compilePrompt(
        string $prompt,
        int $ownerUserId,
        int $targetChannelId,
        ?int $targetThreadId = null,
        string $timezone = 'Asia/Ho_Chi_Minh',
        int $createdBy = 0,
    ): PromptCompileResult {
        return $this->getCompiler()->compile(
            prompt: $prompt,
            ownerUserId: $ownerUserId,
            targetChannelId: $targetChannelId,
            targetThreadId: $targetThreadId,
            timezone: $timezone,
            createdBy: $createdBy,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildFactoryConfig(): array
    {
        return [
            'llm' => [
                'driver' => $this->llmDriver,
                'api_key' => $this->llmApiKey,
                'model' => $this->llmModel,
                'url' => $this->llmUrl,
                'max_tokens' => $this->llmMaxTokens,
            ],
            'facebook_token' => $this->facebookToken,
            'http_user_agent' => $this->httpUserAgent,
            'table_prefix' => $this->resolveTablePrefix(),
        ];
    }

    private function resolvePdo(): PDO
    {
        $connection = is_string($this->db)
            ? Yii::$app->get($this->db)
            : $this->db;

        if (!$connection instanceof Connection) {
            throw new InvalidArgumentException('AutoBotComponent::$db must reference a yii\db\Connection component.');
        }

        $connection->open();
        if (!$connection->pdo instanceof PDO) {
            throw new InvalidArgumentException('Unable to obtain PDO instance from Yii 2 DB connection.');
        }

        return $connection->pdo;
    }

    private function resolveTablePrefix(): string
    {
        $connection = is_string($this->db) && Yii::$app->has($this->db)
            ? Yii::$app->get($this->db)
            : $this->db;

        if ($connection instanceof Connection && $connection->tablePrefix !== '') {
            return $connection->tablePrefix . $this->tablePrefix;
        }

        return $this->tablePrefix;
    }

    /**
     * @template T of object
     * @param string|array<string, mixed>|object $definition
     * @param class-string<T> $expectedClass
     * @return T|null
     */
    private function resolveDependency(string|array|object $definition, string $expectedClass): ?object
    {
        if (is_object($definition)) {
            if (!$definition instanceof $expectedClass) {
                throw new InvalidArgumentException("Expected instance of {$expectedClass}.");
            }
            return $definition;
        }

        if ($definition === '' || $definition === []) {
            return null;
        }

        $resolved = Yii::createObject($definition);
        if (!$resolved instanceof $expectedClass) {
            throw new InvalidArgumentException("Configured definition must resolve to {$expectedClass}.");
        }

        return $resolved;
    }
}
