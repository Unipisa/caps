<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Analytics;

use App\GraphQL\AnalyticsExecutor;
use Cake\Database\Connection;
use Cake\Database\Driver\Sqlite;
use Migrations\Db\Adapter\SqliteAdapter;
use PHPUnit\Framework\TestCase;

final class ChangeFeedMigrationTest extends TestCase
{
    private Connection $db;
    private SqliteAdapter $adapter;

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__, 4) . '/config/Migrations/20261223120000_CreateCapsChangeFeed.php';
        require_once dirname(__DIR__, 4) . '/config/Migrations/20261223140000_RemoveCapsChangeFeed.php';
        $this->db = new Connection(['driver' => Sqlite::class, 'database' => ':memory:']);
        $this->db->execute('CREATE TABLE proposals (id INTEGER PRIMARY KEY, state TEXT)');
        $this->db->execute("INSERT INTO proposals VALUES (1,'approved')");
        $this->adapter = new SqliteAdapter(['adapter' => 'sqlite', 'connection' => $this->db]);
    }

    protected function tearDown(): void
    {
        $this->db->getDriver()->disconnect();
        parent::tearDown();
    }

    private function migrate(): void
    {
        (new \CreateCapsChangeFeed(20261223120000))->setAdapter($this->adapter)->up();
        (new \RemoveCapsChangeFeed(20261223140000))->setAdapter($this->adapter)->up();
    }

    private function assertClean(): void
    {
        self::assertFalse($this->adapter->hasTable('caps_change_sequence'));
        self::assertFalse($this->adapter->hasTable('caps_change_events'));
        self::assertSame('approved', $this->db->execute('SELECT state FROM proposals WHERE id = 1')->fetch('assoc')['state']);
    }

    public function testFreshInstallationDoesNotCreateFeed(): void
    {
        $this->migrate();
        $this->assertClean();
    }

    public function testPartialMigrationDoesNotRequireDroppingTablesManually(): void
    {
        $this->db->execute('CREATE TABLE caps_change_sequence (id INTEGER PRIMARY KEY, revision INTEGER, epoch TEXT)');
        $this->migrate();
        $this->assertClean();
        $this->migrate();
        $this->assertClean();
    }

    public function testInstalledTriggersRemovedBeforeTablesWithoutAffectingOtherTriggers(): void
    {
        $this->db->execute('CREATE TABLE caps_change_sequence (id INTEGER PRIMARY KEY, revision INTEGER)');
        $this->db->execute('CREATE TABLE caps_change_events (revision INTEGER PRIMARY KEY)');
        $this->db->execute('CREATE TRIGGER caps_ch_proposals_insert AFTER INSERT ON proposals BEGIN INSERT INTO caps_change_events VALUES(NEW.id); END');
        $this->db->execute('CREATE TRIGGER caps_ch_proposals_update_old AFTER UPDATE ON proposals BEGIN INSERT INTO caps_change_events VALUES(NEW.id); END');
        $this->db->execute('CREATE TRIGGER unrelated_proposal_trigger AFTER INSERT ON proposals BEGIN SELECT 1; END');
        $this->migrate();
        $this->assertClean();
        $this->db->execute("INSERT INTO proposals VALUES (2,'draft')");
        $this->db->execute("UPDATE proposals SET state='submitted' WHERE id=2");
        $triggers = $this->db->execute("SELECT name FROM sqlite_master WHERE type='trigger'")->fetchAll('assoc');
        self::assertSame(['unrelated_proposal_trigger'], array_column($triggers, 'name'));
    }

    public function testFeedQueriesNotExposedEvenWhenRecordAccessIsEnabled(): void
    {
        $previous = getenv('CAPS_ANALYTICS_RECORDS_ENABLED');
        try {
            putenv('CAPS_ANALYTICS_RECORDS_ENABLED=true');
            $result = AnalyticsExecutor::execute('{ __type(name:"Query") { fields { name } } }');
            self::assertArrayNotHasKey('errors', $result);
            $names = array_column($result['data']['__type']['fields'], 'name');
            self::assertContains('proposals', $names);
            self::assertContains('documents', $names);
            foreach (['changeWatermark', 'proposalChanges', 'referenceChanges'] as $field) {
                self::assertNotContains($field, $names);
            }
        } finally {
            putenv($previous === false ? 'CAPS_ANALYTICS_RECORDS_ENABLED' : 'CAPS_ANALYTICS_RECORDS_ENABLED=' . $previous);
        }
    }
}
