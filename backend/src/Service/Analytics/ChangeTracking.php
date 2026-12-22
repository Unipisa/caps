<?php
declare(strict_types=1);

namespace App\Service\Analytics;

use InvalidArgumentException;

/**
 * Database triggers record committed change events even for REST, CLI, bulk
 * and direct SQL writers. A single locked revision row orders transactions.
 * No event payload contains values from the actual business record.
 */
final class ChangeTracking
{
    /** table => [resource, entity identifier, change category, is aggregate parent] */
    public const SOURCES = [
        'proposals' => ['proposal', 'id', 'PROPOSAL', true],
        'chosen_exams' => ['proposal', 'proposal_id', 'CHOSEN_EXAMS', false],
        'chosen_free_choice_exams' => ['proposal', 'proposal_id', 'FREE_CHOICE_EXAMS', false],
        'attachments' => ['proposal', 'proposal_id', 'ATTACHMENTS', false],
        'proposal_auths' => ['proposal', 'proposal_id', 'OPINION_REQUESTS', false],
        'users' => ['user', 'id', 'PROFILE', true],
        'degrees' => ['degree', 'id', 'CATALOGUE', true],
        'curricula' => ['curriculum', 'id', 'CATALOGUE', true],
        'exams' => ['course', 'id', 'CATALOGUE', true],
        'groups' => ['group', 'id', 'CATALOGUE', true],
        'tags' => ['tag', 'id', 'CATALOGUE', true],
        'tags_exams' => ['course', 'exam_id', 'TAGS', false],
        'exams_groups' => ['group', 'group_id', 'GROUP_MEMBERS', false],
        'compulsory_exams' => ['curriculum', 'curriculum_id', 'REQUIREMENTS', false],
        'compulsory_groups' => ['curriculum', 'curriculum_id', 'REQUIREMENTS', false],
        'free_choice_exams' => ['curriculum', 'curriculum_id', 'REQUIREMENTS', false],
        'forms' => ['form', 'id', 'FORM', true],
        'form_attachments' => ['form', 'form_id', 'ATTACHMENTS', false],
        'form_auths' => ['form', 'form_id', 'OPINION_REQUESTS', false],
        'form_templates' => ['formTemplate', 'id', 'TEMPLATE', true],
        'documents' => ['document', 'id', 'DOCUMENT', true],
        'degree_sessions' => ['degreeSession', 'id', 'SESSION', true],
        'thesis_defenses' => ['thesisDefense', 'id', 'DEFENSE', true],
        'thesis_defense_advisors' => ['thesisDefense', 'thesis_defense_id', 'ADVISORS', false],
        'thesis_defense_attachments' => ['thesisDefense', 'thesis_defense_id', 'ATTACHMENTS', false],
    ];

    public static function install(string $engine, callable $execute, ?array $sources = null): void
    {
        $engine = self::engine($engine);
        foreach ($sources ?? self::SOURCES as $table => [$resource, $column, $category, $parent]) {
            $quotedTable = $engine === 'mysql' ? '`' . $table . '`' : '"' . $table . '"';
            foreach (['insert', 'update', 'delete'] as $action) {
                $name = 'caps_ch_' . $table . '_' . $action;
                $new = 'NEW.' . $column;
                $old = 'OLD.' . $column;
                $delete = $parent ? 'DELETE' : 'UPSERT';
                $event = static fn ($value, $op) =>
                    "UPDATE caps_change_sequence SET revision = revision + 1 WHERE id = 1; "
                    . "INSERT INTO caps_change_events (revision, resource, entity_id, operation, category, changed_at) "
                    . "SELECT revision, '$resource', $value, '$op', '$category', CURRENT_TIMESTAMP FROM caps_change_sequence WHERE id = 1;";
                $body = $action === 'delete' ? $event($old, $delete) : $event($new, 'UPSERT');
                if ($action === 'update') {
                    if ($engine === 'sqlite') {
                        // SQLite supports WHEN on whole triggers, not procedural IF.
                        $execute("CREATE TRIGGER {$name}_old AFTER UPDATE ON $quotedTable WHEN $old <> $new BEGIN "
                            . $event($old, $delete) . ' END');
                    } else {
                        $body = "IF $old <> $new THEN " . $event($old, $delete) . ' END IF; ' . $body;
                    }
                }
                $verb = strtoupper($action);
                if ($engine === 'postgres') {
                    $function = $name . '_fn';
                    $execute("CREATE FUNCTION $function() RETURNS trigger LANGUAGE plpgsql AS " . '$$ BEGIN '
                        . $body . ' RETURN NULL; END; $$');
                    $execute("CREATE TRIGGER $name AFTER $verb ON $quotedTable FOR EACH ROW EXECUTE FUNCTION $function()");
                } elseif ($engine === 'mysql') {
                    $execute("CREATE TRIGGER $name AFTER $verb ON $quotedTable FOR EACH ROW BEGIN $body END");
                } else {
                    $execute("CREATE TRIGGER $name AFTER $verb ON $quotedTable BEGIN $body END");
                }
            }
        }
    }

    public static function uninstall(string $engine, callable $execute): void
    {
        $engine = self::engine($engine);
        foreach (array_keys(self::SOURCES) as $table) {
            $quotedTable = $engine === 'mysql' ? '`' . $table . '`' : '"' . $table . '"';
            foreach (['insert', 'update', 'delete'] as $action) {
                $name = 'caps_ch_' . $table . '_' . $action;
                if ($engine === 'postgres') {
                    $execute("DROP TRIGGER IF EXISTS $name ON $quotedTable");
                    $execute("DROP FUNCTION IF EXISTS {$name}_fn()");
                } else {
                    $execute("DROP TRIGGER IF EXISTS $name");
                    if ($engine === 'sqlite' && $action === 'update') {
                        $execute("DROP TRIGGER IF EXISTS {$name}_old");
                    }
                }
            }
        }
    }

    private static function engine(string $engine): string
    {
        return match ($engine) {
            'mysql' => 'mysql', 'pgsql', 'postgres', 'postgresql' => 'postgres', 'sqlite' => 'sqlite',
            default => throw new InvalidArgumentException('Unsupported change-tracking database engine.'),
        };
    }
}
