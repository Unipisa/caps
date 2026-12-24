<?php
declare(strict_types=1);

use Migrations\BaseMigration;
use Migrations\Migration\IrreversibleMigrationException;

class RemoveCapsChangeFeed extends BaseMigration
{
    // Frozen list of tables targeted by the retired change-feed migration.
    // Never use a wildcard or enumerate and remove unrelated application triggers.
    private const SOURCES = [
        'proposals', 'chosen_exams', 'chosen_free_choice_exams', 'attachments',
        'proposal_auths', 'users', 'degrees', 'curricula', 'exams', 'groups',
        'tags', 'tags_exams', 'exams_groups', 'compulsory_exams',
        'compulsory_groups', 'free_choice_exams', 'forms', 'form_attachments',
        'form_auths', 'form_templates', 'documents', 'degree_sessions',
        'thesis_defenses', 'thesis_defense_advisors', 'thesis_defense_attachments',
    ];

    public function up(): void
    {
        $engine = $this->getAdapter()->getAdapterType();
        if (!in_array($engine, ['mysql', 'sqlite', 'pgsql', 'postgres', 'postgresql'], true)) {
            throw new RuntimeException('Unsupported change-feed cleanup database engine.');
        }

        // Remove triggers BEFORE their target ledger tables, even if a previous
        // attempt already removed one of the tables. IF EXISTS makes the cleanup
        // restartable after MySQL's implicit DDL commits.
        foreach (self::SOURCES as $table) {
            foreach (['insert', 'update', 'delete'] as $action) {
                $name = 'caps_ch_' . $table . '_' . $action;
                if ($engine === 'mysql') {
                    $this->execute("DROP TRIGGER IF EXISTS `$name`");
                } elseif ($engine === 'sqlite') {
                    $this->execute("DROP TRIGGER IF EXISTS \"$name\"");
                    if ($action === 'update') {
                        $this->execute("DROP TRIGGER IF EXISTS \"{$name}_old\"");
                    }
                } else {
                    if ($this->hasTable($table)) {
                        $this->execute("DROP TRIGGER IF EXISTS \"$name\" ON \"$table\"");
                    }
                    $this->execute("DROP FUNCTION IF EXISTS \"{$name}_fn\"()");
                }
            }
        }

        // Drops only the retired feed's metadata, never business tables.
        foreach (['caps_change_events', 'caps_change_sequence'] as $table) {
            if ($this->hasTable($table)) {
                $this->table($table)->drop()->save();
            }
        }
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('The retired change feed and its event history cannot be restored by rollback.');
    }
}
