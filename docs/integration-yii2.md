# Integrating `nixforest/auto-bot` with Yii 2

This guide covers installing and wiring `nixforest/auto-bot` inside a **Yii 2** application (`basic` or `advanced` template) using `AutoBotComponent`, `BotController`, and the built-in migration.

---

## 1. Installation

```bash
composer require nixforest/auto-bot
```

> Note: Yii 2 runs happily on PHP 8.2+. While the core package requires PHP 8.2+, no Laravel or Yii 3 packages are pulled into your `vendor/` directory.

---

## 2. Run Database Migration

Run the included Yii 2 migration directly or copy it to `@app/migrations`:

```bash
php yii migrate --migrationPath=@vendor/nixforest/auto-bot/src/Adapter/Yii2/migrations
```

Alternatively, set `'autoCreateTables' => true` on `AutoBotComponent` for quick local prototyping (uses `PdoStorage::ensureSchema()`).

---

## 3. Implement `PublisherInterface`

Create `components/BotPublisher.php`:

```php
<?php

declare(strict_types=1);

namespace app\components;

use app\models\Comment;
use app\models\Thread;
use Nixforest\AutoBot\Contracts\PublisherInterface;
use Nixforest\AutoBot\Model\PublishResult;
use yii\helpers\Url;

final class BotPublisher implements PublisherInterface
{
    public function publishThread(
        int $channelId,
        int $authorUserId,
        string $title,
        string $content,
        array $context = [],
    ): PublishResult {
        $thread = new Thread([
            'channel_id' => $channelId,
            'created_by' => $authorUserId,
            'title' => $title,
            'content' => $content,
        ]);

        if (!$thread->save()) {
            return PublishResult::fail('Failed to save thread: ' . json_encode($thread->errors));
        }

        return PublishResult::ok((int) $thread->id, Url::to(['/thread/view', 'id' => $thread->id], true));
    }

    public function publishReply(
        int $channelId,
        int $threadId,
        int $authorUserId,
        string $content,
        array $context = [],
    ): PublishResult {
        $comment = new Comment([
            'thread_id' => $threadId,
            'created_by' => $authorUserId,
            'content' => $content,
        ]);

        if (!$comment->save()) {
            return PublishResult::fail('Failed to save reply: ' . json_encode($comment->errors));
        }

        return PublishResult::ok((int) $comment->id, Url::to(['/thread/view', 'id' => $threadId], true));
    }
}
```

---

## 4. Register Component & Console Controller

In `config/main.php` (shared web + console components):

```php
'components' => [
    'autobot' => [
        'class' => \Nixforest\AutoBot\Adapter\Yii2\AutoBotComponent::class,
        'publisher' => \app\components\BotPublisher::class,
        // Optional:
        // 'members' => \app\components\BotMemberProvider::class,
        // 'contentFilter' => \app\components\BotContentFilter::class,
        'db' => 'db',
        'tablePrefix' => 'autobot_',
        'llmDriver' => $_ENV['BOT_LLM_DRIVER'] ?? 'openai',
        'llmApiKey' => $_ENV['BOT_LLM_API_KEY'] ?? '',
        'llmModel' => $_ENV['BOT_LLM_MODEL'] ?? 'gpt-4o-mini',
        'llmUrl' => $_ENV['BOT_LLM_URL'] ?? '',
        'facebookToken' => $_ENV['BOT_FB_ACCESS_TOKEN'] ?? '',
    ],
],
```

In `config/console.php`:

```php
'controllerMap' => [
    'bot' => \Nixforest\AutoBot\Adapter\Yii2\BotController::class,
],
```

---

## 5. Usage in Controllers & Event Handlers

```php
use Nixforest\AutoBot\Model\BotEvent;

// Compile prompt from an admin form
$compiled = Yii::$app->autobot->compilePrompt(
    prompt: 'Every day at 09:00 crawl https://php.net/feed.atom and summarize 1 post to channel #2',
    ownerUserId: 1,
    targetChannelId: 2,
);
$savedRule = Yii::$app->autobot->getStorage()->saveRule($compiled->rule);

// Dispatch welcome bot when a user signs up
Yii::$app->autobot->handleEvent(new BotEvent('member.joined', [
    'user_id' => $user->id,
    'username' => $user->username,
    'channel_id' => 1,
]));
```

---

## 6. Cron Setup

Run from CLI:

```bash
php yii bot/list
php yii bot/run --dryRun=1
php yii bot/run
php yii bot/run --rule=5 --force=1
```

System crontab (`* * * * *`):

```cron
* * * * * cd /path/to/app && flock -n /tmp/yii2-autobot.lock php yii bot/run >> runtime/logs/autobot.log 2>&1
```
