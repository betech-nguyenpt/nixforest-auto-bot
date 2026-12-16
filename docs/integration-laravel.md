# Integrating `nixforest/auto-bot` with Laravel

This guide walks through installing, configuring, and running `nixforest/auto-bot` inside a **Laravel 10 / 11 / 12** application using the built-in `AutoBotServiceProvider`, `AutoBotFacade`, `PdoStorage`, and Artisan command `bot:run`.

---

## 1. Installation

```bash
composer require nixforest/auto-bot
```

> If the package has not yet been tagged on Packagist, add your Git repository to `composer.json` (`"repositories": [{"type": "vcs", "url": "https://github.com/nixforest/nixforest-auto-bot"}]`) before running `composer require nixforest/auto-bot`.

`AutoBotServiceProvider` and the `AutoBot` facade alias are auto-discovered via Composer `extra.laravel`.

---

## 2. Publish Configuration & Migration

```bash
php artisan vendor:publish --tag=autobot-config
php artisan vendor:publish --tag=autobot-migrations
php artisan migrate
```

This creates:
- `config/autobot.php`
- `database/migrations/2026_12_14_000000_create_autobot_tables.php` (tables: `autobot_rules`, `autobot_queue`, `autobot_processed`, `autobot_run_logs`).

---

## 3. Implement `PublisherInterface`

Create `app/Bot/ForumPublisher.php` (your class that writes threads/comments into your Laravel database/models):

```php
<?php

declare(strict_types=1);

namespace App\Bot;

use App\Models\Comment;
use App\Models\Post;
use Nixforest\AutoBot\Contracts\PublisherInterface;
use Nixforest\AutoBot\Model\PublishResult;

final class ForumPublisher implements PublisherInterface
{
    public function publishThread(
        int $channelId,
        int $authorUserId,
        string $title,
        string $content,
        array $context = [],
    ): PublishResult {
        $post = Post::create([
            'channel_id' => $channelId,
            'user_id' => $authorUserId,
            'title' => $title,
            'body' => $content,
        ]);

        return PublishResult::ok((int) $post->id, route('posts.show', $post));
    }

    public function publishReply(
        int $channelId,
        int $threadId,
        int $authorUserId,
        string $content,
        array $context = [],
    ): PublishResult {
        $comment = Comment::create([
            'post_id' => $threadId,
            'user_id' => $authorUserId,
            'body' => $content,
        ]);

        return PublishResult::ok((int) $comment->id, route('posts.show', $threadId));
    }
}
```

Optionally implement `MemberProviderInterface` (for birthday / welcome bots) and `ContentFilterInterface` (for word filtering).

---

## 4. Configure `config/autobot.php` & `.env`

In `config/autobot.php`:

```php
return [
    'publisher' => \App\Bot\ForumPublisher::class,
    'members' => \App\Bot\ForumMemberProvider::class, // optional
    'content_filter' => null,                         // optional
    'connection' => env('DB_CONNECTION', null),
    'table_prefix' => env('AUTOBOT_TABLE_PREFIX', 'autobot_'),
    'llm' => [
        'driver' => env('BOT_LLM_DRIVER', 'openai'), // gemini | openai | anthropic | ollama | none
        'api_key' => env('BOT_LLM_API_KEY', ''),
        'model' => env('BOT_LLM_MODEL', 'gpt-4o-mini'),
        'url' => env('BOT_LLM_URL', ''),
    ],
    'facebook_token' => env('BOT_FB_ACCESS_TOKEN', ''),
];
```

---

## 5. Compile Prompts, Save Rules & Dispatch Events

```php
use Nixforest\AutoBot\Adapter\Laravel\AutoBotFacade as AutoBot;
use Nixforest\AutoBot\BotEngine;
use Nixforest\AutoBot\Contracts\StorageInterface;
use Nixforest\AutoBot\Model\BotEvent;
use Nixforest\AutoBot\Prompt\PromptRuleCompiler;

// 1) Compile a natural-language prompt into a structured BotRule
$result = app(PromptRuleCompiler::class)->compile(
    prompt: 'Chào mừng thành viên mới gia nhập vào kênh #1 lúc vừa đăng ký',
    ownerUserId: 1,
    targetChannelId: 1,
);

// 2) Persist the rule using PdoStorage (bound to StorageInterface)
$savedRule = app(StorageInterface::class)->saveRule($result->rule);

// 3) Fire an event when a user registers or comments
AutoBot::handleEvent(new BotEvent('member.joined', [
    'user_id' => $user->id,
    'username' => $user->name,
    'channel_id' => 1,
]));
```

---

## 6. Schedule `bot:run` in Laravel

Run manually or test in dry-run mode:

```bash
php artisan bot:run --dry-run
php artisan bot:run
php artisan bot:run --rule=3 --force
```

Register in `routes/console.php` (Laravel 11/12) or `app/Console/Kernel.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('bot:run')->everyMinute()->withoutOverlapping();
```
