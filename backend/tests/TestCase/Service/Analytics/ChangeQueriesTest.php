<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Analytics;

use App\Service\Analytics\ChangeQueries;
use App\Service\Analytics\ChangeTracking;
use Cake\Database\Connection;
use Cake\Database\Driver\Sqlite;
use PHPUnit\Framework\TestCase;

final class ChangeQueriesTest extends TestCase
{
    public function testReplayingChildChangesAndDeletesWithWatermarks(): void
    {
        $db = new Connection(['driver' => Sqlite::class, 'database' => ':memory:']);
        foreach ([
            'CREATE TABLE caps_change_sequence (id INTEGER PRIMARY KEY, revision INTEGER, epoch TEXT)',
            'CREATE TABLE caps_change_events (revision INTEGER PRIMARY KEY, resource TEXT, entity_id INTEGER, operation TEXT, category TEXT, changed_at TEXT)',
            "INSERT INTO caps_change_sequence VALUES (1,0,'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa')",
            'CREATE TABLE proposals (id INTEGER PRIMARY KEY, state TEXT)',
            'CREATE TABLE attachments (id INTEGER PRIMARY KEY, proposal_id INTEGER, comment TEXT)',
            'CREATE TABLE proposal_auths (id INTEGER PRIMARY KEY, proposal_id INTEGER, email TEXT, secret TEXT)',
            'CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)',
            "INSERT INTO proposals VALUES (1,'draft'),(2,'draft')",
        ] as $sql) {
            $db->execute($sql);
        }
        ChangeTracking::install('sqlite', fn ($sql) => $db->execute($sql),
            array_intersect_key(ChangeTracking::SOURCES, array_flip(['proposals','attachments','proposal_auths','users'])));
        $feed = new ChangeQueries($db);
        $initial = $feed->fetch('changeWatermark', []);
        $db->execute("INSERT INTO attachments VALUES (1,1,'review')");
        $db->execute("UPDATE attachments SET comment='new comment' WHERE id=1");
        $db->execute("INSERT INTO proposal_auths VALUES (1,1,'x@example.org','secret')");
        $db->execute('UPDATE attachments SET proposal_id=2 WHERE id=1');
        $db->execute('DELETE FROM attachments WHERE id=1');
        $db->execute('DELETE FROM proposal_auths WHERE id=1');
        $db->execute("INSERT INTO users VALUES (1,'updated user')");
        $db->execute('DELETE FROM proposals WHERE id=2');
        $db->begin();
        $db->execute("UPDATE proposals SET state='approved' WHERE id=1");
        $db->rollback();
        $watermark = $feed->fetch('changeWatermark', []);
        $db->execute("UPDATE proposals SET state='submitted' WHERE id=1");
        $cursor = $initial;
        $events = [];
        do {
            $page = $feed->fetch('proposalChanges', ['after' => $cursor, 'until' => $watermark, 'limit' => 2]);
            array_push($events, ...$page['rows']);
            $cursor = $page['nextCursor'];
        } while ($page['hasMore']);
        self::assertSame($watermark, $cursor);
        self::assertSame(['ATTACHMENTS','ATTACHMENTS','OPINION_REQUESTS','ATTACHMENTS','ATTACHMENTS','ATTACHMENTS','OPINION_REQUESTS','PROPOSAL'], array_column($events,'category'));
        self::assertSame('DELETE', end($events)['operation']);
        self::assertSame(2, (int)end($events)['entity_id']);
        self::assertStringNotContainsString('secret', json_encode($events));
        self::assertCount(1, $feed->fetch('proposalChanges', ['after' => $watermark])['rows']);
        self::assertSame('user', $feed->fetch('referenceChanges', ['after' => $initial])['rows'][0]['resource']);
        $this->expectException(\InvalidArgumentException::class);
        $feed->fetch('proposalChanges', ['after' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb:0']);
    }
}
