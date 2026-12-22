<?php
declare(strict_types=1);

namespace App\GraphQL;

use GraphQL\Error\UserError;
use GraphQL\Type\Definition\EnumType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use InvalidArgumentException;

/** Non-recursive record types with request-local budgets for nested selections. */
final class RecordSchema
{
    public static function fields(EnumType $state, callable $fetch, int &$rootCalls): array
    {
        $calls = 0;
        $rows = 0;
        $read = static function (string $dataset, array $args) use ($fetch, &$calls, &$rows): mixed {
            if (++$calls > 24) {
                throw new UserError('Record query exceeds the 24-selection budget; request smaller pages.');
            }
            try {
                $result = $fetch($dataset, $args);
            } catch (InvalidArgumentException $exception) {
                throw new UserError($exception->getMessage());
            }
            $rows += is_array($result) && isset($result['rows']) ? count($result['rows']) : 1;
            if ($rows > 500) {
                throw new UserError('Record query exceeds the 500-row budget; request smaller pages.');
            }
            return $result;
        };
        $cursor = ['afterId' => Type::int(), 'limit' => ['type' => Type::nonNull(Type::int()), 'defaultValue' => 20]];
        $proposalFilters = [
            'userId' => Type::int(), 'degreeId' => Type::int(), 'curriculumId' => Type::int(),
            'academicYear' => Type::int(), 'state' => $state,
        ];
        $formFilters = ['userId' => Type::int(), 'templateId' => Type::int(), 'state' => Type::string(), 'search' => Type::string()];
        $attachmentFields = self::columns(
            ['id', 'userId'],
            ['filename', 'mimetype', 'created', 'comment'],
            ['commentTruncated'],
        );
        $proposalAttachment = new ObjectType(['name' => 'ProposalAttachment', 'fields' =>
            $attachmentFields + self::columns(['proposalId']) + [
                'downloadPath' => ['type' => Type::nonNull(Type::string()),
                    'description' => 'CAPS browser download path; requires a separate authorized CAPS session.',
                    'resolve' => static fn (array $row) => '/attachments/view/' . (int)$row['id']],
            ]]);
        $formAttachment = new ObjectType(['name' => 'FormAttachment', 'fields' =>
            $attachmentFields + self::columns(['formId']) + [
                'downloadPath' => ['type' => Type::nonNull(Type::string()),
                    'description' => 'CAPS browser download path; requires a separate authorized CAPS session.',
                    'resolve' => static fn (array $row) => '/form-attachments/view/' . (int)$row['id']],
            ]]);
        $chosenExam = new ObjectType(['name' => 'ChosenExam', 'fields' => self::columns(
            ['id', 'proposalId', 'examId', 'credits', 'chosenYear', 'compulsoryGroupId', 'compulsoryExamId', 'freeChoiceExamId'],
            ['name', 'code', 'sector']
        )]);
        $freeExam = new ObjectType(['name' => 'ChosenFreeChoiceExam', 'fields' => self::columns(
            ['id', 'proposalId', 'credits', 'chosenYear'], ['name']
        )]);
        $paPage = self::page($proposalAttachment);
        $faPage = self::page($formAttachment);
        $examPage = self::page($chosenExam);
        $freePage = self::page($freeExam);

        $proposal = new ObjectType(['name' => 'Proposal', 'fields' =>
            self::columns(['id', 'userId', 'curriculumId', 'degreeId', 'academicYear'],
                ['curriculumName', 'degreeName', 'modified', 'submittedDate', 'approvedDate', 'note'], ['noteTruncated'])
            + ['state' => ['type' => $state]]
            + [
                'attachments' => self::child($paPage, 'proposalAttachments', 'proposalId', $cursor, $read),
                'chosenExams' => self::child($examPage, 'chosenExams', 'proposalId', $cursor, $read),
                'chosenFreeChoiceExams' => self::child($freePage, 'chosenFreeChoiceExams', 'proposalId', $cursor, $read),
            ]]);
        $proposalPage = self::page($proposal);
        $form = new ObjectType(['name' => 'Form', 'fields' =>
            self::columns(['id', 'userId', 'formTemplateId'],
                ['templateName', 'state', 'modified', 'dateSubmitted', 'dateManaged'])
            + [
                'attachments' => self::child($faPage, 'formAttachments', 'formId', $cursor, $read),
                'dataJson' => [
                    'type' => Type::string(),
                    'description' => 'Submitted form values as the stored JSON string; maximum 32 KiB.',
                    'resolve' => static fn (array $row) => $read('formData', ['id' => (int)$row['id']]),
                ],
                'templateText' => [
                    'type' => Type::string(),
                    'description' => 'Template snapshot stored with the form; maximum 32 KiB.',
                    'resolve' => static fn (array $row) => $read('formTemplateText', ['id' => (int)$row['id']]),
                ],
            ]]);
        $formPage = self::page($form);
        $user = new ObjectType(['name' => 'UserProfile', 'fields' =>
            self::columns(['id'], ['username', 'name', 'givenname', 'surname', 'number', 'email'], ['admin', 'supervisor'])
            + [
                'proposals' => self::child($proposalPage, 'proposals', 'userId',
                    array_diff_key($proposalFilters, ['userId' => true]) + $cursor, $read),
                'forms' => self::child($formPage, 'forms', 'userId',
                    array_diff_key($formFilters, ['userId' => true]) + $cursor, $read),
            ]]);

        $fields = [];
        foreach ([
            'proposal' => [$proposal, ['id' => Type::nonNull(Type::int())], 'Study plan proposal by ID.'],
            'proposals' => [$proposalPage, $proposalFilters + $cursor, 'Individual study plan proposals ordered by ID.'],
            'form' => [$form, ['id' => Type::nonNull(Type::int())], 'Form submission by ID.'],
            'forms' => [$formPage, $formFilters + $cursor, 'Form submissions ordered by ID.'],
            'user' => [$user, ['id' => Type::nonNull(Type::int())], 'User profile and their own proposals and forms.'],
            'users' => [self::page($user), ['username' => Type::string(), 'number' => Type::string(),
                'search' => Type::string()] + $cursor, 'User profiles; search name, username, number or email.'],
            'proposalAttachments' => [$paPage, ['proposalId' => Type::nonNull(Type::int())] + $cursor, 'Proposal attachment metadata only.'],
            'formAttachments' => [$faPage, ['formId' => Type::nonNull(Type::int())] + $cursor, 'Form attachment metadata only.'],
            'chosenExams' => [$examPage, ['proposalId' => Type::nonNull(Type::int())] + $cursor, 'Catalogue exams selected in a proposal.'],
            'chosenFreeChoiceExams' => [$freePage, ['proposalId' => Type::nonNull(Type::int())] + $cursor, 'Student-entered free-choice exams.'],
        ] as $name => [$type, $args, $description]) {
            $fields[$name] = [
                'type' => $type, 'args' => $args, 'description' => $description,
                'resolve' => static function ($root, array $args) use ($name, $read, &$rootCalls): mixed {
                    if (++$rootCalls > 1) {
                        throw new UserError('Only one database-backed selection is allowed per request.');
                    }
                    return $read($name, $args);
                },
            ];
        }
        return $fields;
    }

