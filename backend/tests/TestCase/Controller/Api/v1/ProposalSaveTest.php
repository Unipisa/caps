<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api\v1;

use App\Test\TestCase\Controller\MyIntegrationTestCase;
use Cake\I18n\DateTime;
use Cake\ORM\Table;
use Cake\TestSuite\EmailTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Creation, editing and submission of the proposals through the API.
 */
class ProposalSaveTest extends MyIntegrationTestCase
{
    use EmailTrait;

    public array $fixtures = [
        'app.Users', 'app.Proposals', 'app.Curricula', 'app.Degrees', 'app.Tags', 'app.TagsExams',
        'app.Exams', 'app.ExamsGroups', 'app.Groups', 'app.Settings', 'app.Attachments',
        'app.ProposalAuths', 'app.ChosenExams', 'app.ChosenFreeChoiceExams', 'app.CompulsoryExams',
        'app.CompulsoryGroups', 'app.FreeChoiceExams', 'app.Logs',
    ];

    private int $examId;

    private int $groupId;

    public function setUp(): void
    {
        parent::setUp();

        $exams = $this->table('Exams');
        $this->examId = $exams->saveOrFail($exams->newEntity([
            'name' => 'Algebra', 'code' => 'ALG', 'sector' => 'MAT/02', 'credits' => 6,
        ]))->id;
        $curricula = $this->table('Curricula');
        $curricula->saveOrFail($curricula->newEntity([
            'name' => 'Other', 'degree_id' => 1, 'notes' => '', 'credits_per_year' => '60,60,60',
        ]));
        $groups = $this->table('Groups');
        $group = $groups->saveOrFail($groups->newEntity(['name' => 'Group', 'degree_id' => 1]));
        $compulsoryGroups = $this->table('CompulsoryGroups');
        $compulsoryGroup = $compulsoryGroups->newEmptyEntity();
        foreach (['year' => 2, 'position' => 1, 'group_id' => $group->id, 'curriculum_id' => 1] as $field => $value) {
            $compulsoryGroup->set($field, $value);
        }
        $this->groupId = $compulsoryGroups->saveOrFail($compulsoryGroup)->id;
        $this->table('Logs')->deleteAll([]);
        $this->studentSession();
    }

    private function table(string $name): Table
    {
        return $this->getTableLocator()->get($name);
    }

    private function sendJson(string $method, string $url, array $payload): ?array
    {
        $this->session(['csrfToken' => 'save-csrf-token']);
        $this->configRequest(['headers' => [
            'Content-Type' => 'application/json',
            'X-CSRF-Token' => 'save-csrf-token',
        ]]);
        $this->{$method}('/api/v1/' . $url, json_encode($payload));

        return json_decode((string)$this->_response->getBody(), true);
    }

    private function content(array $fields = []): array
    {
        return $fields + [
            'curriculum_id' => 1,
            'note' => 'My note',
            'chosen_exams' => [[
                'exam_id' => $this->examId, 'credits' => 6, 'chosen_year' => 2,
                'compulsory_exam_id' => null, 'compulsory_group_id' => $this->groupId, 'free_choice_exam_id' => null,
            ]],
            'chosen_free_choice_exams' => [['name' => 'Erasmus', 'credits' => 9, 'chosen_year' => 3]],
        ];
    }

    private function saved(int $id): \App\Model\Entity\Proposal
    {
        return $this->table('Proposals')->get($id, contain: ['ChosenExams', 'ChosenFreeChoiceExams']);
    }

    private function assertLogged(array $actions): void
    {
        $this->assertSame($actions, $this->table('Logs')->find()->orderBy('id')->all()->extract('action')->toList());
    }

    private function assertContentSaved(\App\Model\Entity\Proposal $proposal): void
    {
        $this->assertSame('My note', $proposal->note);
        $this->assertCount(1, $proposal->chosen_exams);
        $exam = $proposal->chosen_exams[0];
        $this->assertSame([$this->examId, 6, 2], [$exam->exam_id, $exam->credits, $exam->chosen_year]);
        $this->assertNull($exam->compulsory_exam_id);
        $this->assertSame($this->groupId, $exam->compulsory_group_id);
        $this->assertCount(1, $proposal->chosen_free_choice_exams);
        $free = $proposal->chosen_free_choice_exams[0];
        $this->assertSame(['Erasmus', 9, 3], [$free->name, $free->credits, $free->chosen_year]);
    }

