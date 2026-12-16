# nixforest/auto-bot

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![PHP Version](https://img.shields.io/badge/PHP-%3E%3D8.2-8892BF.svg)](composer.json)

Framework-agnostic PHP library for **automated community posting, scheduled content crawling, and natural-language AI prompt rule compilation** — ready to plug into **Yii 3**, **Yii 2**, **Laravel**, or standalone PHP projects.

---

## Key Features

- **Rule Engine (`BotEngine`)**:
  - **Cron Schedules**: Daily/hourly/weekly recurring posts (`cron/cron-expression`), birthday greetings, scheduled template posts.
  - **Event-Driven Triggers**: Instant responses to `member.joined`, `mention.received`, `keyword.matched`, or custom domain events.
  - **Content Queue**: Priority queue for pre-authored posts or `draft` items awaiting moderator approval.
- **Built-in Safe Crawlers (`Crawler\*`)**:
  - **RSS / Atom**: Powered by `simplepie/simplepie`.
  - **Web Articles**: Extracts clean Markdown via `symfony/dom-crawler` + `league/html-to-markdown`.
  - **Facebook Public Pages**: Fetches posts via official Meta Graph API (`FacebookGraphCrawler`).
  - **SSRF Protection (`SafeHttpClient`)**: Blocks private/reserved/loopback IP ranges (after DNS resolution too), restricts HTTP/HTTPS schemes, validates every redirect hop, and enforces optional domain allowlists & response size caps.
- **Natural-Language Prompt Compiler (`PromptRuleCompiler`)**:
  - Turns Vietnamese or English prompts (e.g. *"Mỗi ngày 8h sáng lấy 1 bài từ https://hnrss.org/frontpage tóm tắt tiếng Việt đăng vào kênh #2"*) into structured `BotRule` definitions.
  - Powered by **Neuron AI** (`neuron-core/neuron-ai`) supporting **Gemini, OpenAI, Anthropic, and Ollama**, with automatic offline regex heuristic fallback (`NullLlmProvider`).
- **Safety Guardrails**:
  - Per-rule daily rate limits (`max_posts_per_day`), deduplication (`hasProcessed` / `markProcessed`), quiet hours, draft-approval mode (`require_approval`), and host `ContentFilterInterface` moderation hooks.
- **Portable Storage & Framework Adapters**:
  - **`PdoStorage`**: Zero-dependency SQLite / MySQL / PostgreSQL storage implementing `StorageInterface` (with `ensureSchema()` helper).
  - **Laravel**: Auto-discovered `AutoBotServiceProvider`, `AutoBotFacade`, `bot:run` Artisan command, config & migration stubs.
  - **Yii 2**: `AutoBotComponent`, `BotController` (`bot/run`, `bot/list`), and `yii\db\Migration`.
  - **Yii 3**: `AutoBotYii3Config` DI helper and `BotRunCommand` Symfony Console command.

---

## Installation

```bash
composer require nixforest/auto-bot
```

---

## Quick Start (Standalone PHP / SQLite or MySQL via `AutoBotFactory`)

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Nixforest\AutoBot\AutoBotFactory;
use Nixforest\AutoBot\Storage\PdoStorage;

$pdo = new PDO('sqlite:' . __DIR__ . '/bot.sqlite');
$storage = new PdoStorage($pdo, 'autobot_');
$storage->ensureSchema();

$config = [
    'llm' => [
        'driver' => 'gemini', // 'openai' | 'anthropic' | 'ollama' | 'none'
        'api_key' => $_ENV['BOT_LLM_API_KEY'] ?? '',
        'model' => 'gemini-2.0-flash',
    ],
];

// 1. Compile a natural-language prompt into a BotRule
$compiler = AutoBotFactory::createPromptCompiler($config);
$compiled = $compiler->compile(
    prompt: 'Chào mừng thành viên mới gia nhập vào kênh #1',
    ownerUserId: 1,
    targetChannelId: 1,
);
$savedRule = $storage->saveRule($compiled->rule);

// 2. Build engine with your PublisherInterface implementation
$engine = AutoBotFactory::createEngine(
    publisher: $myPublisher,
    storage: $storage,
    config: $config,
);

// 3. Evaluate scheduled rules
$summary = $engine->runScheduled();
```

---

## Framework Integration Guides

- [Laravel 10 / 11 / 12 Integration Guide](docs/integration-laravel.md)
- [Yii 2 Integration Guide](docs/integration-yii2.md)
- [Yii 3 Integration Guide](docs/integration-yii3.md)

---

## Development & Running Tests

```bash
./vendor/bin/phpunit --testdox
```

---

## License

Released under the [MIT License](LICENSE).
