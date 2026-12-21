<?php
declare(strict_types=1);

namespace App\GraphQL;

use GraphQL\Error\UserError;
use GraphQL\GraphQL;
use GraphQL\Type\Definition\EnumType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\Rules\QueryDepth;
use InvalidArgumentException;

final class AnalyticsSchema
{
    /** Execute with a request-local, lazy analytics callback. */
    public static function execute(
        string $query,
        ?array $variables,
        ?string $operationName,
        callable $summarize
    ): array {
        $calls = 0;
        $state = new EnumType([
            'name' => 'ProposalState',
            'values' => ['DRAFT' => ['value' => 'draft'], 'SUBMITTED' => ['value' => 'submitted'],
                'APPROVED' => ['value' => 'approved'], 'REJECTED' => ['value' => 'rejected']],
        ]);
        $row = new ObjectType([
            'name' => 'StudyPlanStatistic',
            'fields' => [
                'degreeId' => self::field(Type::int(), 'degree_id'),
                'degreeName' => self::field(Type::string(), 'degree_name'),
                'academicYear' => self::field(Type::int(), 'academic_year'),
                'curriculumId' => self::field(Type::int(), 'curriculum_id'),
                'curriculumName' => self::field(Type::string(), 'curriculum_name'),
                'state' => ['type' => Type::nonNull($state)],
                'planCount' => self::field(Type::int(), 'plan_count'),
                'studentCount' => self::field(Type::int(), 'student_count'),
            ],
        ]);
        $result = new ObjectType([
            'name' => 'StudyPlanStatistics',
            'fields' => [
                'rows' => Type::nonNull(Type::listOf(Type::nonNull($row))),
                'truncated' => Type::nonNull(Type::boolean()),
            ],
        ]);
        $schema = new Schema(['query' => new ObjectType([
            'name' => 'Query',
            'fields' => [
                'apiVersion' => ['type' => Type::nonNull(Type::string()), 'resolve' => fn () => '1'],
                'studyPlanStatistics' => [
                    'description' => 'Current states by degree cohort and curriculum; groups below five distinct students are omitted. Student counts are not additive.',
                    'type' => $result,
                    'args' => [
                        'academicYear' => Type::int(),
                        'degreeId' => Type::int(),
                        'state' => $state,
                        'limit' => ['type' => Type::int(), 'defaultValue' => 50],
                    ],
                    'resolve' => static function ($root, array $args) use ($summarize, &$calls): array {
                        if (++$calls > 1) {
                            throw new UserError('Only one studyPlanStatistics selection is allowed per request.');
                        }
                        try {
                            return $summarize(
                                $args['academicYear'] ?? null,
                                $args['degreeId'] ?? null,
                                $args['state'] ?? null,
                                $args['limit'] ?? 50
                            );
                        } catch (InvalidArgumentException $exception) {
                            throw new UserError($exception->getMessage());
                        }
                    },
                ],
            ],
        ])]);
        $rules = DocumentValidator::allRules();
        $rules[QueryDepth::class] = new QueryDepth(15);

        return GraphQL::executeQuery(
            $schema, $query, null, null, $variables, $operationName, null, $rules,
            ['recursionLimit' => 64, 'maxTokens' => 2500, 'maxQueryComplexity' => 500]
        )->toArray();
    }

    private static function field(Type $type, string $key): array
    {
        return ['type' => Type::nonNull($type), 'resolve' => static fn (array $row) => $row[$key]];
    }
}
