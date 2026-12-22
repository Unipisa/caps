<?php
declare(strict_types=1);

namespace App\Service\Analytics;

use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use InvalidArgumentException;

/** Explicitly allowlisted, read-only record queries on the analytics connection. */
final class RecordQueries
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public static function enabled(): bool
    {
        return getenv('CAPS_ANALYTICS_RECORDS_ENABLED') === 'true';
    }

    public static function fromConfiguration(): self
    {
        if (!self::enabled()) {
            throw new InvalidArgumentException('Record-level analytics is disabled.');
        }
        return new self(AnalyticsConnection::connect());
    }

    /**
     * All identifiers and SQL expressions are server-controlled. No SELECT * and
     * no credential, authorization-secret, or attachment content columns.
     */
    public function fetch(string $dataset, array $args): mixed
    {
        if ($dataset === 'formData' || $dataset === 'formTemplateText') {
            return $this->formText($dataset, $args['id']);
        }

        $single = in_array($dataset, ['proposal', 'form', 'user'], true);
        $dataset = match ($dataset) {
            'proposal' => 'proposals', 'form' => 'forms', 'user' => 'users', default => $dataset,
        };
        [$sql, $filters, $searchColumns] = match ($dataset) {
            'proposals' => [
                'SELECT p.id, p.user_id, p.curriculum_id, p.state, p.modified, p.submitted_date, p.approved_date, '
                . 'c.name AS curriculum_name, d.id AS degree_id, d.name AS degree_name, d.academic_year, '
                . 'SUBSTR(p.note, 1, 4096) AS note, CASE WHEN LENGTH(p.note) > 4096 THEN 1 ELSE 0 END AS note_truncated '
                . 'FROM proposals p LEFT JOIN curricula c ON p.curriculum_id = c.id '
                . 'LEFT JOIN degrees d ON c.degree_id = d.id',
                ['id' => 'p.id', 'userId' => 'p.user_id', 'curriculumId' => 'p.curriculum_id',
                    'degreeId' => 'd.id', 'academicYear' => 'd.academic_year', 'state' => 'p.state'],
                [],
            ],
            'forms' => [
                'SELECT f.id, f.user_id, f.form_template_id, f.state, f.modified, f.date_submitted, f.date_managed, '
                . 't.name AS template_name FROM forms f LEFT JOIN form_templates t ON f.form_template_id = t.id',
                ['id' => 'f.id', 'userId' => 'f.user_id', 'templateId' => 'f.form_template_id', 'state' => 'f.state'],
                ['t.name'],
            ],
            'users' => [
                'SELECT u.id, u.username, u.name, u.givenname, u.surname, u.number, u.email, u.admin, u.supervisor FROM users u',
                ['id' => 'u.id', 'username' => 'u.username', 'number' => 'u.number'],
                ['u.name', 'u.username', 'u.number', 'u.email', 'u.givenname', 'u.surname'],
            ],
            'proposalAttachments' => [
                'SELECT a.id, a.proposal_id, a.user_id, a.filename, a.mimetype, a.created, '
                . 'SUBSTR(a.comment, 1, 4096) AS comment, CASE WHEN LENGTH(a.comment) > 4096 THEN 1 ELSE 0 END AS comment_truncated '
                . 'FROM attachments a',
                ['id' => 'a.id', 'proposalId' => 'a.proposal_id'], [],
            ],
            'formAttachments' => [
                'SELECT a.id, a.form_id, a.user_id, a.filename, a.mimetype, a.created, '
                . 'SUBSTR(a.comment, 1, 4096) AS comment, CASE WHEN LENGTH(a.comment) > 4096 THEN 1 ELSE 0 END AS comment_truncated '
                . 'FROM form_attachments a',
                ['id' => 'a.id', 'formId' => 'a.form_id'], [],
            ],
            'chosenExams' => [
                'SELECT ce.id, ce.proposal_id, ce.exam_id, ce.credits, ce.chosen_year, ce.compulsory_group_id, '
                . 'ce.compulsory_exam_id, ce.free_choice_exam_id, e.name, e.code, e.sector '
                . 'FROM chosen_exams ce LEFT JOIN exams e ON ce.exam_id = e.id',
                ['id' => 'ce.id', 'proposalId' => 'ce.proposal_id'], [],
            ],
            'chosenFreeChoiceExams' => [
                'SELECT ce.id, ce.proposal_id, ce.name, ce.credits, ce.chosen_year FROM chosen_free_choice_exams ce',
                ['id' => 'ce.id', 'proposalId' => 'ce.proposal_id'], [],
            ],
            default => throw new InvalidArgumentException('Unknown record dataset.'),
        };

        // Child datasets always require a parent; never permit an unscoped attachment fetch.
        $parent = match ($dataset) {
            'proposalAttachments', 'chosenExams', 'chosenFreeChoiceExams' => 'proposalId',
            'formAttachments' => 'formId', default => null,
        };
        if (($parent !== null && !isset($args[$parent])) || ($single && !isset($args['id']))) {
            throw new InvalidArgumentException('A record ID is required.');
        }

        $conditions = [];
        $params = [];
        $types = [];
        foreach ($filters as $key => $column) {
            if (!isset($args[$key])) {
                continue;
            }
            $value = $args[$key];
            if (is_int($value) && ($value < 1 || ($key === 'academicYear' && ($value < 1900 || $value > 9999)))) {
                throw new InvalidArgumentException('Invalid ID or academic year.');
            }
            if (is_string($value) && (trim($value) === '' || strlen($value) > 255)) {
                throw new InvalidArgumentException('Invalid filter value.');
            }
            $conditions[] = "$column = :$key";
            $params[$key] = $value;
            $types[$key] = is_int($value) ? 'integer' : 'string';
        }
        if (isset($args['afterId'])) {
            if ($args['afterId'] < 1) {
                throw new InvalidArgumentException('IDs must be positive.');
            }
            $conditions[] = $filters['id'] . ' > :afterId';
            $params['afterId'] = $args['afterId'];
            $types['afterId'] = 'integer';
        }
        if (isset($args['search'])) {
            $search = trim($args['search']);
            if ($search === '' || strlen($search) > 100 || !$searchColumns) {
                throw new InvalidArgumentException('Search must contain 1 to 100 bytes.');
            }
            $pattern = '%' . strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $parts = [];
            foreach ($searchColumns as $i => $column) {
                $parts[] = "LOWER($column) LIKE :search$i ESCAPE '!'";
                $params["search$i"] = $pattern;
                $types["search$i"] = 'string';
            }
            $conditions[] = '(' . implode(' OR ', $parts) . ')';
        }
        $limit = $single ? 1 : ($args['limit'] ?? 20);
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('Limit must be between 1 and 100.');
        }
        if ($conditions) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $rows = $this->connection->execute(
            $sql . ' ORDER BY ' . $filters['id'] . ' LIMIT ' . ($limit + 1), $params, $types
        )->fetchAll('assoc');
        return $single ? ($rows[0] ?? null) : [
            'rows' => array_slice($rows, 0, $limit), 'truncated' => count($rows) > $limit,
        ];
    }

    /** Fetch submitted JSON or template snapshot only if explicitly selected. */
    private function formText(string $dataset, int $id): ?string
    {
        if ($id < 1) {
            throw new InvalidArgumentException('IDs must be positive.');
        }
        $expression = $dataset === 'formData'
            ? ($this->connection->getDriver() instanceof Mysql ? 'CAST(data AS CHAR)' : 'CAST(data AS TEXT)')
            : 'template_text';
        // Refuse rather than silently truncate JSON or a template. Avoid loading large values into PHP.
        $row = $this->connection->execute(
            "SELECT CASE WHEN LENGTH($expression) <= 32768 THEN $expression ELSE NULL END AS content "
            . 'FROM forms WHERE id = :id', ['id' => $id], ['id' => 'integer']
        )->fetch('assoc');
        if (!$row) {
            return null;
        }
        if ($row['content'] === null || strlen($row['content']) > 32768) {
            throw new InvalidArgumentException('Form content exceeds the 32 KiB API limit or is unavailable.');
        }
        return $row['content'];
    }
}
