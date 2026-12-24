<?php
declare(strict_types=1);

namespace App\GraphQL;

use GraphQL\Deferred;
use GraphQL\Type\Definition\ResolveInfo;

/** Request-local, per-selection batched relation resolver. */
final class RecordBatch
{
    /** Largest number of IDs accepted by one RecordQueries batch. */
    private const MAX_IDS = 100;

    private array $pending = [];
    private array $results = [];

    public function __construct(private readonly \Closure $read)
    {
    }

    public function load(string $dataset, string $key, int $id, array $args, ResolveInfo $info, bool $single): Deferred
    {
        $path = array_values(array_filter($info->path, 'is_string'));
        $group = json_encode([$path, $dataset, $key, $args, $single], JSON_THROW_ON_ERROR);
        // Deferreds from a later wave may have a new set of parent IDs.
        if (isset($this->results[$group]) && !array_key_exists($id, $this->results[$group])) {
            $group .= ':' . $id;
        }
        $this->pending[$group][$id] = $id;
        return new Deferred(function () use ($group, $dataset, $key, $id, $args, $single) {
            if (!isset($this->results[$group])) {
                $ids = array_values($this->pending[$group]);
                if (count($ids) === 1) {
                    $this->results[$group] = [$id => ($this->read)($dataset, [$key => $id] + $args)];
                } else {
                    $pages = [];
                    foreach (array_chunk($ids, self::MAX_IDS) as $chunk) {
                        $pages += ($this->read)('batch', [
                            'dataset' => $dataset, 'key' => $key, 'ids' => $chunk, 'filters' => $args,
                        ])['pages'];
                    }
                    $this->results[$group] = $single
                        ? array_map(static fn ($page) => $page['rows'][0] ?? null, $pages)
                        : $pages;
                }
            }
            return $this->results[$group][$id];
        });
    }
}
