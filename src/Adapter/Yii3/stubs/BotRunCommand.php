<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Adapter\Yii3\stubs;

use Nixforest\AutoBot\BotEngine;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function json_encode;

/**
 * Reusable Symfony Console command for Yii 3 applications.
 * Register in `config/console/params.php` under `yiisoft/yii-console` -> `commands`.
 */
#[AsCommand(
    name: 'bot:run',
    description: 'Evaluate and execute due Nixforest AutoBot rules',
)]
final class BotRunCommand extends Command
{
    public function __construct(
        private readonly BotEngine $engine,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Simulate rule execution without publishing')
            ->addOption('rule', null, InputOption::VALUE_REQUIRED, 'Execute only a single bot rule ID')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Ignore cron schedule match when running manually');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dryRun = (bool) $input->getOption('dry-run');
        $rawRule = $input->getOption('rule');
        $onlyRuleId = $rawRule !== null && $rawRule !== '' ? (int) $rawRule : null;
        $force = (bool) $input->getOption('force');

        $summary = $this->engine->runScheduled(
            dryRun: $dryRun,
            onlyRuleId: $onlyRuleId,
            force: $force,
        );

        $mode = $dryRun ? 'dry-run' : 'live';
        $output->writeln("<info>AutoBot run finished ({$mode})</info>");
        $output->writeln("  Rules evaluated : {$summary->rulesEvaluated}");
        $output->writeln("  Published       : {$summary->publishedCount}");
        $output->writeln("  Drafted         : {$summary->draftedCount}");
        $output->writeln("  Skipped dupes   : {$summary->skippedDuplicates}");
        $output->writeln("  Skipped limits  : {$summary->skippedRateLimit}");

        foreach ($summary->previewActions as $action) {
            $output->writeln('  [Preview] ' . (json_encode($action, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''));
        }

        if ($summary->errors !== []) {
            foreach ($summary->errors as $error) {
                $output->writeln("<error>  [Error] {$error}</error>");
            }
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
