<?php
declare(strict_types=1);

namespace App\Service\Analytics;

use Cake\Database\Connection;
use InvalidArgumentException;

final class ChangeQueries
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function fetch(string $dataset, array $args): mixed
    {
        $head = $this->connection->execute('SELECT revision, epoch FROM caps_change_sequence WHERE id = 1')->fetch('assoc');
        if (!$head) {
            throw new InvalidArgumentException('Change tracking is unavailable.');
        }
        $epoch = (string)$head['epoch'];
        $headRevision = (int)$head['revision'];
        $headCursor = $epoch . ':' . $headRevision;
        if ($dataset === 'changeWatermark') {
            return $headCursor;
        }
        $after = $this->revision($args['after'] ?? null, $epoch, 0);
        $until = $this->revision($args['until'] ?? null, $epoch, $headRevision);
        $limit = $args['limit'] ?? 100;
        if ($after > $until || $until > $headRevision || $limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('Invalid change cursor or limit.');
        }
        $condition = $dataset === 'proposalChanges' ? "resource = 'proposal'" : "resource <> 'proposal'";
        $events = $this->connection->execute(
            "SELECT revision, resource, entity_id, operation, category, changed_at FROM caps_change_events WHERE $condition "
            . 'AND revision > :after AND revision <= :until ORDER BY revision LIMIT ' . ($limit + 1),
            ['after' => $after, 'until' => $until], ['after' => 'biginteger', 'until' => 'biginteger']
        )->fetchAll('assoc');
        $more = count($events) > $limit;
        $events = array_slice($events, 0, $limit);
        $next = $more ? (int)$events[count($events) - 1]['revision'] : $until;
        return ['rows' => $events, 'hasMore' => $more, 'nextCursor' => $epoch . ':' . $next, 'watermark' => $epoch . ':' . $until];
    }

    private function revision(?string $cursor, string $epoch, int $default): int
    {
        if ($cursor === null) {
            return $default;
        }
        if (!preg_match('/\A([a-f0-9]{32}):(0|[1-9][0-9]{0,18})\z/D', $cursor, $parts)
            || $parts[1] !== $epoch || (string)(int)$parts[2] !== $parts[2]) {
            throw new InvalidArgumentException('Invalid or obsolete sync cursor. Take a new full snapshot.');
        }
        return (int)$parts[2];
    }
}
