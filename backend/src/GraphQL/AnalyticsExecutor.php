<?php
declare(strict_types=1);

namespace App\GraphQL;

use App\Service\Analytics\AnalyticsQueries;
use App\Service\Analytics\RecordQueries;
use App\Service\Analytics\StudyPlanStatistics;

final class AnalyticsExecutor
{
    public static function execute(string $query, ?array $variables = null, ?string $operationName = null): array
    {
        return AnalyticsSchema::execute(
                $query,
                $variables,
                $operationName,
                static fn ($year, $degree, $state, $limit) => StudyPlanStatistics::fromConfiguration()
                    ->summarize($year, $degree, $state, $limit),
                [
                    'degrees' => static fn (array $a) => AnalyticsQueries::fromConfiguration()
                        ->degrees($a['academicYear'] ?? null, $a['afterId'] ?? null, $a['limit']),
                    'curricula' => static fn (array $a) => AnalyticsQueries::fromConfiguration()
                        ->curricula($a['academicYear'] ?? null, $a['degreeId'] ?? null, $a['afterId'] ?? null, $a['limit']),
                    'courses' => static fn (array $a) => AnalyticsQueries::fromConfiguration()
                        ->courses($a['search'] ?? null, $a['sector'] ?? null, $a['afterId'] ?? null, $a['limit']),
                    'coursePopularity' => static fn (array $a) => AnalyticsQueries::fromConfiguration()
                        ->coursePopularity($a['academicYear'], $a['degreeId'] ?? null, $a['curriculumId'] ?? null, $a['state'], $a['limit']),
                ],
                RecordQueries::enabled() ? static fn (string $dataset, array $args)
                    => RecordQueries::fromConfiguration()->fetch($dataset, $args) : null
            );
    }
}
