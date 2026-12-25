<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\UsersController;
use Cake\Http\ServerRequest;
use Cake\TestSuite\EmailTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Regression tests for access control and escaping issues.
 */
class SecurityRegressionTest extends MyIntegrationTestCase
{
    use EmailTrait;

    public array $fixtures = [
        'app.Users', 'app.Proposals', 'app.Curricula', 'app.Degrees', 'app.Tags', 'app.TagsExams',
        'app.Exams', 'app.ExamsGroups', 'app.Groups', 'app.Settings', 'app.Attachments',
        'app.ProposalAuths', 'app.ChosenExams', 'app.ChosenFreeChoiceExams', 'app.CompulsoryExams',
        'app.CompulsoryGroups', 'app.FreeChoiceExams', 'app.Forms', 'app.FormTemplates', 'app.FormAuths',
        'app.Documents', 'app.DegreeSessions', 'app.ThesisDefenses', 'app.ThesisDefenseAdvisors', 'app.Logs',
    ];

    private function table(string $name): \Cake\ORM\Table
    {
        return $this->getTableLocator()->get($name);
    }

    private function json(): array
    {
        return json_decode((string)$this->_response->getBody(), true);
    }

    /** Create an approved proposal of another student, with one exam of each kind. */
    private function otherProposal(): array
    {
        $exam = $this->table('Exams')->saveOrFail($this->table('Exams')->newEntity([
            'name' => 'Algebra', 'code' => 'ALG', 'sector' => 'MAT/02', 'credits' => 6,
        ]));
        $proposal = $this->table('Proposals')->saveOrFail($this->table('Proposals')->newEntity([
            'user_id' => 3, 'curriculum_id' => 1, 'state' => 'approved',
        ]));
        $row = ['proposal_id' => $proposal->id, 'credits' => 6, 'chosen_year' => 1];
        $chosen = $this->table('ChosenExams')->saveOrFail(
            $this->table('ChosenExams')->newEntity($row + ['exam_id' => $exam->id])
        );
        $free = $this->table('ChosenFreeChoiceExams')->saveOrFail(
            $this->table('ChosenFreeChoiceExams')->newEntity($row + ['name' => 'Free'])
        );

        return [$proposal, $exam, $chosen, $free];
    }

    private function patchProposal(array $payload): void
    {
        $this->session(['csrfToken' => 'regression-csrf-token']);
        $this->configRequest(['headers' => [
            'Content-Type' => 'application/json',
            'X-CSRF-Token' => 'regression-csrf-token',
        ]]);
        $this->patch('/api/v1/proposals/1', json_encode($payload));
    }

    public function testEditCannotTakeExamsFromAnotherProposal(): void
    {
        [$other, $exam, $chosen, $free] = $this->otherProposal();
        $this->studentSession();
        $row = ['credits' => 6, 'chosen_year' => 1];

        foreach ([
            // Unknown keys in the main object are ignored
            [['_ids' => [$chosen->id]], 200],
            [['chosen_exams' => ['_ids' => [$chosen->id]]], 400],
            [['chosen_free_choice_exams' => ['_ids' => [$free->id]]], 400],
            [['chosen_exams' => [['id' => $chosen->id]]], 400],
            [['chosen_exams' => 'x'], 400],
            [['chosen_exams' => [['id' => $chosen->id, 'proposal_id' => 1, 'exam_id' => $exam->id] + $row]], 200],
            [['chosen_free_choice_exams' => [['id' => $free->id, 'proposal_id' => 1, 'name' => 'Mine'] + $row]], 200],
        ] as $i => [$payload, $code]) {
            $this->patchProposal($payload);
            $this->assertResponseCode($code, "case $i");
            $this->assertSame($other->id, $this->table('ChosenExams')->get($chosen->id)->proposal_id);
            $this->assertSame($other->id, $this->table('ChosenFreeChoiceExams')->get($free->id)->proposal_id);
            $this->assertSame('Free', $this->table('ChosenFreeChoiceExams')->get($free->id)->name);
        }
    }

    public static function closedStates(): array
    {
        return [['submitted'], ['approved'], ['rejected']];
    }

    #[DataProvider('closedStates')]
    public function testOnlyDraftsCanBeEdited(string $state): void
    {
        $this->table('Proposals')->updateAll(['state' => $state], ['id' => 1]);
        $this->studentSession();

        $this->get('/proposals/edit/1');
        $this->assertRedirect('/proposals/view/1');

        foreach ([['note' => 'changed'], ['curriculum_id' => 1], ['chosen_exams' => []]] as $payload) {
            $this->patchProposal($payload);
            $this->assertResponseCode(403);
        }
        $proposal = $this->table('Proposals')->get(1);
        $this->assertSame($state, $proposal->state);
        $this->assertNotSame('changed', $proposal->note);
    }

