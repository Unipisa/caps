<?php
declare(strict_types=1);

namespace App\Test\TestCase\GraphQL;

use App\GraphQL\AnalyticsSchema;
use PHPUnit\Framework\TestCase;

final class AnalyticsSchemaTest extends TestCase
{
    public function testVariableAndEnumMapping(): void
    {
        $result = AnalyticsSchema::execute(
            'query Example($year: Int) { studyPlanStatistics(academicYear: $year, state: APPROVED) { rows { degreeId state planCount studentCount } truncated } }',
            ['year' => 2025],
            'Example',
            static function ($year, $degree, $state, $limit): array {
                self::assertSame(2025, $year);
                self::assertNull($degree);
                self::assertSame('approved', $state);
                self::assertSame(50, $limit);
                return ['rows' => [['degree_id' => 1, 'state' => 'approved', 'plan_count' => 6, 'student_count' => 5]], 'truncated' => false];
            }
        );
        self::assertSame([
            'data' => ['studyPlanStatistics' => ['rows' => [
                ['degreeId' => 1, 'state' => 'APPROVED', 'planCount' => 6, 'studentCount' => 5],
            ], 'truncated' => false]],
        ], $result);
    }

    public function testCatalogueAndPopularityFields(): void
    {
        $result = AnalyticsSchema::execute(
            '{ degrees(academicYear: 2025, limit: 1) { rows { id name academicYear } truncated } }',
            null, null, static fn () => [],
            ['degrees' => static function (array $args): array {
                self::assertSame(2025, $args['academicYear']);
                self::assertSame(1, $args['limit']);
                return ['rows' => [['id' => 1, 'name' => 'Mathematics', 'academic_year' => 2025]], 'truncated' => true];
            }]
        );
        self::assertSame(['data' => ['degrees' => ['rows' => [
            ['id' => 1, 'name' => 'Mathematics', 'academicYear' => 2025],
        ], 'truncated' => true]]], $result);

        $result = AnalyticsSchema::execute(
            'query Test($year: Int!) { coursePopularity(academicYear: $year) { rows { code credits planCount studentCount } truncated } }',
            ['year' => 2025], 'Test', static fn () => [],
            ['coursePopularity' => static function (array $args): array {
                self::assertSame(2025, $args['academicYear']);
                self::assertSame('approved', $args['state']);
                self::assertSame(20, $args['limit']);
                return ['rows' => [['code' => 'MAT1', 'credits' => 6, 'plan_count' => 6, 'student_count' => 5]], 'truncated' => false];
            }]
        );
        self::assertSame(['data' => ['coursePopularity' => ['rows' => [
            ['code' => 'MAT1', 'credits' => 6, 'planCount' => 6, 'studentCount' => 5],
        ], 'truncated' => false]]], $result);
    }

    public function testDifferentDatasetsCannotBypassBudget(): void
    {
        $calls = 0;
        $fetch = static function () use (&$calls): array {
            $calls++;
            return ['rows' => [], 'truncated' => false];
        };
        $result = AnalyticsSchema::execute(
            '{ degrees { truncated } courses { truncated } }',
            null, null, static fn () => [],
            ['degrees' => $fetch, 'courses' => $fetch]
        );
        self::assertSame(1, $calls);
        self::assertArrayHasKey('errors', $result);
    }

    public function testNoMutationOrPrivateFields(): void
    {
        $result = AnalyticsSchema::execute('{ __schema { mutationType { name } } }', null, null, static fn () => []);
        self::assertNull($result['data']['__schema']['mutationType']);
        $result = AnalyticsSchema::execute('{ studyPlanStatistics { rows { userId } } }', null, null, static fn () => []);
        self::assertArrayHasKey('errors', $result);
    }

    public function testAliasesCannotRunMultipleQueries(): void
    {
        $calls = 0;
        $result = AnalyticsSchema::execute(
            '{ a: studyPlanStatistics { truncated } b: studyPlanStatistics { truncated } }',
            null, null,
            static function () use (&$calls): array {
                $calls++;
                return ['rows' => [], 'truncated' => false];
            }
        );
        self::assertSame(1, $calls);
        self::assertArrayHasKey('errors', $result);
    }
}
