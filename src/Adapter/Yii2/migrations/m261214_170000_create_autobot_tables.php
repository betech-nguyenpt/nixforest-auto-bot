<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Creates AutoBot tables (`{{%autobot_rules}}`, `{{%autobot_queue}}`, `{{%autobot_processed}}`, `{{%autobot_run_logs}}`).
 *
 * Copy to `@app/migrations/` or run directly via:
 * `php yii migrate --migrationPath=@vendor/nixforest/auto-bot/src/Adapter/Yii2/migrations`
 */
class m261214_170000_create_autobot_tables extends Migration
{
    public function safeUp(): void
    {
        $tableOptions = $this->db->driverName === 'mysql'
            ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB'
            : null;

        $this->createTable('{{%autobot_rules}}', [
            'id' => $this->primaryKey(),
            'name' => $this->string(191)->notNull(),
            'enabled' => $this->boolean()->notNull()->defaultValue(true),
            'owner_user_id' => $this->integer()->notNull(),
            'target_channel_id' => $this->integer()->notNull(),
            'target_thread_id' => $this->integer()->null(),
            'original_prompt' => $this->text()->null(),
            'config_json' => $this->text()->notNull(),
            'created_by' => $this->integer()->notNull()->defaultValue(0),
            'created_at' => $this->dateTime()->notNull(),
            'updated_at' => $this->dateTime()->notNull(),
        ], $tableOptions);
        $this->createIndex('idx_autobot_rules_enabled', '{{%autobot_rules}}', ['enabled']);

        $this->createTable('{{%autobot_queue}}', [
            'id' => $this->primaryKey(),
            'rule_id' => $this->integer()->notNull(),
            'title' => $this->string(255)->notNull(),
            'body' => $this->text()->notNull(),
            'target_channel_id' => $this->integer()->notNull(),
            'target_thread_id' => $this->integer()->null(),
            'dedup_key' => $this->string(255)->notNull()->defaultValue(''),
            'status' => $this->string(32)->notNull()->defaultValue('pending'),
            'scheduled_at' => $this->dateTime()->null(),
            'meta_json' => $this->text()->null(),
            'last_error' => $this->text()->null(),
            'created_at' => $this->dateTime()->notNull(),
        ], $tableOptions);
        $this->createIndex('idx_autobot_queue_rule_status', '{{%autobot_queue}}', ['rule_id', 'status']);

        $this->createTable('{{%autobot_processed}}', [
            'id' => $this->primaryKey(),
            'rule_id' => $this->integer()->notNull(),
            'dedup_key' => $this->string(255)->notNull(),
            'processed_at' => $this->dateTime()->notNull(),
        ], $tableOptions);
        $this->createIndex('uk_autobot_processed_rule_key', '{{%autobot_processed}}', ['rule_id', 'dedup_key'], true);

        $this->createTable('{{%autobot_run_logs}}', [
            'id' => $this->primaryKey(),
            'rule_id' => $this->integer()->notNull(),
            'status' => $this->string(32)->notNull(),
            'stats_json' => $this->text()->notNull(),
            'error_message' => $this->text()->null(),
            'ran_at' => $this->dateTime()->notNull(),
        ], $tableOptions);
        $this->createIndex('idx_autobot_run_logs_rule_ran', '{{%autobot_run_logs}}', ['rule_id', 'ran_at']);
    }

    public function safeDown(): void
    {
        $this->dropTable('{{%autobot_run_logs}}');
        $this->dropTable('{{%autobot_processed}}');
        $this->dropTable('{{%autobot_queue}}');
        $this->dropTable('{{%autobot_rules}}');
    }
}
