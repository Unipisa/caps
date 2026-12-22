<?php
declare(strict_types=1);

namespace App\Service\Analytics;

use Cake\Database\Connection;
use InvalidArgumentException;

/** Fixed read-only catalogue and aggregate queries; no student-level records. */
final class AnalyticsQueries
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public static function fromConfiguration(): self
    {
        return new self(AnalyticsConnection::connect());
    }

    public function degrees(?int $academicYear = null, ?int $afterId = null, int $limit = 50): array
    {
        self::validateYear($academicYear);
        self::validateId($afterId);
        return $this->page(
            'SELECT d.id, d.name, d.academic_year FROM degrees d',
            ['d.academic_year' => $academicYear], 'd.id', $afterId, ' ORDER BY d.id',
            $limit, ['id', 'academic_year']
        );
    }

    public function curricula(?int $academicYear = null, ?int $degreeId = null, ?int $afterId = null, int $limit = 50): array
    {
        self::validateYear($academicYear);
        self::validateId($degreeId);
        self::validateId($afterId);
        return $this->page(
            'SELECT c.id, c.name, d.id AS degree_id, d.name AS degree_name, d.academic_year '
            . 'FROM curricula c INNER JOIN degrees d ON c.degree_id = d.id',
            ['d.academic_year' => $academicYear, 'd.id' => $degreeId], 'c.id', $afterId,
            ' ORDER BY c.id', $limit, ['id', 'degree_id', 'academic_year']
        );
    }

    public function courses(?string $search = null, ?string $sector = null, ?int $afterId = null, int $limit = 50): array
    {
        self::validateId($afterId);
        if ($search !== null && (trim($search) === '' || strlen($search) > 100)) {
            throw new InvalidArgumentException('Search must contain 1 to 100 bytes.');
        }
        if ($sector !== null && (trim($sector) === '' || strlen($sector) > 15)) {
            throw new InvalidArgumentException('Invalid course sector.');
        }
        return $this->page(
            'SELECT e.id, e.code, e.name, e.sector, e.credits FROM exams e',
            ['e.sector' => $sector], 'e.id', $afterId, ' ORDER BY e.id',
            $limit, ['id', 'credits'], $search
        );
    }

    public function coursePopularity(
        int $academicYear,
        ?int $degreeId = null,
        ?int $curriculumId = null,
        string $state = 'approved',
        int $limit = 20
    ): array {
        self::validateYear($academicYear);
        self::validateId($degreeId);
        self::validateId($curriculumId);
        if (!in_array($state, ['draft', 'submitted', 'approved', 'rejected'], true)) {
            throw new InvalidArgumentException('Invalid proposal state.');
        }
        return $this->page(
            'SELECT e.id, e.code, e.name, e.sector, e.credits, '
            . 'COUNT(DISTINCT p.id) AS plan_count, COUNT(DISTINCT p.user_id) AS student_count '
            . 'FROM chosen_exams ce INNER JOIN exams e ON ce.exam_id = e.id '
            . 'INNER JOIN proposals p ON ce.proposal_id = p.id '
            . 'INNER JOIN curricula c ON p.curriculum_id = c.id '
            . 'INNER JOIN degrees d ON c.degree_id = d.id',
            ['d.academic_year' => $academicYear, 'd.id' => $degreeId, 'c.id' => $curriculumId, 'p.state' => $state],
            null, null,
            ' GROUP BY e.id, e.code, e.name, e.sector, e.credits'
            . ' HAVING COUNT(DISTINCT p.user_id) >= 5'
            . ' ORDER BY student_count DESC, plan_count DESC, e.id',
            $limit, ['id', 'credits', 'plan_count', 'student_count']
        );
    }

    private static function validateYear(?int $year): void
    {
        if ($year !== null && ($year < 1900 || $year > 9999)) {
            throw new InvalidArgumentException('Invalid academic year.');
        }
    }

    private static function validateId(?int $id): void
    {
        if ($id !== null && $id < 1) {
            throw new InvalidArgumentException('IDs must be positive.');
        }
    }

    /** All SQL fragments and filter column names are static; only values are externally supplied. */
    private function page(
        string $sql, array $filters, ?string $cursorColumn, ?int $cursor, string $suffix,
        int $limit, array $integerFields, ?string $search = null
    ): array {
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('Limit must be between 1 and 100.');
        }
        $conditions = [];
        $params = [];
        $types = [];
        foreach ($filters as $column => $value) {
            if ($value !== null) {
                $key = 'v' . count($params);
                $conditions[] = $column . ' = :' . $key;
                $params[$key] = $value;
                $types[$key] = is_int($value) ? 'integer' : 'string';
            }
        }
        if ($cursorColumn !== null && $cursor !== null) {
            $conditions[] = $cursorColumn . ' > :cursor';
            $params['cursor'] = $cursor;
            $types['cursor'] = 'integer';
        }
        if ($search !== null) {
            $pattern = '%' . strtr(mb_strtolower(trim($search)), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $conditions[] = "(LOWER(e.name) LIKE :name_search ESCAPE '!' OR LOWER(e.code) LIKE :code_search ESCAPE '!')";
            $params['name_search'] = $pattern;
            $params['code_search'] = $pattern;
            $types['name_search'] = 'string';
            $types['code_search'] = 'string';
        }
        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $rows = $this->connection->execute($sql . $suffix . ' LIMIT ' . ($limit + 1), $params, $types)
            ->fetchAll('assoc');
        $truncated = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        foreach ($rows as &$row) {
            foreach ($integerFields as $field) {
                $row[$field] = (int)$row[$field];
            }
        }
        unset($row);
        return ['rows' => $rows, 'truncated' => $truncated];
    }
}