    public function testFilterBadgesEscapeTheQueryString(): void
    {
        $xss = '"><script>alert(1)</script>';
        $this->adminSession();
        foreach (['/exams?name=', '/degrees?name=', '/groups?name=', '/curricula?name=', '/users?other='] as $url) {
            $this->get($url . urlencode($xss));
            $this->assertResponseOk();
            $this->assertResponseNotContains('<script>alert(1)');
            $this->assertResponseContains('&lt;script&gt;alert(1)');
        }
        $this->get('/users?' . urlencode($xss) . '=1');
        $this->assertResponseNotContains('<script>alert(1)');
    }

    public function testStudentsCannotSeeDocumentsAboutThem(): void
    {
        $this->table('Documents')->updateAll(['owner_id' => 2, 'comment' => 'RESERVED'], ['id' => 1]);

        $this->studentSession();
        $this->get('/api/v1/users/1');
        $this->assertResponseOk();
        $this->assertResponseNotContains('RESERVED');
        $this->get('/api/v1/documents?user_id=1');
        $this->assertResponseOk();
        $this->assertSame(0, $this->json()['pagination']['total']);

        $this->adminSession();
        $this->get('/api/v1/users/1');
        $this->assertResponseContains('RESERVED');
    }

    public function testShareSecretsAreNotInTheApi(): void
    {
        $this->table('ProposalAuths')->updateAll(['secret' => 'TOPSECRET'], ['id' => 1]);
        $this->table('Attachments')->updateAll(['created' => '2020-01-01 00:00:00'], []);

        $this->studentSession();
        $this->get('/api/v1/proposals/1');
        $this->assertResponseOk();
        $this->assertCount(1, $this->json()['data']['auths']);
        $this->assertResponseNotContains('TOPSECRET');

        // The secret must still grant access
        $this->studentSession(3);
        $this->get('/proposals/view/1');
        $this->assertResponseForbidden();
        $this->get('/proposals/view/1?secret=TOPSECRET');
        $this->assertResponseOk();
    }

    public function testForbiddenResponsesDoNotDiscloseTotals(): void
    {
        $this->otherProposal();
        $this->studentSession();
        $this->get('/api/v1/proposals?user_id=3&state=approved');
        $this->assertResponseForbidden();
        $this->assertNull($this->json()['pagination']['total']);
    }

    public function testStudentsCannotScheduleTheirDefense(): void
    {
        $sessions = $this->table('DegreeSessions');
        $session = $sessions->saveOrFail($sessions->newEntity([
            'type' => 'master', 'name' => 'S', 'start_date' => '2099-01-01', 'instructions' => '',
            'ask_bachelor_university' => false, 'ask_second_examiners' => false,
        ]));
        $this->studentSession();
        $this->enableCsrfToken();
        $this->post('/thesis-defenses/add', [
            'degree_session_id' => $session->id, 'title' => 'My thesis', 'phone' => '1', 'enrollment_year' => 2020,
            'bachelor_degree' => 'x', 'bachelor_university' => 'x', 'proposed_second_examiners' => 'x',
            'venue' => 'My room', 'scheduled_at' => '2099-01-01 09:00:00', 'managed_at' => '2099-01-01 09:00:00',
            'thesis_defense_advisors' => [['name' => 'A', 'email' => 'a@example.org']],
        ]);

        $this->assertResponseCode(302);
        $defense = $this->table('ThesisDefenses')->find()->where(['title' => 'My thesis'])
            ->contain('ThesisDefenseAdvisors')->firstOrFail();
        $this->assertNull($defense->venue);
        $this->assertNull($defense->scheduled_at);
        $this->assertNull($defense->managed_at);
        $this->assertCount(1, $defense->thesis_defense_advisors);
    }

    public static function redirects(): array
    {
        return [
            ['/users/view?a=1', '/users/view?a=1'], ['/', '/'], [null, '/'], ['', '/'], [['x'], '/'],
            ['https://evil.example/', '/'], ['//evil.example', '/'], ['/\\evil.example', '/'],
            ["/\t/evil.example", '/'], ["/x\r\nSet-Cookie: a=b", '/'], ['javascript:alert(1)', '/'],
        ];
    }

    #[DataProvider('redirects')]
    public function testLoginOnlyRedirectsInsideTheSite(mixed $url, string $expected): void
    {
        $method = new \ReflectionMethod(UsersController::class, 'localRedirect');
        $this->assertSame($expected, $method->invoke(new UsersController(new ServerRequest()), $url));
    }

    public function testCommentEmailEscapesHtml(): void
    {
        $this->loadRoutes();
        $view = new \Cake\View\View();
        $view->disableAutoLayout();
        $view->setTemplatePath('email/html');
        $view->set(['comment' => "<a href='https://evil.example'>x</a>\nline", 'proposal' => ['id' => 1]]);
        $html = $view->render('comment');
        $this->assertStringNotContainsString("<a href='https://evil", $html);
        $this->assertStringContainsString("<br />\nline", $html);
    }
}
