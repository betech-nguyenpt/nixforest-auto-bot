<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        $prefix = (string) config('autobot.table_prefix', 'autobot_');

        Schema::create($prefix . 'rules', static function (Blueprint $table): void {
            $table->id();
            $table->string('name', 150);
            $table->integer('owner_user_id')->default(1);
            $table->integer('target_channel_id')->default(0);
            $table->integer('target_thread_id')->nullable();
            $table->string('trigger_type', 32)->default('cron');
            $table->string('cron_expression', 64)->nullable();
            $table->string('event_name', 64)->nullable();
            $table->text('keywords_json')->nullable();
            $table->string('timezone', 64)->default('UTC');
            $table->string('source_type', 32)->default('template');
            $table->mediumText('source_config_json');
            $table->text('guardrails_json');
            $table->text('original_prompt')->nullable();
            $table->boolean('enabled')->default(true);
            $table->integer('created_by')->default(0);
            $table->timestamps();
            $table->index(['enabled']);
        });

        Schema::create($prefix . 'queue', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('rule_id');
            $table->string('title', 255)->default('');
            $table->mediumText('body');
            $table->integer('target_channel_id')->default(0);
            $table->integer('target_thread_id')->nullable();
            $table->string('dedup_key', 191)->default('');
            $table->string('queue_status', 24)->default('pending');
            $table->text('meta_json')->nullable();
            $table->dateTime('scheduled_at')->nullable();
            $table->timestamps();
            $table->index(['rule_id', 'queue_status', 'scheduled_at']);
        });

        Schema::create($prefix . 'processed', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('rule_id');
            $table->string('dedup_key', 191);
            $table->date('processed_date');
            $table->dateTime('created_at');
            $table->unique(['rule_id', 'dedup_key']);
            $table->index(['rule_id', 'processed_date']);
        });

        Schema::create($prefix . 'run_logs', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('rule_id');
            $table->string('run_status', 24)->default('ok');
            $table->text('stats_json')->nullable();
            $table->text('error_message')->nullable();
            $table->dateTime('ran_at');
            $table->index(['rule_id', 'ran_at']);
        });
    }

    public function down(): void
    {
        $prefix = (string) config('autobot.table_prefix', 'autobot_');
        Schema::dropIfExists($prefix . 'run_logs');
        Schema::dropIfExists($prefix . 'processed');
        Schema::dropIfExists($prefix . 'queue');
        Schema::dropIfExists($prefix . 'rules');
    }
};
