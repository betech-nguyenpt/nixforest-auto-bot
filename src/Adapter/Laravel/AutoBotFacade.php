<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Adapter\Laravel;

use Illuminate\Support\Facades\Facade;
use Nixforest\AutoBot\BotEngine;

/**
 * @method static \Nixforest\AutoBot\Model\BotRunSummary runScheduled(?\DateTimeImmutable $now = null, bool $dryRun = false, ?int $onlyRuleId = null, bool $force = false)
 * @method static \Nixforest\AutoBot\Model\BotRunSummary handleEvent(\Nixforest\AutoBot\Model\BotEvent $event, bool $dryRun = false)
 * @method static \Nixforest\AutoBot\Model\PublishResult publishDraft(int $queueItemId, ?int $overrideAuthorUserId = null)
 *
 * @see BotEngine
 */
final class AutoBotFacade extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'autobot';
    }
}
