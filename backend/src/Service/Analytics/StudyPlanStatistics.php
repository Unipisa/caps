<?php
declare(strict_types=1);

namespace App\Service\Analytics;

use Cake\Database\Connection;
use InvalidArgumentException;

/**
 * Internal query service. No endpoint or user authorization is provided here.
 * Callers must enforce the analytics policy before invoking this service.
 */
final class StudyPlanStatistics
{
    private const STATES = ['draft', 'submitted', 'approved', 'rejected'];
    private const MIN_STUDENTS = 5;
    private const MAX_ROWS = 100;

    public function __construct(private readonly Connection $connection)
    {
    }

    public static function fromConfiguration(): self
    {
        return new self(AnalyticsConnection::connect());
    }

    /**
     * Report current proposal states for degree cohorts, not submission years.
     * A student may appear in multiple rows, so student counts are not additive.
     * Suppress groups below five distinct students. This is a minimum guard,
     * not a complete statistical disclosure control.
     *
     * @return array{rows: list<array<string, mixed>>, truncated: bool}
     */
    public function summarize(
        ?int $academicYear = null,
        ?int $degreeId = null,
        ?string $state = null,
        int $limit = 50
    ): array {
        if ($academicYear !== null && ($academicYear < 1900 || $academicYear > 9999)) {
            throw new InvalidArgumentException('Invalid academic year.');
        }
        if ($degreeId !== null && $degreeId < 1) {
            throw new InvalidArgumentException('Invalid degree ID.');
        }
        if ($state !== null && !in_array($state, self::STATES, true)) {
            throw new InvalidArgumentException('Invalid proposal state.');
        }
        if ($limit < 1 || $limit > self::MAX_ROWS) {
            throw new InvalidArgumentException('Limit must be between 1 and 100.');
        }

        $conditions = [];
        $params = [];
        $types = [];
        if ($academicYear !== null) {
            $conditions[] = 'd.academic_year = :academic_year';
            $params['academic_year'] = $academicYear;
            $types['academic_year'] = 'integer';
        }
        if ($degreeId !== null) {
            $conditions[] = 'd.id = :degree_id';
            $params['degree_id'] = $degreeId;
            $types['degree_id'] = 'integer';
        }
        if ($state !== null) {
            $conditions[] = 'p.state = :state';
            $params['state'] = $state;
            $types['state'] = 'string';
        }

        $sql = 'SELECT d.id AS degree_id, d.name AS degree_name, d.academic_year, '
            . 'c.id AS curriculum_id, c.name AS curriculum_name, p.state, '
            . 'COUNT(*) AS plan_count, COUNT(DISTINCT p.user_id) AS student_count '
            . 'FROM proposals p '
            . 'INNER JOIN curricula c ON p.curriculum_id = c.id '
            . 'INNER JOIN degrees d ON c.degree_id = d.id ';
        if ($conditions !== []) {
            $sql .= 'WHERE ' . implode(' AND ', $conditions) . ' ';
        }
        $sql .= 'GROUP BY d.id, d.name, d.academic_year, c.id, c.name, p.state '
            . 'HAVING COUNT(DISTINCT p.user_id) >= ' . self::MIN_STUDENTS . ' '
            . 'ORDER BY d.academic_year DESC, d.id, c.id, p.state '
            . 'LIMIT ' . ($limit + 1);

        $rows = $this->connection->execute($sql, $params, $types)->fetchAll('assoc');
        $truncated = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        foreach ($rows as &$row) {
            foreach (['degree_id', 'academic_year', 'curriculum_id', 'plan_count', 'student_count'] as $field) {
                $row[$field] = (int)$row[$field];
            }
        }
        unset($row);

        return ['rows' => $rows, 'truncated' => $truncated];
    }
}
