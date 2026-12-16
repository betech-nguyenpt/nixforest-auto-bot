<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Tests;

use Generator;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\Usage;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Providers\MessageMapperInterface;
use NeuronAI\Providers\ToolPayloadMapperInterface;
use Nixforest\AutoBot\Config\SourceConfig;
use Nixforest\AutoBot\Config\TriggerConfig;
use Nixforest\AutoBot\Contracts\LlmProviderInterface;
use Nixforest\AutoBot\Llm\NeuronAiLlmProvider;
use Nixforest\AutoBot\Llm\NullLlmProvider;
use Nixforest\AutoBot\Model\LlmResponse;
use Nixforest\AutoBot\Prompt\PromptRuleCompiler;
use PHPUnit\Framework\TestCase;

final class PromptRuleCompilerTest extends TestCase
{
    public function testNeuronAiLlmProviderDelegatesChatAndUsage(): void
    {
        self::assertInstanceOf(NullLlmProvider::class, NeuronAiLlmProvider::fromConfig('none'));

        $fakeNeuronProvider = new class () implements AIProviderInterface {
            public ?string $capturedSystem = null;
            /** @var Message[] */
            public array $capturedMessages = [];

            public function systemPrompt(?string $prompt): AIProviderInterface
            {
                $this->capturedSystem = $prompt;
                return $this;
            }

            public function setTools(array $tools): AIProviderInterface
            {
                return $this;
            }

            public function messageMapper(): MessageMapperInterface
            {
                throw new \LogicException('Not used in test');
            }

            public function toolPayloadMapper(): ToolPayloadMapperInterface
            {
                throw new \LogicException('Not used in test');
            }

            public function chat(array $messages): Message
            {
                $this->capturedMessages = $messages;
                $reply = new AssistantMessage('Xin chào từ Neuron AI');
                $reply->setUsage(new Usage(12, 8));
                return $reply;
            }

            public function chatAsync(array $messages): PromiseInterface
            {
                return Create::promiseFor($this->chat($messages));
            }

            public function stream(array|string $messages, callable $executeToolsCallback): Generator
            {
                yield 'Xin chào';
            }

            public function structured(array $messages, string $class, array $response_schema): Message
            {
                return $this->chat($messages);
            }

            public function setClient(Client $client): AIProviderInterface
            {
                return $this;
            }
        };

        $adapter = new NeuronAiLlmProvider($fakeNeuronProvider, 'gemini-2.0-flash');
        self::assertTrue($adapter->isAvailable());

        $response = $adapter->complete('System instructions', 'User prompt');
        self::assertSame('Xin chào từ Neuron AI', $response->content);
        self::assertSame(12, $response->promptTokens);
        self::assertSame(8, $response->completionTokens);
        self::assertSame('gemini-2.0-flash', $response->model);
        self::assertSame('System instructions', $fakeNeuronProvider->capturedSystem);
    }

    public function testPromptRuleCompilerParsesAiJsonAndSanitizesFields(): void
    {
        $mockLlm = new class () implements LlmProviderInterface {
            public function isAvailable(): bool
            {
                return true;
            }

            public function complete(string $systemPrompt, string $userPrompt): LlmResponse
            {
                $json = <<<'JSON'
```json
{
  "name": "Morning Tech Digest",
  "trigger": {
    "type": "cron",
    "cron_expression": "30 8 * * 1",
    "timezone": "Asia/Ho_Chi_Minh"
  },
  "source": {
    "type": "rss",
    "url": "https://vnexpress.net/rss/so-hoa.rss",
    "prompt": "Tóm tắt 3 ý chính bằng tiếng Việt",
    "reply_mode": "thread"
  },
  "guardrails": {
    "max_posts_per_day": 999,
    "max_items_per_run": 3,
    "draft_mode": true
  },
  "explanation": "Lấy tối đa 3 bài từ RSS VnExpress mỗi sáng thứ 2 lúc 8h30 và lưu nháp."
}
```
JSON;
                return new LlmResponse($json, 50, 80, 'mock');
            }
        };

        $compiler = new PromptRuleCompiler($mockLlm);
        $result = $compiler->compile(
            'Mỗi sáng thứ 2 lúc 8h30 lấy 3 bài từ https://vnexpress.net/rss/so-hoa.rss lưu nháp',
            ownerUserId: 1,
            targetChannelId: 12,
        );

        self::assertFalse($result->usedFallback);
        self::assertSame('Morning Tech Digest', $result->rule->name);
        self::assertSame(TriggerConfig::TYPE_CRON, $result->rule->trigger->type);
        self::assertSame('30 8 * * 1', $result->rule->trigger->cronExpression);
        self::assertSame(SourceConfig::TYPE_RSS, $result->rule->source->type);
        self::assertSame('https://vnexpress.net/rss/so-hoa.rss', $result->rule->source->url);
        self::assertTrue($result->rule->guardrails->draftMode);
        self::assertSame(50, $result->rule->guardrails->maxPostsPerDay); // clamped from 999
        self::assertSame(['vnexpress.net'], $result->rule->guardrails->domainAllowlist);
    }

    public function testPromptRuleCompilerHeuristicFallbackHandlesVietnamesePrompts(): void
    {
        $compiler = new PromptRuleCompiler(new NullLlmProvider());

        // 1. Welcome member
        $welcome = $compiler->compile('Tự động chào mừng thành viên mới gia nhập', 1, 5, targetThreadId: 32);
        self::assertTrue($welcome->usedFallback);
        self::assertSame(TriggerConfig::TYPE_EVENT, $welcome->rule->trigger->type);
        self::assertSame('member.joined', $welcome->rule->trigger->eventName);
        self::assertSame(SourceConfig::TYPE_WELCOME, $welcome->rule->source->type);
        self::assertSame(SourceConfig::REPLY_MODE_COMMENT, $welcome->rule->source->replyMode);

        // 2. Birthday monthly/daily
        $bday = $compiler->compile('Chúc mừng sinh nhật thành viên mỗi ngày lúc 8h30', 1, 5);
        self::assertSame(TriggerConfig::TYPE_CRON, $bday->rule->trigger->type);
        self::assertSame('30 8 * * *', $bday->rule->trigger->cronExpression);
        self::assertSame(SourceConfig::TYPE_BIRTHDAY, $bday->rule->source->type);

        // 3. Web blog crawl with draft mode
        $crawl = $compiler->compile('Mỗi thứ 2 lúc 9h crawl bài từ https://engineering.example.com/blog và tạo bản nháp', 1, 8);
        self::assertSame('0 9 * * 1', $crawl->rule->trigger->cronExpression);
        self::assertSame(SourceConfig::TYPE_WEB, $crawl->rule->source->type);
        self::assertSame(['engineering.example.com'], $crawl->rule->guardrails->domainAllowlist);
        self::assertTrue($crawl->rule->guardrails->draftMode);

        // 4. Keyword auto-reply
        $reply = $compiler->compile('Trả lời tự động khi có từ khóa "giá", "liên hệ"', 1, 4);
        self::assertSame(TriggerConfig::TYPE_EVENT, $reply->rule->trigger->type);
        self::assertSame('keyword.matched', $reply->rule->trigger->eventName);
        self::assertSame(['giá', 'liên hệ'], $reply->rule->trigger->keywords);
    }
}
