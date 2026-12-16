<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Adapter\Laravel;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Nixforest\AutoBot\AutoBotFactory;
use Nixforest\AutoBot\BotEngine;
use Nixforest\AutoBot\Contracts\ContentFilterInterface;
use Nixforest\AutoBot\Contracts\LlmProviderInterface;
use Nixforest\AutoBot\Contracts\MemberProviderInterface;
use Nixforest\AutoBot\Contracts\PublisherInterface;
use Nixforest\AutoBot\Contracts\StorageInterface;
use Nixforest\AutoBot\Prompt\PromptRuleCompiler;
use Psr\Log\LoggerInterface;

/**
 * Laravel ServiceProvider for nixforest/auto-bot.
 * Auto-discovered via composer.json extra.laravel.providers.
 */
final class AutoBotServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/stubs/config/autobot.php', 'autobot');

        $this->app->singleton(StorageInterface::class, function ($app): StorageInterface {
            $cfg = (array) $app['config']->get('autobot', []);
            if (!empty($cfg['storage']) && is_string($cfg['storage']) && $app->bound($cfg['storage'])) {
                return $app->make($cfg['storage']);
            }
            $connection = $cfg['connection'] ?? null;
            $pdo = DB::connection($connection)->getPdo();
            return AutoBotFactory::createStorage($pdo, $cfg);
        });

        $this->app->singleton(LlmProviderInterface::class, function ($app): LlmProviderInterface {
            return AutoBotFactory::createLlm((array) $app['config']->get('autobot', []));
        });

        $this->app->singleton(PromptRuleCompiler::class, function ($app): PromptRuleCompiler {
            return new PromptRuleCompiler($app->make(LlmProviderInterface::class));
        });

        $this->app->singleton(BotEngine::class, function ($app): BotEngine {
            $cfg = (array) $app['config']->get('autobot', []);
            $publisherClass = (string) ($cfg['publisher'] ?? '');
            if ($publisherClass === '') {
                throw new \RuntimeException('autobot.publisher must be configured in config/autobot.php.');
            }
            /** @var PublisherInterface $publisher */
            $publisher = $app->make($publisherClass);

            $members = !empty($cfg['members']) ? $app->make((string) $cfg['members']) : null;
            $filter = !empty($cfg['content_filter']) ? $app->make((string) $cfg['content_filter']) : null;
            $logger = $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null;

            return AutoBotFactory::createEngine(
                publisher: $publisher,
                storage: $app->make(StorageInterface::class),
                config: $cfg,
                members: $members instanceof MemberProviderInterface ? $members : null,
                contentFilter: $filter instanceof ContentFilterInterface ? $filter : null,
                logger: $logger instanceof LoggerInterface ? $logger : null,
            );
        });

        $this->app->alias(BotEngine::class, 'autobot');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/stubs/config/autobot.php' => $this->app->configPath('autobot.php'),
            ], 'autobot-config');

            $this->publishes([
                __DIR__ . '/stubs/migrations/2026_12_14_000000_create_autobot_tables.php' => $this->app->databasePath('migrations/2026_12_14_000000_create_autobot_tables.php'),
            ], 'autobot-migrations');

            $this->commands([
                RunBotCommand::class,
            ]);
        }
    }
}
