<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Adapter\Laravel;

use DateTimeImmutable;
use Illuminate\Console\Command;
use Nixforest\AutoBot\BotEngine;

use function sprintf;

/**
 * Artisan command for executing scheduled AutoBot rules in Laravel:
 *   php artisan bot:run {--dry-run} {--rule=} {--force}
 */
final class RunBotCommand extends Command
{
    protected $signature = 'bot:run
        {--dry-run : Preview actions without publishing}
        {--rule= : Run only the specified Bot rule ID}
        {--force : Bypass cron schedule due check}';

    protected $description = 'Run scheduled Nixforest AutoBot rules (auto-post, crawlers, content queue)';

    public function handle(BotEngine $engine): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $ruleRaw = $this->option('rule');
        $ruleId = ($ruleRaw !== null && $ruleRaw !== '') ? (int) $ruleRaw : null;

        $summary = $engine->runScheduled(new DateTimeImmutable(), $dryRun, $ruleId, $force);

        $this->info(sprintf(
            '[AutoBot%s] evaluated=%d published=%d drafted=%d dup_skipped=%d rate_skipped=%d',
            $dryRun ? ' DRY-RUN' : '',
            $summary->rulesEvaluated,
            $summary->publishedCount,
            $summary->draftedCount,
            $summary->skippedDuplicates,
            $summary->skippedRateLimit,
        ));

        foreach ($summary->previewActions as $preview) {
            $this->line(sprintf('  -> [rule #%d] %s', (int) ($preview['rule_id'] ?? 0), (string) ($preview['title'] ?? '')));
        }

        foreach ($summary->errors as $err) {
            $this->error($err);
        }

        return $summary->errors === [] ? self::SUCCESS : self::FAILURE;
    }
}
