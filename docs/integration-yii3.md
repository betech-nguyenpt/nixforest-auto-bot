# Integrating `nixforest/auto-bot` with Yii 3

This guide shows two ways to integrate `nixforest/auto-bot` into any **Yii 3** application:
- **Option A (Fastest):** Use `AutoBotYii3Config` + `PdoStorage` directly with your existing PDO / `yiisoft/db` connection.
- **Option B (Deep Integration):** Implement `StorageInterface` with `yiisoft/active-record` (as done in `nixforest.com`).

---

## 1. Installation

```bash
composer require nixforest/auto-bot
```

---

## 2. Implement Host Ports

At minimum, implement `Nixforest\AutoBot\Contracts\PublisherInterface` so the bot knows how to create posts/comments in your domain model:

```php
<?php

declare(strict_types=1);

namespace App\Bot;

use Nixforest\AutoBot\Contracts\PublisherInterface;
use Nixforest\AutoBot\Model\PublishResult;

final readonly class AppBotPublisher implements PublisherInterface
{
    public function publishThread(
        int $channelId,
        int $authorUserId,
        string $title,
        string $content,
        array $context = [],
    ): PublishResult {
        // Persist post using your repository / ActiveRecord model
        $postId = 42;
        return PublishResult::ok($postId, "/threads/{$postId}");
    }

    public function publishReply(
        int $channelId,
        int $threadId,
        int $authorUserId,
        string $content,
        array $context = [],
    ): PublishResult {
        // Persist reply
        $replyId = 101;
        return PublishResult::ok($replyId, "/threads/{$threadId}#reply-{$replyId}");
    }
}
```

Optionally implement `MemberProviderInterface` and `ContentFilterInterface`.

---

## 3. Register Services in `config/common/di/autobot.php`

```php
<?php

declare(strict_types=1);

use App\Bot\AppBotPublisher;
use Nixforest\AutoBot\Adapter\Yii3\AutoBotYii3Config;
use Nixforest\AutoBot\BotEngine;
use Nixforest\AutoBot\Contracts\PublisherInterface;
use Nixforest\AutoBot\Contracts\StorageInterface;
use Nixforest\AutoBot\Prompt\PromptRuleCompiler;
use Psr\Log\LoggerInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

/** @var array<string, mixed> $params */

return [
    PublisherInterface::class => AppBotPublisher::class,

    StorageInterface::class => static function (ConnectionInterface $db) use ($params): StorageInterface {
        // Ensures PDO connection is open and creates autobot_* tables on first boot if desired
        $db->open();
        return AutoBotYii3Config::createPdoStorage(
            pdo: $db->getActivePDO(),
            params: $params['autobot'] ?? [],
            ensureSchema: false, // set true if you skip manual migrations
        );
    },

    PromptRuleCompiler::class => static fn () => AutoBotYii3Config::createPromptCompiler($params['autobot'] ?? []),

    BotEngine::class => static function (
        PublisherInterface $publisher,
        StorageInterface $storage,
        LoggerInterface $logger,
    ) use ($params): BotEngine {
        return AutoBotYii3Config::createEngine(
            publisher: $publisher,
            storage: $storage,
            params: $params['autobot'] ?? [],
            logger: $logger,
        );
    },
];
```

In `config/common/params.php`:

```php
'autobot' => [
    'table_prefix' => 'autobot_',
    'llm' => [
        'driver' => $_ENV['BOT_LLM_DRIVER'] ?? 'gemini',
        'api_key' => $_ENV['BOT_LLM_API_KEY'] ?? '',
        'model' => $_ENV['BOT_LLM_MODEL'] ?? 'gemini-2.0-flash',
        'url' => $_ENV['BOT_LLM_URL'] ?? '',
    ],
    'facebook_token' => $_ENV['BOT_FB_ACCESS_TOKEN'] ?? '',
],
```

Remember to rebuild config merge caches if using `yiisoft/config`:

```bash
composer yii-config-rebuild
```

---

## 4. Register Console Command

In `config/console/params.php`:

```php
use Nixforest\AutoBot\Adapter\Yii3\stubs\BotRunCommand;

return [
    'yiisoft/yii-console' => [
        'commands' => [
            'bot:run' => BotRunCommand::class,
        ],
    ],
];
```

Run & schedule:

```bash
./yii bot:run --dry-run
./yii bot:run
./yii bot:run --rule=2 --force
```

```cron
* * * * * cd /path/to/yii3 && flock -n /tmp/yii3-autobot.lock ./yii bot:run >> runtime/logs/autobot.log 2>&1
```