    public function testCreateDraft(): void
    {
        // The owner is always the current user
        $response = $this->sendJson('post', 'proposals', $this->content(['user_id' => 3, 'id' => 1]));

        $this->assertResponseOk();
        $id = $response['data']['id'];
        $this->assertNotSame(1, $id);
        $this->assertSame('Algebra', $response['data']['chosen_exams'][0]['exam']['name']);
        $proposal = $this->saved($id);
        $this->assertSame('draft', $proposal->state);
        $this->assertSame(1, $proposal->user_id);
        $this->assertNull($proposal->submitted_date);
        $this->assertContentSaved($proposal);
        $this->assertLogged(['save']);
        $this->assertMailCount(0);
    }

    public function testCreateAndSubmit(): void
    {
        $response = $this->sendJson('post', 'proposals', $this->content(['state' => 'submitted']));

        $this->assertResponseOk();
        $proposal = $this->saved($response['data']['id']);
        $this->assertSame('submitted', $proposal->state);
        $this->assertTrue($proposal->submitted_date->greaterThan(new DateTime('-1 minute')));
        $this->assertContentSaved($proposal);
        $this->assertLogged(['close']);
        $this->assertMailCount(1);
        $this->assertMailSentTo('mario.rossi@rossi.com');
        $this->assertMailSubjectContains('Piano di studi sottomesso');
    }

    public function testUpdateReplacesTheContent(): void
    {
        $this->sendJson('patch', 'proposals/1', $this->content(['curriculum_id' => 2]));
        $this->assertResponseOk();
        $this->assertSame(2, $this->saved(1)->curriculum_id);
        $this->assertContentSaved($this->saved(1));

        // The exams are replaced, not appended
        $response = $this->sendJson('patch', 'proposals/1', $this->content(['curriculum_id' => 1, 'state' => 'draft']));
        $this->assertResponseOk();
        $this->assertSame(1, $response['data']['curriculum']['id']);
        $this->assertContentSaved($this->saved(1));

        // Missing fields are not changed
        $this->sendJson('patch', 'proposals/1', ['note' => 'Other note']);
        $this->assertResponseOk();
        $this->assertSame('Other note', $this->saved(1)->note);
        $this->assertCount(1, $this->saved(1)->chosen_exams);

        $this->sendJson('patch', 'proposals/1', ['chosen_exams' => []]);
        $this->assertResponseOk();
        $this->assertCount(0, $this->saved(1)->chosen_exams);
        $this->assertCount(1, $this->saved(1)->chosen_free_choice_exams);
        $this->assertLogged(['save', 'save', 'save', 'save']);
        $this->assertMailCount(0);
    }

    public function testSubmitWithAndWithoutContent(): void
    {
        $this->sendJson('patch', 'proposals/1', $this->content(['state' => 'submitted']));
        $this->assertResponseOk();
        $this->assertContentSaved($this->saved(1));

        $this->table('Proposals')->updateAll(['state' => 'draft'], ['id' => 1]);
        $this->sendJson('patch', 'proposals/1', ['state' => 'submitted']);
        $this->assertResponseOk();
        $this->assertContentSaved($this->saved(1));
        $this->assertTrue($this->saved(1)->submitted_date->greaterThan(new DateTime('-1 minute')));
        $this->assertLogged(['close', 'close']);
        $this->assertMailCount(2);
    }

    public static function submitters(): array
    {
        return ['student' => [false], 'admin' => [true]];
    }

    #[DataProvider('submitters')]
    public function testOnlyOneProposalCanBeSubmitted(bool $admin): void
    {
        $this->sendJson('post', 'proposals', $this->content(['state' => 'submitted']));
        $this->assertResponseOk();
        $before = $this->saved(1)->toArray();
        if ($admin) {
            $this->adminSession();
        }

        $response = $this->sendJson('patch', 'proposals/1', $this->content(['state' => 'submitted']));

        $this->assertResponseCode(403);
        $this->assertStringContainsString('più di un piano', $response['message']);
        $this->assertEquals($before, $this->saved(1)->toArray());
        $this->assertLogged(['close']);

        // It can still be saved as a draft
        $this->sendJson('patch', 'proposals/1', $this->content());
        $this->assertResponseOk();
        $this->assertContentSaved($this->saved(1));
    }

    public function testTheProposalsOfOtherUsersDoNotPreventTheSubmission(): void
    {
        $this->table('Proposals')->updateAll(['user_id' => 3, 'state' => 'submitted'], ['id' => 1]);

        $this->sendJson('post', 'proposals', $this->content(['state' => 'submitted']));

        $this->assertResponseOk();
    }

