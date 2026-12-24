<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Analytics;

use App\Service\Analytics\AnalyticsQueries;
use Cake\Database\Connection;
use Cake\Database\Driver\Sqlite;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AnalyticsQueriesTest extends TestCase
{
    private Connection $connection;
    private AnalyticsQueries $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = new Connection(['driver' => Sqlite::class, 'database' => ':memory:']);
        $this->connection->execute('CREATE TABLE degrees (id INTEGER, name TEXT, academic_year INTEGER)');
        $this->connection->execute('CREATE TABLE curricula (id INTEGER, name TEXT, degree_id INTEGER)');
        $this->connection->execute('CREATE TABLE proposals (id INTEGER, user_id INTEGER, curriculum_id INTEGER, state TEXT)');
        $this->connection->execute('CREATE TABLE exams (id INTEGER, code TEXT, name TEXT, sector TEXT, credits INTEGER)');
        $this->connection->execute('CREATE TABLE chosen_exams (exam_id INTEGER, proposal_id INTEGER)');
        $this->connection->execute("INSERT INTO degrees VALUES (1, 'Mathematics', 2025), (2, 'Physics', 2024)");
        $this->connection->execute("INSERT INTO curricula VALUES (1, 'Pure', 1), (2, 'Applied', 1), (3, 'General', 2)");
        $this->connection->execute(
            "INSERT INTO exams VALUES (1, 'MAT1', 'Algebra', 'MAT/02', 6), "
            . "(2, 'MAT2', 'Analysis', 'MAT/05', 9), (3, 'MAT3', '100% literal', 'MAT/02', 3)"
        );
        $this->connection->execute(
            "INSERT INTO proposals VALUES (1,1,1,'approved'),(2,1,1,'approved'),(3,2,1,'approved'),"
            . "(4,3,1,'approved'),(5,4,1,'approved'),(6,5,1,'approved'),(7,6,1,'submitted'),"
            . "(8,7,3,'approved'),(9,8,2,'approved')"
        );
        $this->connection->execute(
            'INSERT INTO chosen_exams VALUES (1,1),(1,1),(1,2),(1,3),(1,4),(1,5),(1,6),(1,7),(1,8),(1,9),'
            . '(2,1),(2,2),(2,3),(2,4),(3,1)'
        );
        $this->service = new AnalyticsQueries($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->getDriver()->disconnect();
        parent::tearDown();
    }

    public function testCatalogueFiltersAndCursor(): void
    {
        $first = $this->service->degrees(limit: 1);
        self::assertTrue($first['truncated']);
        self::assertSame(['id' => 1, 'name' => 'Mathematics', 'academic_year' => 2025], $first['rows'][0]);
        $next = $this->service->degrees(afterId: 1);
        self::assertSame(2, $next['rows'][0]['id']);
        self::assertFalse($next['truncated']);
        self::assertCount(1, $this->service->degrees(2025)['rows']);
        self::assertSame([1, 2], array_column($this->service->curricula(2025, 1)['rows'], 'id'));
        self::assertSame([], $this->service->curricula(2024, 1)['rows']);
    }

    public function testCourseSearchTreatsWildcardsLiterally(): void
    {
        self::assertSame([1], array_column($this->service->courses('ALGE')['rows'], 'id'));
        self::assertSame([2], array_column($this->service->courses('mat2')['rows'], 'id'));
        self::assertSame([3], array_column($this->service->courses('%')['rows'], 'id'));
        self::assertSame([1, 3], array_column($this->service->courses(sector: 'MAT/02')['rows'], 'id'));
        self::assertSame([], $this->service->courses("' OR 1=1 --")['rows']);
    }

    public function testCoursePopularityCountsDistinctPlansAndStudents(): void
    {
        $result = $this->service->coursePopularity(2025, 1, 1);
        self::assertCount(1, $result['rows']);
        self::assertSame(1, $result['rows'][0]['id']);
        self::assertSame(6, $result['rows'][0]['plan_count']);
        self::assertSame(5, $result['rows'][0]['student_count']);
        self::assertArrayNotHasKey('user_id', $result['rows'][0]);
        self::assertFalse($result['truncated']);
        self::assertSame(6, $this->service->coursePopularity(2025, 1)['rows'][0]['student_count']);
        self::assertSame([], $this->service->coursePopularity(2024)['rows']);
        self::assertSame([], $this->service->coursePopularity(2025, state: 'submitted')['rows']);
    }

    public function testInvalidLimitDenied(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->courses(limit: 101);
    }
}
