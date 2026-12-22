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
        callable $summarize,
        array $datasets = [],
        ?callable $records = null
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
                            throw new UserError('Only one database-backed selection is allowed per request.');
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
                ...self::additionalFields($state, $datasets, $calls),
                ...($records === null ? [] : RecordSchema::fields($state, $records, $calls)),
            ],
        ])]);
        $rules = DocumentValidator::allRules();
        $rules[QueryDepth::class] = new QueryDepth(15);

        return GraphQL::executeQuery(
            $schema, $query, null, null, $variables, $operationName, null, $rules,
            ['recursionLimit' => 64, 'maxTokens' => 2500, 'maxQueryComplexity' => 500]
        )->toArray();
    }

    private static function additionalFields(EnumType $state, array $datasets, int &$calls): array
    {
        $cursor = ['afterId' => Type::int(), 'limit' => ['type' => Type::nonNull(Type::int()), 'defaultValue' => 50]];
        $year = ['academicYear' => Type::int()];
        $degreeFields = [
            'id' => self::field(Type::int(), 'id'),
            'name' => self::field(Type::string(), 'name'),
            'academicYear' => self::field(Type::int(), 'academic_year'),
        ];
        $courseFields = [
            'id' => self::field(Type::int(), 'id'),
            'code' => self::field(Type::string(), 'code'),
            'name' => self::field(Type::string(), 'name'),
            'sector' => self::field(Type::string(), 'sector'),
            'credits' => self::field(Type::int(), 'credits'),
        ];
        $specifications = [
            'degrees' => ['Degree', 'Degree programmes and cohorts ordered by ID.', $degreeFields, $year + $cursor],
            'curricula' => [
                'Curriculum', 'Curricula and their degree cohorts ordered by ID.',
                $degreeFields + [
                    'degreeId' => self::field(Type::int(), 'degree_id'),
                    'degreeName' => self::field(Type::string(), 'degree_name'),
                ], $year + ['degreeId' => Type::int()] + $cursor,
            ],
            'courses' => [
                'Course', 'Catalogue courses, not student-entered free-choice descriptions.',
                $courseFields, ['search' => Type::string(), 'sector' => Type::string()] + $cursor,
            ],
            'coursePopularity' => [
                'CoursePopularityRow',
                'Distinct current study plans and students selecting courses for a programme cohort; defaults to approved. '
                    . 'Groups below five students omitted. Not actual attendance.',
                $courseFields + [
                    'planCount' => self::field(Type::int(), 'plan_count'),
                    'studentCount' => self::field(Type::int(), 'student_count'),
                ],
                [
                    'academicYear' => Type::nonNull(Type::int()),
                    'degreeId' => Type::int(),
                    'curriculumId' => Type::int(),
                    'state' => ['type' => Type::nonNull($state), 'defaultValue' => 'approved'],
                    'limit' => ['type' => Type::nonNull(Type::int()), 'defaultValue' => 20],
                ],
            ],
        ];
        $fields = [];
        foreach ($specifications as $name => [$typeName, $description, $rowFields, $args]) {
            $row = new ObjectType(['name' => $typeName, 'fields' => $rowFields]);
            $page = new ObjectType([
                'name' => $typeName . 'Page',
                'fields' => [
                    'rows' => Type::nonNull(Type::listOf(Type::nonNull($row))),
                    'truncated' => Type::nonNull(Type::boolean()),
                ],
            ]);
            $fields[$name] = [
                'description' => $description,
                'type' => $page,
                'args' => $args,
                'resolve' => static function ($root, array $arguments) use ($name, $datasets, &$calls): array {
                    if (++$calls > 1) {
                        throw new UserError('Only one database-backed selection is allowed per request.');
                    }
                    if (!isset($datasets[$name])) {
                        throw new UserError('Dataset unavailable.');
                    }
                    try {
                        return $datasets[$name]($arguments);
                    } catch (InvalidArgumentException $exception) {
                        throw new UserError($exception->getMessage());
                    }
                },
            ];
        }
        return $fields;
    }

    private static function field(Type $type, string $key): array
    {
        return ['type' => Type::nonNull($type), 'resolve' => static fn (array $row) => $row[$key]];
    }
}
