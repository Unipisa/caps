<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Analytics;

use App\Service\Analytics\StudyPlanStatistics;
use Cake\Database\Connection;
use Cake\Database\Driver\Sqlite;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class StudyPlanStatisticsTest extends TestCase
{
    private Connection $connection;
    private StudyPlanStatistics $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = new Connection([
            'driver' => Sqlite::class,
            'database' => ':memory:',
        ]);
        $this->connection->execute('CREATE TABLE degrees (id INTEGER, name TEXT, academic_year INTEGER)');
        $this->connection->execute('CREATE TABLE curricula (id INTEGER, name TEXT, degree_id INTEGER)');
        $this->connection->execute('CREATE TABLE proposals (id INTEGER, user_id INTEGER, curriculum_id INTEGER, state TEXT)');
        $this->connection->execute("INSERT INTO degrees VALUES (1, 'Mathematics', 2025), (2, 'Physics', 2024)");
        $this->connection->execute("INSERT INTO curricula VALUES (1, 'Pure', 1), (2, 'Small', 1), (3, 'General', 2)");
        $this->connection->execute(
            "INSERT INTO proposals VALUES (1, 1, 1, 'approved'), (2, 1, 1, 'approved'), "
            . "(3, 2, 1, 'approved'), (4, 3, 1, 'approved'), (5, 4, 1, 'approved'), (6, 5, 1, 'approved'), "
            . "(7, 1, 2, 'draft'), (8, 2, 2, 'draft'), "
            . "(9, 1, 3, 'submitted'), (10, 2, 3, 'submitted'), (11, 3, 3, 'submitted'), "
            . "(12, 4, 3, 'submitted'), (13, 5, 3, 'submitted')"
        );
        $this->service = new StudyPlanStatistics($this->connection);
    }

    protected function tearDown(): void
    {
        $this->connection->getDriver()->disconnect();
        parent::tearDown();
    }

    public function testDistinctCountsAndSuppression(): void
    {
        $result = $this->service->summarize(2025, 1, 'approved');
        self::assertCount(1, $result['rows']);
        self::assertSame(6, $result['rows'][0]['plan_count']);
        self::assertSame(5, $result['rows'][0]['student_count']);
        self::assertArrayNotHasKey('user_id', $result['rows'][0]);
        self::assertFalse($result['truncated']);
        self::assertSame([], $this->service->summarize(2025, 1, 'draft')['rows']);
    }

    public function testFiltersAndBoundedResults(): void
    {
        self::assertCount(2, $this->service->summarize()['rows']);
        self::assertCount(1, $this->service->summarize(2024)['rows']);
        $result = $this->service->summarize(limit: 1);
        self::assertTrue($result['truncated']);
        self::assertSame(2025, $result['rows'][0]['academic_year']);
    }

    public function testInvalidStateRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->summarize(state: "' OR 1=1 --");
    }

    public function testInvalidLimitRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service->summarize(limit: 101);
    }
}
