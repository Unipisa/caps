<?php
declare(strict_types=1);

namespace App\Service\Analytics;

use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use InvalidArgumentException;

/** Explicitly allowlisted, read-only record queries on the analytics connection. */
final class RecordQueries
{
    private const TEXT_DATASETS = ['formData', 'formTemplateText', 'templateDefinition'];
    public const TEXT_UNAVAILABLE = 'Form content exceeds the 32 KiB API limit or is unavailable.';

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
        if ($dataset === 'degreeSchedule') {
            return $this->schedule($args['day']);
        }
        if ($dataset === 'batch') {
            if (in_array($args['dataset'], self::TEXT_DATASETS, true)) {
                return $this->formTexts($args['dataset'], $args['ids']);
            }
            return $this->fetch($args['dataset'], $args['filters'] + [
                '_batchKey' => $args['key'], '_batchIds' => $args['ids'],
            ]);
        }
        if (in_array($dataset, self::TEXT_DATASETS, true)) {
            return $this->formText($dataset, $args['id']);
        }

        $groupsTable = $this->connection->getDriver() instanceof Mysql ? '`groups`' : '"groups"';
        // MySQL LENGTH counts bytes, while SUBSTR and the other engines count characters.
        $characters = $this->connection->getDriver() instanceof Mysql ? 'CHAR_LENGTH' : 'LENGTH';
        $single = in_array($dataset, ['proposal', 'form', 'user', 'courseRecord', 'curriculumRecord', 'degreeRecord', 'group', 'compulsoryExam', 'compulsoryGroup', 'freeChoiceExam', 'document', 'proposalAttachment', 'formAttachment', 'degreeSession', 'thesisDefense', 'thesisAttachment', 'formTemplate'], true);
        $dataset = match ($dataset) {
            'proposal' => 'proposals', 'form' => 'forms', 'user' => 'users',
            'courseRecord' => 'courseRecords', 'curriculumRecord' => 'curriculumRecords',
            'degreeRecord' => 'degreeRecords', 'group' => 'groups', 'compulsoryExam' => 'compulsoryExams', 'compulsoryGroup' => 'compulsoryGroups', 'freeChoiceExam' => 'freeChoiceExams', 'document' => 'documents', 'proposalAttachment' => 'proposalAttachments', 'formAttachment' => 'formAttachments', 'degreeSession' => 'degreeSessions', 'thesisDefense' => 'thesisDefenses', 'thesisAttachment' => 'thesisAttachments', 'formTemplate' => 'formTemplates', default => $dataset,
        };
        [$sql, $filters, $searchColumns] = match ($dataset) {
            'proposals' => [
                'SELECT p.id, p.user_id, p.curriculum_id, p.state, p.modified, p.submitted_date, p.approved_date, '
                . 'c.name AS curriculum_name, d.id AS degree_id, d.name AS degree_name, d.academic_year, '
                . 'SUBSTR(p.note, 1, 4096) AS note, CASE WHEN ' . $characters . '(p.note) > 4096 THEN 1 ELSE 0 END AS note_truncated '
                . 'FROM proposals p LEFT JOIN curricula c ON p.curriculum_id = c.id '
                . 'LEFT JOIN degrees d ON c.degree_id = d.id',
                ['id' => 'p.id', 'userId' => 'p.user_id', 'curriculumId' => 'p.curriculum_id',
                    'degreeId' => 'd.id', 'academicYear' => 'd.academic_year', 'state' => 'p.state'],
                [],
            ],
            'courseRecords' => [
                'SELECT e.id, e.code, e.name, e.sector, e.credits, SUBSTR(e.notes,1,4096) AS notes FROM exams e',
                ['id' => 'e.id', 'sector' => 'e.sector', 'credits' => 'e.credits', 'code' => 'e.code'], ['e.name', 'e.code'],
            ],
            'curriculumRecords' => [
                'SELECT c.id, c.name, c.degree_id, d.name AS degree_name, d.academic_year, c.credits_per_year, SUBSTR(c.notes,1,4096) AS notes '
                . 'FROM curricula c LEFT JOIN degrees d ON c.degree_id = d.id',
                ['id' => 'c.id', 'degreeId' => 'c.degree_id', 'academicYear' => 'd.academic_year'], ['c.name'],
            ],
            'degreeRecords' => [
                'SELECT d.id, d.name, d.academic_year, d.years, d.enabled, d.default_group_id, d.enable_sharing, '
                . 'd.approval_confirmation, d.submission_confirmation, d.rejection_confirmation, d.attachment_confirmation, '
                . 'SUBSTR(d.approval_message,1,4096) AS approval_message, SUBSTR(d.submission_message,1,4096) AS submission_message, '
                . 'SUBSTR(d.rejection_message,1,4096) AS rejection_message, SUBSTR(d.free_choice_message,1,4096) AS free_choice_message, '
                . 'SUBSTR(d.note_label,1,4096) AS note_label, SUBSTR(d.note_default,1,4096) AS note_default, '
                . 'SUBSTR(d.thesis_session_notes,1,4096) AS thesis_session_notes FROM degrees d',
                ['id' => 'd.id', 'academicYear' => 'd.academic_year', 'years' => 'd.years', 'enabled' => 'd.enabled'], ['d.name'],
            ],
            'groups' => [
                'SELECT g.id, g.name, g.degree_id, d.name AS degree_name, d.academic_year FROM ' . $groupsTable
                . ' g LEFT JOIN degrees d ON g.degree_id = d.id',
                ['id' => 'g.id', 'degreeId' => 'g.degree_id', 'academicYear' => 'd.academic_year'], ['g.name'],
            ],
            'groupCourses' => [
                'SELECT e.id, e.name, e.code, e.sector, e.credits, SUBSTR(e.notes,1,4096) AS notes, eg.group_id '
                . 'FROM exams e JOIN exams_groups eg ON e.id = eg.exam_id',
                ['id' => 'e.id', 'groupId' => 'eg.group_id'], ['e.name', 'e.code'],
            ],
            'courseGroups' => [
                'SELECT g.id, g.name, g.degree_id, eg.exam_id FROM ' . $groupsTable . ' g JOIN exams_groups eg ON g.id = eg.group_id',
                ['id' => 'g.id', 'examId' => 'eg.exam_id'], ['g.name'],
            ],
            'compulsoryExams' => [
                'SELECT ce.id, ce.curriculum_id, ce.exam_id, ce.year, ce.position FROM compulsory_exams ce',
                ['id' => 'ce.id', 'curriculumId' => 'ce.curriculum_id'], [],
            ],
            'compulsoryGroups' => [
                'SELECT cg.id, cg.curriculum_id, cg.group_id, cg.year, cg.position FROM compulsory_groups cg',
                ['id' => 'cg.id', 'curriculumId' => 'cg.curriculum_id'], [],
            ],
            'freeChoiceExams' => [
                'SELECT fe.id, fe.curriculum_id, fe.group_id, fe.year, fe.position FROM free_choice_exams fe',
                ['id' => 'fe.id', 'curriculumId' => 'fe.curriculum_id'], [],
            ],
            'opinionRequests' => [
                'SELECT a.id, a.proposal_id, a.email, a.created FROM proposal_auths a',
                ['id' => 'a.id', 'proposalId' => 'a.proposal_id'], [],
            ],
            'courseTags' => [
                'SELECT t.id, t.name, te.exam_id FROM tags t JOIN tags_exams te ON t.id = te.tag_id',
                ['id' => 't.id', 'examId' => 'te.exam_id'], ['t.name'],
            ],
            'formTemplates' => [
                'SELECT t.id, t.name, t.enabled, t.require_approval, SUBSTR(t.notes,1,4096) AS notes, t.notify_emails FROM form_templates t',
                ['id' => 't.id', 'enabled' => 't.enabled', 'requireApproval' => 't.require_approval'], ['t.name'],
            ],
            'formOpinionRequests' => [
                'SELECT a.id, a.form_id, a.email, a.created FROM form_auths a',
                ['id' => 'a.id', 'formId' => 'a.form_id'], [],
            ],
            'forms' => [
                'SELECT f.id, f.user_id, f.form_template_id, f.state, f.modified, f.date_submitted, f.date_managed, '
                . 't.name AS template_name FROM forms f LEFT JOIN form_templates t ON f.form_template_id = t.id',
                ['id' => 'f.id', 'userId' => 'f.user_id', 'templateId' => 'f.form_template_id', 'state' => 'f.state'],
                ['t.name'],
            ],
            'users' => [
                'SELECT u.id, u.username, u.name, u.givenname, u.surname, u.number, u.email, u.admin, u.supervisor FROM users u',
                ['id' => 'u.id', 'username' => 'u.username', 'number' => 'u.number', 'admin' => 'u.admin', 'supervisor' => 'u.supervisor'],
                ['u.name', 'u.username', 'u.number', 'u.email', 'u.givenname', 'u.surname'],
            ],
            'degreeSessions' => [
                'SELECT s.id, s.type, s.name, s.start_date, s.created, s.modified, '
                . 'SUBSTR(s.instructions,1,4096) AS instructions, s.ask_bachelor_university, s.ask_second_examiners '
                . 'FROM degree_sessions s',
                ['id' => 's.id', 'type' => 's.type'], ['s.name'],
            ],
            'thesisDefenses' => [
                'SELECT td.id, td.user_id, td.degree_session_id, td.source_form_id, td.phone, td.enrollment_year, '
                . 'td.bachelor_university, td.bachelor_degree, SUBSTR(td.title,1,4096) AS title, '
                . 'SUBSTR(td.proposed_second_examiners,1,4096) AS proposed_second_examiners, td.public, td.state, '
                . 'td.scheduled_at, td.venue, td.submitted_at, td.managed_at, td.created, td.modified '
                . 'FROM thesis_defenses td',
                ['id' => 'td.id', 'userId' => 'td.user_id', 'degreeSessionId' => 'td.degree_session_id',
                    'sourceFormId' => 'td.source_form_id', 'state' => 'td.state', 'venue' => 'td.venue', 'public' => 'td.public'],
                ['td.title','td.venue'],
            ],
            'thesisAdvisors' => [
                'SELECT a.id, a.thesis_defense_id, a.name, a.email FROM thesis_defense_advisors a',
                ['id' => 'a.id', 'thesisDefenseId' => 'a.thesis_defense_id'], [],
            ],
            'thesisAttachments' => [
                'SELECT a.id, a.thesis_defense_id, a.filename, a.mimetype, a.created FROM thesis_defense_attachments a',
                ['id' => 'a.id', 'thesisDefenseId' => 'a.thesis_defense_id'], [],
            ],
            'documents' => [
                'SELECT a.id, a.user_id, a.owner_id, a.filename, a.mimetype, a.created, '
                . 'SUBSTR(a.comment,1,4096) AS comment, CASE WHEN ' . $characters . '(a.comment) > 4096 THEN 1 ELSE 0 END AS comment_truncated '
                . 'FROM documents a',
                ['id' => 'a.id', 'userId' => 'a.user_id', 'ownerId' => 'a.owner_id'], ['a.filename', 'a.comment'],
            ],
            'proposalAttachments' => [
                'SELECT a.id, a.proposal_id, a.user_id, a.filename, a.mimetype, a.created, '
                . 'SUBSTR(a.comment, 1, 4096) AS comment, CASE WHEN ' . $characters . '(a.comment) > 4096 THEN 1 ELSE 0 END AS comment_truncated '
                . 'FROM attachments a',
                ['id' => 'a.id', 'proposalId' => 'a.proposal_id'], [],
            ],
            'formAttachments' => [
                'SELECT a.id, a.form_id, a.user_id, a.filename, a.mimetype, a.created, '
                . 'SUBSTR(a.comment, 1, 4096) AS comment, CASE WHEN ' . $characters . '(a.comment) > 4096 THEN 1 ELSE 0 END AS comment_truncated '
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
            'proposalAttachments', 'chosenExams', 'chosenFreeChoiceExams', 'opinionRequests' => 'proposalId',
            'courseTags', 'courseGroups' => 'examId',
            'groupCourses' => 'groupId',
            'compulsoryExams', 'compulsoryGroups', 'freeChoiceExams' => 'curriculumId',
            'thesisAttachments', 'thesisAdvisors' => 'thesisDefenseId', 'formAttachments', 'formOpinionRequests' => 'formId', default => null,
        };
        $batchKey = $args['_batchKey'] ?? null;
        $batchIds = $args['_batchIds'] ?? null;
        if ($batchKey !== null && (!isset($filters[$batchKey]) || !is_array($batchIds)
            || count($batchIds) < 1 || count($batchIds) > 100
            || ($parent !== null && $batchKey !== $parent && !($single && $batchKey === 'id')))) {
            throw new InvalidArgumentException('Invalid batch.');
        }
        if (($parent !== null && !$single && !isset($args[$parent]) && $batchKey !== $parent)
            || ($single && !isset($args['id']) && $batchKey !== 'id')) {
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
            if (is_int($value) && (($key === 'credits' ? $value < 0 : $value < 1) || ($key === 'academicYear' && ($value < 1900 || $value > 9999)))) {
                throw new InvalidArgumentException('Invalid ID or academic year.');
            }
            if (is_string($value) && (trim($value) === '' || strlen($value) > 255)) {
                throw new InvalidArgumentException('Invalid filter value.');
            }
            $conditions[] = "$column = :$key";
            $params[$key] = $value;
            $types[$key] = is_int($value) ? 'integer' : (is_bool($value) ? 'boolean' : 'string');
        }
        // A nested selection can combine its parents' batch with its own ID filter.
        foreach ([
            'batch' => [$filters[$batchKey ?? 'id'], $batchIds],
            'ids' => [$filters['id'], $args['ids'] ?? null],
        ] as $prefix => [$column, $ids]) {
            if ($ids === null) {
                continue;
            }
            if (!is_array($ids) || count($ids) < 1 || count($ids) > 100) {
                throw new InvalidArgumentException('Supply between 1 and 100 IDs.');
            }
            $holders = [];
            foreach (array_values(array_unique($ids)) as $i => $id) {
                if (!is_int($id) || $id < 1) {
                    throw new InvalidArgumentException('IDs must be positive.');
                }
                $holders[] = ":$prefix$i";
                $params["$prefix$i"] = $id;
                $types["$prefix$i"] = 'integer';
            }
            $conditions[] = $column . ' IN (' . implode(',', $holders) . ')';
        }
        if ($dataset === 'proposals') {
            foreach ([
                'studentSearch' => "EXISTS (SELECT 1 FROM users u WHERE u.id = p.user_id AND (LOWER(u.name) LIKE :pattern ESCAPE '!' OR LOWER(u.surname) LIKE :pattern2 ESCAPE '!' OR LOWER(u.number) LIKE :pattern3 ESCAPE '!'))",
                'examSearch' => "EXISTS (SELECT 1 FROM chosen_exams ce JOIN exams e ON ce.exam_id = e.id WHERE ce.proposal_id = p.id AND LOWER(e.name) LIKE :pattern ESCAPE '!')",
                'freeExamSearch' => "EXISTS (SELECT 1 FROM chosen_free_choice_exams ce WHERE ce.proposal_id = p.id AND LOWER(ce.name) LIKE :pattern ESCAPE '!')",
            ] as $key => $condition) {
                if (!isset($args[$key])) {
                    continue;
                }
                $search = trim($args[$key]);
                if ($search === '' || strlen($search) > 100) {
                    throw new InvalidArgumentException('Search must contain 1 to 100 bytes.');
                }
                $pattern = '%' . strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                foreach (['pattern3', 'pattern2', 'pattern'] as $name) {
                    if (str_contains($condition, ':' . $name)) {
                        $condition = str_replace(':' . $name, ':' . $key . $name, $condition);
                        $params[$key . $name] = $pattern;
                        $types[$key . $name] = 'string';
                    }
                }
                $conditions[] = $condition;
            }
        }
        $additionalSearch = match ($dataset) {
            'forms' => [
                'studentSearch' => ['u.name', 'u.givenname', 'u.surname', 'u.number'],
            ],
            'users' => ['givenname' => ['u.givenname'], 'surname' => ['u.surname'], 'email' => ['u.email'], 'name' => ['u.name']],
            default => [],
        };
        foreach ($additionalSearch as $key => $columns) {
            if (!isset($args[$key])) {
                continue;
            }
            $value = trim($args[$key]);
            if ($value === '' || strlen($value) > 100) {
                throw new InvalidArgumentException('Search must contain 1 to 100 bytes.');
            }
            $pattern = '%' . strtr(mb_strtolower($value), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $parts = [];
            foreach ($columns as $i => $column) {
                $param = $key . $i;
                $parts[] = "LOWER($column) LIKE :$param ESCAPE '!'";
                $params[$param] = $pattern;
                $types[$param] = 'string';
            }
            $part = '(' . implode(' OR ', $parts) . ')';
            $conditions[] = $dataset === 'forms'
                ? "EXISTS (SELECT 1 FROM users u WHERE u.id = f.user_id AND $part)" : $part;
        }
        $dateFilters = $dataset === 'proposals' ? [
            'modifiedSince' => ['p.modified', '>='], 'modifiedBefore' => ['p.modified', '<'],
            'submittedSince' => ['p.submitted_date', '>='], 'submittedBefore' => ['p.submitted_date', '<'],
        ] : (in_array($dataset, ['documents', 'proposalAttachments', 'formAttachments'], true) ? [
            'createdSince' => ['a.created', '>='], 'createdBefore' => ['a.created', '<'],
        ] : []);
        if ($dataset === 'forms') {
            $dateFilters = ['submittedSince' => ['f.date_submitted', '>='], 'submittedBefore' => ['f.date_submitted', '<'],
                'modifiedSince' => ['f.modified', '>='], 'modifiedBefore' => ['f.modified', '<'],
                'managedSince' => ['f.date_managed', '>='], 'managedBefore' => ['f.date_managed', '<']];
        } elseif ($dataset === 'degreeSessions') {
            $dateFilters = ['startSince' => ['s.start_date', '>='], 'startBefore' => ['s.start_date', '<']];
        } elseif ($dataset === 'thesisDefenses') {
            $dateFilters = ['scheduledSince' => ['td.scheduled_at', '>='], 'scheduledBefore' => ['td.scheduled_at', '<'],
                'submittedSince' => ['td.submitted_at', '>='], 'submittedBefore' => ['td.submitted_at', '<']];
        }
        foreach ($dateFilters as $key => [$column, $operator]) {
            if (isset($args[$key])) {
                $conditions[] = "$column $operator :$key";
                $params[$key] = self::date($args[$key]);
                if ($dataset === 'degreeSessions') {
                    // Date-only column, especially SQLite where date strings compare lexically.
                    $params[$key] = substr($params[$key], 0, 10);
                }
                $types[$key] = 'string';
            }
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
        if ($batchKey !== null) {
            // The input key and every identifier are fixed by the schema. Windowing gives each
            // parent its own bounded ID page rather than applying a global LIMIT to the join.
            $partition = $filters[$batchKey];
            $order = $filters['id'];
            $sql = preg_replace('/ FROM /', ", $partition AS batch_parent, ROW_NUMBER() OVER (PARTITION BY $partition ORDER BY $order) AS batch_rank FROM ", $sql, 1);
            if ($conditions) {
                $sql .= ' WHERE ' . implode(' AND ', $conditions);
            }
            $result = $this->connection->execute(
                'SELECT * FROM (' . $sql . ') AS batch_rows WHERE batch_rank <= ' . ($limit + 1)
                . ' ORDER BY batch_parent, batch_rank LIMIT 501', $params, $types
            )->fetchAll('assoc');
            if (count($result) > 500) {
                throw new InvalidArgumentException('Batch exceeds the 500-row budget; use smaller pages.');
            }
            $pages = [];
            foreach ($batchIds as $id) {
                $pages[$id] = ['rows' => [], 'truncated' => false];
            }
            foreach ($result as $row) {
                $key = $row['batch_parent'];
                unset($row['batch_parent'], $row['batch_rank']);
                if (count($pages[$key]['rows']) < $limit) {
                    $pages[$key]['rows'][] = $row;
                } else {
                    $pages[$key]['truncated'] = true;
                }
            }
            return ['pages' => $pages];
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

    /** Admin view following the public schedule's name/public flag and room grouping. */
    private function schedule(string $day): array
    {
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $day)) {
            throw new InvalidArgumentException('Use YYYY-MM-DD.');
        }
        self::date($day);
        $timezone = new \DateTimeZone((string)\Cake\Core\Configure::read('Caps.timezone', 'UTC'));
        $rows = $this->connection->execute(
            "SELECT td.id, td.scheduled_at, td.venue, td.public, u.name, u.number, s.type FROM thesis_defenses td "
            . "JOIN degree_sessions s ON s.id=td.degree_session_id JOIN users u ON u.id=td.user_id "
            . "WHERE s.start_date=:day AND td.state='approved' AND td.scheduled_at IS NOT NULL AND td.venue IS NOT NULL "
            . 'ORDER BY td.scheduled_at,td.id LIMIT 501', ['day' => $day], ['day' => 'string']
        )->fetchAll('assoc');
        if (count($rows) > 500) {
            throw new InvalidArgumentException('Schedule exceeds the 500-event bound.');
        }
        $rooms = [];
        foreach ($rows as $row) {
            $scheduled = (new \DateTimeImmutable((string)$row['scheduled_at'], new \DateTimeZone('UTC')))->setTimezone($timezone);
            $room = trim((string)$row['venue']);
            if ($room === '' || $scheduled->format('Y-m-d') !== $day) {
                continue;
            }
            $public = in_array($row['public'], [true,1,'1','t','true'], true);
            $name = $public ? trim((string)$row['name']) : '';
            $rooms[$room][] = ['name' => $name !== '' ? $name : (string)$row['number'],
                'time' => $scheduled->format('H:i'), 'scheduledAt' => $scheduled->format(DATE_ATOM),
                'type' => $row['type'] === 'bachelor' ? 'LT' : 'LM'];
        }
        ksort($rooms, SORT_NATURAL | SORT_FLAG_CASE);
        return array_map(static fn ($room, $events) => ['room' => (string)$room, 'events' => $events], array_keys($rooms), $rooms);
    }

    private static function date(string $value): string
    {
        foreach (['!Y-m-d' => 'Y-m-d', '!Y-m-d\TH:i:s\Z' => 'Y-m-d\TH:i:s\Z'] as $format => $output) {
            $date = \DateTimeImmutable::createFromFormat($format, $value, new \DateTimeZone('UTC'));
            if ($date !== false && $date->format($output) === $value) {
                return $date->format('Y-m-d H:i:s');
            }
        }
        throw new InvalidArgumentException('Use YYYY-MM-DD or UTC YYYY-MM-DDTHH:MM:SSZ.');
    }

    /** Fetch submitted JSON or template snapshot only if explicitly selected. */
    private function formText(string $dataset, int $id): ?string
    {
        $row = $this->formTexts($dataset, [$id])['pages'][$id]['rows'][0] ?? null;
        if ($row === null) {
            return null;
        }
        if ($row['content'] === null) {
            throw new InvalidArgumentException(self::TEXT_UNAVAILABLE);
        }
        return $row['content'];
    }

    /** One single-row page per existing ID; null content marks an oversized or unavailable text. */
    private function formTexts(string $dataset, array $ids): array
    {
        if (count($ids) < 1 || count($ids) > 100) {
            throw new InvalidArgumentException('Invalid batch.');
        }
        $pages = [];
        $params = [];
        $types = [];
        foreach (array_values(array_unique($ids)) as $i => $id) {
            if (!is_int($id) || $id < 1) {
                throw new InvalidArgumentException('IDs must be positive.');
            }
            $pages[$id] = ['rows' => [], 'truncated' => false];
            $params["id$i"] = $id;
            $types["id$i"] = 'integer';
        }
        $expression = $dataset === 'formData'
            ? ($this->connection->getDriver() instanceof Mysql ? 'CAST(data AS CHAR)' : 'CAST(data AS TEXT)')
            : ($dataset === 'templateDefinition' ? 'text' : 'template_text');
        $table = $dataset === 'templateDefinition' ? 'form_templates' : 'forms';
        // Refuse rather than silently truncate JSON or a template. Avoid loading large values into PHP.
        $rows = $this->connection->execute(
            "SELECT id, CASE WHEN LENGTH($expression) <= 32768 THEN $expression ELSE NULL END AS content "
            . "FROM $table WHERE id IN (:" . implode(',:', array_keys($params)) . ')', $params, $types
        )->fetchAll('assoc');
        foreach ($rows as $row) {
            $content = $row['content'];
            $pages[(int)$row['id']]['rows'][] = [
                'content' => $content !== null && strlen($content) <= 32768 ? $content : null,
            ];
        }
        return ['pages' => $pages];
    }
}