    public function testAdministratorsCanBringAProposalBackToEvaluation(): void
    {
        $this->sendJson('post', 'proposals', $this->content(['state' => 'submitted']));
        $this->table('Proposals')->updateAll(['state' => 'approved'], ['id' => 1]);
        $before = $this->saved(1);
        $this->adminSession();

        $this->sendJson('patch', 'proposals/1', ['state' => 'submitted']);

        // This is not a new submission
        $this->assertResponseOk();
        $this->assertSame('submitted', $this->saved(1)->state);
        $this->assertEquals($before->submitted_date, $this->saved(1)->submitted_date);
        $this->assertLogged(['close', 'submitted']);
        $this->assertMailCount(1);
    }

    public static function invalidContent(): array
    {
        // 'exam_id' is replaced by an exam that exists
        $exam = ['exam_id' => 1, 'credits' => 6, 'chosen_year' => 1];
        $free = ['name' => 'Free', 'credits' => 6, 'chosen_year' => 1];

        return [
            'missing curriculum' => [['curriculum_id' => 999]],
            'curriculum type' => [['curriculum_id' => ['id' => 1]]],
            'note type' => [['note' => ['x']]],
            'exams type' => [['chosen_exams' => null]],
            'unknown exam' => [['chosen_exams' => [['exam_id' => 999] + $exam]]],
            'exam without credits' => [['chosen_exams' => [array_diff_key($exam, ['credits' => 0])]]],
            'reference type' => [['chosen_exams' => [$exam + ['free_choice_exam_id' => 'custom-1']]]],
            'removed reference' => [['chosen_exams' => [$exam + ['compulsory_group_id' => 999]]]],
            'free exam without name' => [['chosen_free_choice_exams' => [['name' => ' '] + $free]]],
            'free exam with a long name' => [['chosen_free_choice_exams' => [['name' => str_repeat('x', 256)] + $free]]],
            'free exam with negative credits' => [['chosen_free_choice_exams' => [['credits' => -1] + $free]]],
            'free exam without year' => [['chosen_free_choice_exams' => [array_diff_key($free, ['chosen_year' => 0])]]],
        ];
    }

    #[DataProvider('invalidContent')]
    public function testInvalidContentDoesNotChangeAnything(array $fields): void
    {
        if (($fields['chosen_exams'][0]['exam_id'] ?? null) === 1) {
            $fields['chosen_exams'][0]['exam_id'] = $this->examId;
        }
        $this->sendJson('patch', 'proposals/1', $this->content());
        $before = $this->saved(1)->toArray();
        $count = $this->table('Proposals')->find()->count();

        foreach (['draft', 'submitted'] as $state) {
            $this->sendJson('patch', 'proposals/1', $this->content($fields + ['state' => $state, 'note' => 'changed']));
            $this->assertResponseCode(400);
            $this->sendJson('post', 'proposals', $this->content($fields + ['state' => $state]));
            $this->assertResponseCode(400);
        }

        $this->assertEquals($before, $this->saved(1)->toArray());
        $this->assertSame($count, $this->table('Proposals')->find()->count());
        $this->assertLogged(['save']);
        $this->assertMailCount(0);
    }

    public function testTheExamsAreNotLostIfTheProposalCannotBeSaved(): void
    {
        $this->sendJson('patch', 'proposals/1', $this->content());
        $before = $this->saved(1)->toArray();
        $this->table('Proposals')->getEventManager()->on('Model.beforeSave', function ($event) {
            $event->setResult(false);
            $event->stopPropagation();
        });

        $this->sendJson('patch', 'proposals/1', $this->content(['chosen_exams' => [], 'note' => 'changed']));

        $this->assertResponseCode(500);
        $this->assertEquals($before, $this->saved(1)->toArray());
    }

    public function testCreateRequiresACurriculumAndAnAllowedState(): void
    {
        $count = $this->table('Proposals')->find()->count();
        $this->adminSession();

        $this->sendJson('post', 'proposals', array_diff_key($this->content(), ['curriculum_id' => 0]));
        $this->assertResponseCode(400);
        foreach (['approved', 'rejected', 'invalid'] as $state) {
            $this->sendJson('post', 'proposals', $this->content(['state' => $state]));
            $this->assertResponseCode(400);
        }

        $this->assertSame($count, $this->table('Proposals')->find()->count());
    }

    public function testTheWebPageDoesNotSave(): void
    {
        $before = $this->saved(1)->toArray();
        $this->enableCsrfToken();

        $this->post('/proposals/edit/1', ['action-close' => 'true', 'curriculum_id' => 1, 'note' => 'changed']);

        $this->assertResponseCode(405);
        $this->assertEquals($before, $this->saved(1)->toArray());

        $this->get('/proposals/edit/1');
        $this->assertResponseOk();
        $this->assertResponseContains('Modifica piano di studio');
        $this->studentSession(3);
        $this->get('/proposals/edit/1');
        $this->assertResponseCode(403);
    }
}