    private static function page(ObjectType $type): ObjectType
    {
        return new ObjectType(['name' => $type->name . 'Page', 'fields' => [
            'rows' => Type::nonNull(Type::listOf(Type::nonNull($type))),
            'truncated' => Type::nonNull(Type::boolean()),
        ]]);
    }

    private static function child(ObjectType $type, string $dataset, string $parentKey, array $args, callable $read): array
    {
        return ['type' => $type, 'args' => $args,
            'resolve' => static fn (array $row, array $arguments) => $read(
                $dataset, [$parentKey => (int)$row['id']] + $arguments
            )];
    }

    private static function columns(array $ints, array $strings = [], array $bools = []): array
    {
        $fields = [];
        foreach ([$ints, $strings, $bools] as $kind => $names) {
            foreach ($names as $name) {
                $key = strtolower(preg_replace('/([A-Z])/', '_$1', $name));
                $type = match ($kind) { 0 => Type::int(), 1 => Type::string(), 2 => Type::boolean() };
                $fields[$name] = [
                    'type' => $name === 'id' ? Type::nonNull($type) : $type,
                    'resolve' => static function (array $row) use ($key, $kind): mixed {
                        $value = $row[$key] ?? null;
                        if ($value === null) {
                            return null;
                        }
                        return match ($kind) {
                            0 => (int)$value, 1 => (string)$value,
                            2 => in_array($value, [true, 1, '1', 't', 'true'], true),
                        };
                    },
                ];
            }
        }
        return $fields;
    }
}
