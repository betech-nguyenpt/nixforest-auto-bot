<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Adapter\Yii2;

use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Console;

use function count;
use function json_encode;

/**
 * Yii 2 console controller for executing and inspecting AutoBot rules.
 *
 * Register in `config/console.php`:
 * ```php
 * 'controllerMap' => [
 *     'bot' => \Nixforest\AutoBot\Adapter\Yii2\BotController::class,
 * ],
 * ```
 * Then run: `php yii bot/run`, `php yii bot/run --dryRun=1`, `php yii bot/list`.
 */
class BotController extends Controller
{
    public string $component = 'autobot';
    public bool $dryRun = false;
    public ?int $rule = null;
    public bool $force = false;

    public function options($actionID): array
    {
        $options = parent::options($actionID);
        if ($actionID === 'run') {
            $options[] = 'dryRun';
            $options[] = 'rule';
            $options[] = 'force';
        }
        $options[] = 'component';

        return $options;
    }

    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), [
            'd' => 'dryRun',
            'r' => 'rule',
            'f' => 'force',
        ]);
    }

    /**
     * Evaluates and runs due bot rules (`php yii bot/run`).
     */
    public function actionRun(): int
    {
        /** @var AutoBotComponent $bot */
        $bot = Yii::$app->get($this->component);

        $summary = $bot->runScheduled(
            dryRun: $this->dryRun,
            onlyRuleId: $this->rule,
            force: $this->force,
        );

        $this->stdout(
            "AutoBot run finished ({$this->modeLabel()}):\n",
            Console::BOLD,
        );
        $this->stdout("  Rules evaluated : {$summary->rulesEvaluated}\n");
        $this->stdout("  Published       : {$summary->publishedCount}\n");
        $this->stdout("  Drafted         : {$summary->draftedCount}\n");
        $this->stdout("  Skipped dupes   : {$summary->skippedDuplicates}\n");
        $this->stdout("  Skipped limits  : {$summary->skippedRateLimit}\n");

        foreach ($summary->previewActions as $action) {
            $encoded = json_encode($action, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->stdout('  [Preview] ' . ($encoded ?: '') . "\n", Console::FG_CYAN);
        }

        if ($summary->errors !== []) {
            foreach ($summary->errors as $error) {
                $this->stderr("  [Error] {$error}\n", Console::FG_RED);
            }
            return ExitCode::UNSPECIFIED_ERROR;
        }

        return ExitCode::OK;
    }

    /**
     * Lists enabled bot rules (`php yii bot/list`).
     */
    public function actionList(): int
    {
        /** @var AutoBotComponent $bot */
        $bot = Yii::$app->get($this->component);
        $rules = $bot->getStorage()->getEnabledRules();

        if ($rules === []) {
            $this->stdout("No enabled bot rules found.\n", Console::FG_YELLOW);
            return ExitCode::OK;
        }

        $this->stdout('Enabled AutoBot rules (' . count($rules) . "):\n", Console::BOLD);
        foreach ($rules as $rule) {
            $this->stdout(
                "  #{$rule->id} [{$rule->trigger->type}/{$rule->source->type}] {$rule->name} -> channel #{$rule->targetChannelId}\n",
            );
        }

        return ExitCode::OK;
    }

    private function modeLabel(): string
    {
        return $this->dryRun ? 'dry-run' : 'live';
    }
}
