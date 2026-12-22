<?php
declare(strict_types=1);

namespace App\GraphQL;

use GraphQL\Error\UserError;
use GraphQL\Type\Definition\EnumType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ResolveInfo;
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
            $rows += is_array($result) && isset($result['pages'])
                ? array_sum(array_map(static fn ($page) => count($page['rows']), $result['pages']))
                : (is_array($result) && isset($result['rows']) ? count($result['rows']) : 1);
            if ($rows > 500) {
                throw new UserError('Record query exceeds the 500-row budget; request smaller pages.');
            }
            return $result;
        };
        $batch = new RecordBatch($read);
        $cursor = ['afterId' => Type::int(), 'limit' => ['type' => Type::nonNull(Type::int()), 'defaultValue' => 20]];
        $proposalFilters = [
            'userId' => Type::int(), 'degreeId' => Type::int(), 'curriculumId' => Type::int(),
            'academicYear' => Type::int(), 'state' => $state,
            'ids' => Type::listOf(Type::nonNull(Type::int())), 'studentSearch' => Type::string(),
            'examSearch' => Type::string(), 'freeExamSearch' => Type::string(),
            'modifiedSince' => Type::string(), 'modifiedBefore' => Type::string(),
            'submittedSince' => Type::string(), 'submittedBefore' => Type::string(),
        ];
        $formFilters = ['userId' => Type::int(), 'templateId' => Type::int(), 'state' => Type::string(), 'search' => Type::string(),
            'studentSearch' => Type::string(), 'submittedSince' => Type::string(), 'submittedBefore' => Type::string(),
            'modifiedSince' => Type::string(), 'modifiedBefore' => Type::string(),
            'managedSince' => Type::string(), 'managedBefore' => Type::string()];
        $userSummary = new ObjectType(['name' => 'UserSummary', 'fields' =>
            self::columns(['id'], ['username', 'name', 'givenname', 'surname', 'number', 'email'], ['admin', 'supervisor'])]);
        $degreeDetail = $curriculumDetail = $courseDetail = $groupDetail = null;
        $tag = new ObjectType(['name' => 'CourseTag', 'fields' => self::columns(['id'], ['name'])]);
        $tagPage = self::page($tag);
        $groupSummary = new ObjectType(['name' => 'GroupSummary', 'fields' => self::columns(['id', 'degreeId'], ['name'])]);
        $courseDetail = new ObjectType(['name' => 'Course', 'fields' =>
            self::columns(['id', 'credits'], ['name', 'code', 'sector', 'notes']) + [
                'tags' => self::child($tagPage, 'courseTags', 'examId', $cursor, $batch),
                'groups' => self::child(self::page($groupSummary), 'courseGroups', 'examId', $cursor, $batch),
            ]]);
        $coursePage = self::page($courseDetail);
        $groupDetail = new ObjectType(['name' => 'Group', 'fields' =>
            self::columns(['id','degreeId','academicYear'], ['name','degreeName']) + [
                'exams' => self::child($coursePage, 'groupCourses', 'groupId', $cursor, $batch),
            ]]);
        $groupPage = self::page($groupDetail);
        $compulsoryExam = new ObjectType(['name' => 'CompulsoryExam', 'fields' =>
            self::columns(['id','curriculumId','examId','year','position']) + [
                'exam' => self::reference($courseDetail, 'courseRecord', 'exam_id', $batch),
            ]]);
        $compulsoryGroup = new ObjectType(['name' => 'CompulsoryGroup', 'fields' =>
            self::columns(['id','curriculumId','groupId','year','position']) + [
                'group' => self::reference($groupDetail, 'group', 'group_id', $batch),
            ]]);
        $freeChoice = new ObjectType(['name' => 'FreeChoiceExam', 'fields' =>
            self::columns(['id','curriculumId','groupId','year','position']) + [
                'group' => self::reference($groupDetail, 'group', 'group_id', $batch),
            ]]);
        $compulsoryExamPage = self::page($compulsoryExam);
        $compulsoryGroupPage = self::page($compulsoryGroup);
        $freeChoicePage = self::page($freeChoice);
        $degreeDetail = new ObjectType(['name' => 'Degree', 'fields' =>
            static function () use (&$curriculumPage, $groupPage, $groupDetail, $cursor, $batch) {
                return self::columns(['id','academicYear','years','defaultGroupId','enableSharing'],
                    ['name','approvalMessage','submissionMessage','rejectionMessage','freeChoiceMessage',
                        'noteLabel','noteDefault','thesisSessionNotes'],
                    ['enabled','approvalConfirmation','submissionConfirmation','rejectionConfirmation','attachmentConfirmation']) + [
                    'curricula' => self::child($curriculumPage, 'curriculumRecords', 'degreeId', $cursor, $batch),
                    'groups' => self::child($groupPage, 'groups', 'degreeId', $cursor, $batch),
                    'defaultGroup' => self::reference($groupDetail, 'group', 'default_group_id', $batch),
                ];
            }]);
        $curriculumDetail = new ObjectType(['name' => 'Curriculum', 'fields' =>
            self::columns(['id', 'degreeId', 'academicYear'], ['name', 'degreeName','creditsPerYear','notes']) + [
                'degree' => self::reference($degreeDetail, 'degreeRecord', 'degree_id', $batch),
                'compulsoryExams' => self::child($compulsoryExamPage, 'compulsoryExams', 'curriculumId', $cursor, $batch),
                'compulsoryGroups' => self::child($compulsoryGroupPage, 'compulsoryGroups', 'curriculumId', $cursor, $batch),
                'freeChoiceExams' => self::child($freeChoicePage, 'freeChoiceExams', 'curriculumId', $cursor, $batch),
            ]]);
        $curriculumPage = self::page($curriculumDetail);
        $degreePage = self::page($degreeDetail);
        $opinion = new ObjectType(['name' => 'ProposalOpinionRequest',
            'fields' => self::columns(['id', 'proposalId'], ['email', 'created'])]);
        $opinionPage = self::page($opinion);
        $attachmentFields = self::columns(
            ['id', 'userId'],
            ['filename', 'mimetype', 'created', 'comment'],
            ['commentTruncated'],
        ) + [
            'author' => self::reference($userSummary, 'user', 'user_id', $batch),
            'hasFilename' => ['type' => Type::nonNull(Type::boolean()), 'description' => 'Whether a file name is present; contents are not read.',
                'resolve' => static fn ($row) => isset($row['filename']) && $row['filename'] !== ''],
        ];
        $proposalAttachment = new ObjectType(['name' => 'ProposalAttachment', 'fields' =>
            $attachmentFields + self::columns(['proposalId']) + [
                'downloadPath' => ['type' => Type::nonNull(Type::string()),
                    'description' => 'CAPS browser download path; requires a separate authorized CAPS session.',
                    'resolve' => static fn (array $row) => '/attachments/view/' . (int)$row['id']],
                    'apiDownloadPath' => ['type' => Type::string(),
                        'description' => 'Requires a separate file-only bearer and enabled file downloads.',
                        'resolve' => static fn ($row) => getenv('CAPS_ANALYTICS_FILES_ENABLED') === 'true'
                            ? '/api/files/proposal-attachments/' . (int)$row['id'] : null],

            ]]);
        $formAttachment = new ObjectType(['name' => 'FormAttachment', 'fields' =>
            $attachmentFields + self::columns(['formId']) + [
                'downloadPath' => ['type' => Type::nonNull(Type::string()),
                    'description' => 'CAPS browser download path; requires a separate authorized CAPS session.',
                    'resolve' => static fn (array $row) => '/form-attachments/view/' . (int)$row['id']],
                    'apiDownloadPath' => ['type' => Type::string(),
                        'description' => 'Requires a separate file-only bearer and enabled file downloads.',
                        'resolve' => static fn ($row) => getenv('CAPS_ANALYTICS_FILES_ENABLED') === 'true'
                            ? '/api/files/form-attachments/' . (int)$row['id'] : null],

            ]]);
        $document = new ObjectType(['name' => 'StudentDocument', 'fields' =>
            self::columns(['id','userId','ownerId'], ['filename','mimetype','comment','created'], ['commentTruncated']) + [
                'student' => self::reference($userSummary, 'user', 'user_id', $batch),
                'owner' => self::reference($userSummary, 'user', 'owner_id', $batch),
                'downloadPath' => ['type' => Type::nonNull(Type::string()),
                    'resolve' => static fn ($row) => '/documents/view/' . (int)$row['id']],
                    'apiDownloadPath' => ['type' => Type::string(),
                        'description' => 'Requires a separate file-only bearer and enabled file downloads.',
                        'resolve' => static fn ($row) => getenv('CAPS_ANALYTICS_FILES_ENABLED') === 'true'
                            ? '/api/files/documents/' . (int)$row['id'] : null],

            ]]);
        $documentPage = self::page($document);
        $documentFilters = ['userId' => Type::int(), 'ownerId' => Type::int(), 'search' => Type::string(),
            'createdSince' => Type::string(), 'createdBefore' => Type::string()];
        $attachmentCursor = ['createdSince' => Type::string(), 'createdBefore' => Type::string()] + $cursor;
        $chosenExam = new ObjectType(['name' => 'ChosenExam', 'fields' => self::columns(
            ['id', 'proposalId', 'examId', 'credits', 'chosenYear', 'compulsoryGroupId', 'compulsoryExamId', 'freeChoiceExamId'],
            ['name', 'code', 'sector']
        ) + ['exam' => self::reference($courseDetail, 'courseRecord', 'exam_id', $batch),
            'compulsoryExam' => self::reference($compulsoryExam, 'compulsoryExam', 'compulsory_exam_id', $batch),
            'compulsoryGroup' => self::reference($compulsoryGroup, 'compulsoryGroup', 'compulsory_group_id', $batch),
            'freeChoiceExam' => self::reference($freeChoice, 'freeChoiceExam', 'free_choice_exam_id', $batch),
        ]]);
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
            + ['state' => ['type' => $state],
                'user' => self::reference($userSummary, 'user', 'user_id', $batch),
                'curriculum' => self::reference($curriculumDetail, 'curriculumRecord', 'curriculum_id', $batch),
                'opinionRequests' => self::child($opinionPage, 'opinionRequests', 'proposalId', $cursor, $batch),
                'auths' => self::child($opinionPage, 'opinionRequests', 'proposalId', $cursor, $batch),
            ]
            + [
                'attachments' => self::child($paPage, 'proposalAttachments', 'proposalId', $attachmentCursor, $batch),
                'chosenExams' => self::child($examPage, 'chosenExams', 'proposalId', $cursor, $batch),
                'chosenFreeChoiceExams' => self::child($freePage, 'chosenFreeChoiceExams', 'proposalId', $cursor, $batch),
            ]]);
        $proposalPage = self::page($proposal);
        $sessionType = new EnumType(['name' => 'DegreeSessionType', 'values' => [
            'BACHELOR' => ['value' => 'bachelor'], 'MASTER' => ['value' => 'master'],
        ]]);
        $sessionDetail = $defenseDetail = $defensePage = null;
        $sessionDetail = new ObjectType(['name' => 'DegreeSession', 'fields' => static function () use (
            &$defensePage, $sessionType, $batch, $cursor
        ) {
            return self::columns(['id'], ['name','startDate','created','modified','instructions'],
                ['askBachelorUniversity','askSecondExaminers']) + [
                'type' => $sessionType,
                'thesisDefenses' => self::child($defensePage, 'thesisDefenses', 'degreeSessionId', $cursor, $batch),
            ];
        }]);
        $sessionPage = self::page($sessionDetail);
        $advisor = new ObjectType(['name' => 'ThesisDefenseAdvisor',
            'fields' => self::columns(['id','thesisDefenseId'], ['name','email'])]);
        $advisorPage = self::page($advisor);
        $thesisAttachment = new ObjectType(['name' => 'ThesisDefenseAttachment', 'fields' =>
            self::columns(['id','thesisDefenseId'], ['filename','mimetype','created']) + [
                'downloadPath' => ['type' => Type::nonNull(Type::string()),
                    'resolve' => static fn ($row) => '/thesis-defenses/attachment/' . (int)$row['id']],
                    'apiDownloadPath' => ['type' => Type::string(),
                        'description' => 'Requires a separate file-only bearer and enabled file downloads.',
                        'resolve' => static fn ($row) => getenv('CAPS_ANALYTICS_FILES_ENABLED') === 'true'
                            ? '/api/files/thesis-attachments/' . (int)$row['id'] : null],

            ]]);
        $thesisAttachmentPage = self::page($thesisAttachment);
        $formSummary = new ObjectType(['name' => 'FormSummary', 'fields' =>
            self::columns(['id','userId','formTemplateId'], ['templateName','state','dateSubmitted'])]);
        $defenseDetail = new ObjectType(['name' => 'ThesisDefense', 'fields' =>
            self::columns(['id','userId','degreeSessionId','sourceFormId','enrollmentYear'],
                ['phone','bachelorUniversity','bachelorDegree','title','proposedSecondExaminers','state',
                    'scheduledAt','venue','submittedAt','managedAt','created','modified'], ['public']) + [
                'student' => self::reference($userSummary, 'user', 'user_id', $batch),
                'degreeSession' => self::reference($sessionDetail, 'degreeSession', 'degree_session_id', $batch),
                'sourceForm' => self::reference($formSummary, 'form', 'source_form_id', $batch),
                'advisors' => self::child($advisorPage, 'thesisAdvisors', 'thesisDefenseId', $cursor, $batch),
                'attachments' => self::child($thesisAttachmentPage, 'thesisAttachments', 'thesisDefenseId', $cursor, $batch),
            ]]);
        $defensePage = self::page($defenseDetail);
        $defenseFilters = ['userId' => Type::int(), 'degreeSessionId' => Type::int(), 'sourceFormId' => Type::int(),
            'state' => Type::string(), 'venue' => Type::string(), 'public' => Type::boolean(),
            'search' => Type::string(), 'scheduledSince' => Type::string(), 'scheduledBefore' => Type::string(),
            'submittedSince' => Type::string(), 'submittedBefore' => Type::string()];
        $scheduleEvent = new ObjectType(['name' => 'DegreeScheduleEvent', 'fields' =>
            ['name' => Type::string(), 'time' => Type::string(), 'scheduledAt' => Type::string(), 'type' => Type::string()]]);
        $scheduleRoom = new ObjectType(['name' => 'DegreeScheduleRoom', 'fields' =>
            ['room' => Type::string(), 'events' => Type::listOf($scheduleEvent)]]);
        $formTemplate = new ObjectType(['name' => 'FormTemplate', 'fields' =>
            self::columns(['id'], ['name','notes','notifyEmails'], ['enabled','requireApproval']) + [
                'text' => ['type' => Type::string(), 'description' => 'Template text (not executable code), max 32 KiB.',
                    'resolve' => static fn ($row) => $read('templateDefinition', ['id' => (int)$row['id']])],
            ]]);
        $templatePage = self::page($formTemplate);
        $formOpinion = new ObjectType(['name' => 'FormOpinionRequest', 'fields' =>
            self::columns(['id','formId'], ['email','created'])]);
        $formOpinionPage = self::page($formOpinion);
        $form = new ObjectType(['name' => 'Form', 'fields' =>
            self::columns(['id', 'userId', 'formTemplateId'],
                ['templateName', 'state', 'modified', 'dateSubmitted', 'dateManaged'])
            + [
                'user' => self::reference($userSummary, 'user', 'user_id', $batch),
                'template' => self::reference($formTemplate, 'formTemplate', 'form_template_id', $batch),
                'opinionRequests' => self::child($formOpinionPage, 'formOpinionRequests', 'formId', $cursor, $batch),
                'thesisDefenses' => self::child($defensePage, 'thesisDefenses', 'sourceFormId', $cursor, $batch),
                'attachments' => self::child($faPage, 'formAttachments', 'formId', $attachmentCursor, $batch),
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
                'thesisDefenses' => self::child($defensePage, 'thesisDefenses', 'userId',
                    array_diff_key($defenseFilters, ['userId' => true]) + $cursor, $batch),
                'documents' => self::child($documentPage, 'documents', 'userId',
                    array_diff_key($documentFilters, ['userId' => true]) + $cursor, $batch),
                'proposals' => self::child($proposalPage, 'proposals', 'userId',
                    array_diff_key($proposalFilters, ['userId' => true]) + $cursor, $batch),
                'forms' => self::child($formPage, 'forms', 'userId',
                    array_diff_key($formFilters, ['userId' => true]) + $cursor, $batch),
            ]]);

        $change = new ObjectType(['name' => 'RecordChange', 'fields' => [
            'revision' => ['type' => Type::nonNull(Type::string()), 'resolve' => static fn ($row) => (string)$row['revision']],
            'resource' => Type::nonNull(Type::string()),
            'entityId' => ['type' => Type::nonNull(Type::int()), 'resolve' => static fn ($row) => (int)$row['entity_id']],
            'proposalId' => ['type' => Type::int(), 'resolve' => static fn ($row) => $row['resource'] === 'proposal' ? (int)$row['entity_id'] : null],
            'operation' => Type::nonNull(Type::string()), 'category' => Type::nonNull(Type::string()),
            'changedFields' => ['type' => Type::nonNull(Type::listOf(Type::nonNull(Type::string()))),
                'resolve' => static fn ($row) => [$row['category']]],
            'changedAt' => ['type' => Type::string(), 'resolve' => static fn ($row) => $row['changed_at']],
        ]]);
        $changePage = new ObjectType(['name' => 'RecordChangePage', 'fields' => [
            'rows' => Type::nonNull(Type::listOf(Type::nonNull($change))),
            'hasMore' => Type::nonNull(Type::boolean()), 'nextCursor' => Type::nonNull(Type::string()),
            'watermark' => Type::nonNull(Type::string()),
        ]]);
        $changeArgs = ['after' => Type::string(), 'until' => Type::string(), 'limit' =>
            ['type' => Type::nonNull(Type::int()), 'defaultValue' => 100]];
        $catalogueCursor = ['limit' => ['type' => Type::nonNull(Type::int()), 'defaultValue' => 50]] + $cursor;
        $fields = [];
        foreach ([
            'changeWatermark' => [Type::string(), [], 'Committed high-water mark to capture before a full scan.'],
            'proposalChanges' => [$changePage, $changeArgs, 'Committed proposal changes including child rows and deletions.'],
            'referenceChanges' => [$changePage, $changeArgs, 'Committed reference and other domain changes; refresh affected snapshots.'],
            'degree' => [$degreeDetail, ['id' => Type::nonNull(Type::int())], 'Degree programme by ID.'],
            'degrees' => [$degreePage, ['academicYear' => Type::int(), 'years' => Type::int(), 'enabled' => Type::boolean(),
                'search' => Type::string()] + $catalogueCursor, 'All degree programmes, including disabled cohorts.'],
            'curriculum' => [$curriculumDetail, ['id' => Type::nonNull(Type::int())], 'Curriculum and teaching requirements by ID.'],
            'curricula' => [$curriculumPage, ['degreeId' => Type::int(), 'academicYear' => Type::int(),
                'search' => Type::string()] + $catalogueCursor, 'Curricula and teaching requirements.'],
            'group' => [$groupDetail, ['id' => Type::nonNull(Type::int())], 'Exam group by ID.'],
            'groups' => [$groupPage, ['degreeId' => Type::int(), 'academicYear' => Type::int(),
                'search' => Type::string()] + $catalogueCursor, 'Exam groups.'],
            'course' => [$courseDetail, ['id' => Type::nonNull(Type::int())], 'Catalogue course by ID.'],
            'courses' => [$coursePage, ['search' => Type::string(), 'sector' => Type::string(), 'code' => Type::string(),
                'credits' => Type::int()] + $catalogueCursor, 'Catalogue courses.'],
            'exam' => [$courseDetail, ['id' => Type::nonNull(Type::int())], 'Alias for course.'],
            'exams' => [$coursePage, ['search' => Type::string(), 'sector' => Type::string(), 'code' => Type::string(),
                'credits' => Type::int()] + $catalogueCursor, 'Alias for courses.'],
            'proposal' => [$proposal, ['id' => Type::nonNull(Type::int())], 'Study plan proposal by ID.'],
            'proposals' => [$proposalPage, $proposalFilters + $cursor, 'Individual study plan proposals ordered by ID.'],
            'formTemplate' => [$formTemplate, ['id' => Type::nonNull(Type::int())], 'Form template by ID.'],
            'formTemplates' => [$templatePage, ['enabled' => Type::boolean(), 'requireApproval' => Type::boolean(),
                'search' => Type::string()] + $cursor, 'All form templates including disabled.'],
            'formOpinionRequests' => [$formOpinionPage, ['formId' => Type::nonNull(Type::int())] + $cursor, 'Form opinion requests without secrets.'],
            'form' => [$form, ['id' => Type::nonNull(Type::int())], 'Form submission by ID.'],
            'forms' => [$formPage, $formFilters + $cursor, 'Form submissions ordered by ID.'],
            'user' => [$user, ['id' => Type::nonNull(Type::int())], 'User profile and their own proposals and forms.'],
            'users' => [self::page($user), ['username' => Type::string(), 'number' => Type::string(),
                'search' => Type::string(), 'name' => Type::string(), 'givenname' => Type::string(),
                'surname' => Type::string(), 'email' => Type::string(), 'admin' => Type::boolean(),
                'supervisor' => Type::boolean()] + $cursor, 'User profiles; search name, username, number or email.'],
            'opinionRequests' => [$opinionPage, ['proposalId' => Type::nonNull(Type::int())] + $cursor, 'Requests for opinions (not completed opinions), without access secrets.'],
            'degreeSession' => [$sessionDetail, ['id' => Type::nonNull(Type::int())], 'Degree session by ID.'],
            'degreeSessions' => [$sessionPage, ['type' => $sessionType, 'search' => Type::string(),
                'startSince' => Type::string(), 'startBefore' => Type::string()] + $cursor, 'Historical and future degree sessions.'],
            'thesisDefense' => [$defenseDetail, ['id' => Type::nonNull(Type::int())], 'Thesis defense request by ID.'],
            'thesisDefenses' => [$defensePage, $defenseFilters + $cursor, 'Thesis defense requests.'],
            'thesisAttachment' => [$thesisAttachment, ['id' => Type::nonNull(Type::int())], 'Thesis attachment metadata.'],
            'degreeSchedule' => [Type::listOf($scheduleRoom), ['day' => Type::nonNull(Type::string())], 'Schedule by date with the public-name rule; admin only.'],
            'document' => [$document, ['id' => Type::nonNull(Type::int())], 'Student document metadata by ID.'],
            'documents' => [$documentPage, $documentFilters + $cursor, 'Student document metadata.'],
            'proposalAttachment' => [$proposalAttachment, ['id' => Type::nonNull(Type::int())], 'Proposal attachment metadata by ID.'],
            'formAttachment' => [$formAttachment, ['id' => Type::nonNull(Type::int())], 'Form attachment metadata by ID.'],
            'proposalAttachments' => [$paPage, ['proposalId' => Type::nonNull(Type::int())] + $attachmentCursor, 'Proposal attachment metadata only.'],
            'formAttachments' => [$faPage, ['formId' => Type::nonNull(Type::int())] + $attachmentCursor, 'Form attachment metadata only.'],
            'chosenExams' => [$examPage, ['proposalId' => Type::nonNull(Type::int())] + $cursor, 'Catalogue exams selected in a proposal.'],
            'chosenFreeChoiceExams' => [$freePage, ['proposalId' => Type::nonNull(Type::int())] + $cursor, 'Student-entered free-choice exams.'],
        ] as $name => [$type, $args, $description]) {
            $fields[$name] = [
                'type' => $type, 'args' => $args, 'description' => $description,
                'resolve' => static function ($root, array $args) use ($name, $read, &$rootCalls): mixed {
                    if (++$rootCalls > 1) {
                        throw new UserError('Only one database-backed selection is allowed per request.');
                    }
                    $dataset = match ($name) {
                        'degree' => 'degreeRecord', 'degrees' => 'degreeRecords',
                        'curriculum' => 'curriculumRecord', 'curricula' => 'curriculumRecords',
                        'course', 'exam' => 'courseRecord', 'courses', 'exams' => 'courseRecords',
                        default => $name,
                    };
                    return $read($dataset, $args);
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
            'nextCursor' => ['type' => Type::int(), 'resolve' => static fn (array $page) =>
                $page['truncated'] && $page['rows'] ? (int)$page['rows'][count($page['rows']) - 1]['id'] : null],
        ]]);
    }

    private static function child(ObjectType $type, string $dataset, string $parentKey, array $args, RecordBatch $batch): array
    {
        return ['type' => $type, 'args' => $args,
            'resolve' => static fn (array $row, array $arguments, $context, ResolveInfo $info) => $batch->load(
                $dataset, $parentKey, (int)$row['id'], $arguments, $info, false
            )];
    }

    private static function reference(ObjectType $type, string $dataset, string $key, RecordBatch $batch): array
    {
        return ['type' => $type, 'resolve' => static fn (array $row, array $args, $context, ResolveInfo $info) =>
            isset($row[$key]) ? $batch->load($dataset, 'id', (int)$row[$key], [], $info, true) : null,
        ];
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
