<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Cake\TestSuite\EmailTrait;
use PHPUnit\Framework\Attributes\DataProvider;

class StateChangingActionsTest extends MyIntegrationTestCase
{
    use EmailTrait;

    public array $fixtures = [
        'app.Users', 'app.Proposals', 'app.Curricula', 'app.Degrees',
        'app.Tags', 'app.TagsExams', 'app.Exams', 'app.ExamsGroups', 'app.Groups',
        'app.Settings', 'app.Attachments', 'app.ProposalAuths', 'app.ChosenExams',
        'app.ChosenFreeChoiceExams', 'app.CompulsoryExams', 'app.CompulsoryGroups',
        'app.FreeChoiceExams', 'app.Forms', 'app.FormTemplates', 'app.FormAttachments',
    ];

    public function setUp(): void
    {
        parent::setUp();

        // Real uploads have creation dates, which the proposal view uses to sort events.
        $this->getTableLocator()->get('Attachments')->updateAll(
            ['created' => new \Cake\I18n\DateTime('2020-05-22 12:00:00')],
            ['id' => 1],
        );

        // Unused catalogue records can be deleted without hitting usage checks.
        foreach ([
            'Degrees' => ['id' => 2, 'name' => 'Unused degree', 'years' => 3, 'academic_year' => 2026],
            'Curricula' => ['id' => 2, 'name' => 'Unused curriculum', 'degree_id' => 1, 'credits_per_year' => '60,60,60'],
            'Exams' => ['id' => 2, 'name' => 'Unused exam', 'code' => 'CSRF', 'credits' => 6, 'sector' => 'MAT/01'],
            'Groups' => ['id' => 2, 'name' => 'Unused group', 'degree_id' => 1],
            'FormAttachments' => ['id' => 1, 'user_id' => 1, 'form_id' => 1, 'mimetype' => 'text/plain'],
        ] as $name => $fields) {
            $table = $this->getTableLocator()->get($name);
            $sample = $table->find()->first();
            if ($sample !== null) {
                $fields += $sample->extract($table->getSchema()->columns());
            }
            $entity = $table->newEmptyEntity();
            foreach ($fields as $field => $value) {
                $entity->set($field, $value);
            }
            $table->saveOrFail($entity);
        }
    }

    public static function actions(): array
    {
        return [
            ['/proposals/admin-approve/1', 'Proposals', 1, 'approved', true],
            ['/proposals/admin-reject/1', 'Proposals', 1, 'rejected', true],
            ['/proposals/duplicate/1', 'Proposals', 1, 'duplicate', false],
            ['/proposals/delete/1', 'Proposals', 1, 'delete', false],
            ['/forms/delete/1', 'Forms', 1, 'delete', false],
            ['/attachments/delete/1', 'Attachments', 1, 'delete', false],
            ['/form-attachments/delete/1', 'FormAttachments', 1, 'delete', false],
            ['/curricula/delete/2', 'Curricula', 2, 'delete', true],
            ['/degrees/delete/2', 'Degrees', 2, 'delete', true],
            ['/exams/delete/2', 'Exams', 2, 'delete', true],
            ['/groups/delete/2', 'Groups', 2, 'delete', true],
        ];
    }

    public static function safeVerbRequests(): array
    {
        $cases = [];
        foreach (self::actions() as $action) {
            foreach (['get', 'head'] as $method) {
                $cases[] = [...$action, $method];
            }
        }
        return $cases;
    }

    #[DataProvider('safeVerbRequests')]
    public function testGetAndHeadCannotChangeRecords(
        string $url, string $tableName, int $id, string $outcome, bool $admin, string $method,
    ): void {
        $this->authenticate($admin);
        $table = $this->getTableLocator()->get($tableName);
        $before = $table->get($id)->toArray();
        $count = $table->find()->count();
        $logs = $this->getTableLocator()->get('Logs')->find()->count();

        $this->{$method}($url);

        $this->assertResponseCode(405);
        $this->assertEquals($before, $table->get($id)->toArray());
        $this->assertSame($count, $table->find()->count());
        $this->assertSame($logs, $this->getTableLocator()->get('Logs')->find()->count());
        $this->assertMailCount(0);
    }

    #[DataProvider('actions')]
    public function testPostWithoutCsrfTokenCannotChangeRecords(
        string $url, string $tableName, int $id, string $outcome, bool $admin,
    ): void {
        $this->authenticate($admin);
        $table = $this->getTableLocator()->get($tableName);
        $before = $table->get($id)->toArray();
        $count = $table->find()->count();

        $this->post($url);

        $this->assertResponseCode(403);
        $this->assertEquals($before, $table->get($id)->toArray());
        $this->assertSame($count, $table->find()->count());
        $this->assertMailCount(0);
    }

    #[DataProvider('actions')]
    public function testCsrfProtectedPostRetainsTheAction(
        string $url, string $tableName, int $id, string $outcome, bool $admin,
    ): void {
        $this->authenticate($admin);
        $this->enableCsrfToken();
        $table = $this->getTableLocator()->get($tableName);
        $count = $table->find()->count();

        $this->post($url);

        $this->assertResponseCode(302);
        if ($outcome === 'delete') {
            $this->assertFalse($table->exists(['id' => $id]));
            $this->assertSame($count - 1, $table->find()->count());
        } elseif ($outcome === 'duplicate') {
            $this->assertSame($count + 1, $table->find()->count());
            $this->assertSame('draft', $table->find()->where(['id !=' => $id])->firstOrFail()->state);
        } else {
            $this->assertSame($outcome, $table->get($id)->state);
            $this->assertMailCount(1);
        }
    }

    #[DataProvider('actions')]
    public function testCsrfTokenDoesNotBypassRecordPermissions(
        string $url, string $tableName, int $id, string $outcome, bool $admin,
    ): void {
        $this->studentSession(3);
        $this->enableCsrfToken();
        $table = $this->getTableLocator()->get($tableName);
        $before = $table->get($id)->toArray();
        $count = $table->find()->count();

        $this->post($url);

        $this->assertResponseCode(403);
        $this->assertEquals($before, $table->get($id)->toArray());
        $this->assertSame($count, $table->find()->count());
    }

    public function testInvalidCsrfTokenCannotApproveProposal(): void
    {
        $this->adminSession();
        $this->session(['csrfToken' => base64_encode(str_repeat('e', 32))]);
        $before = $this->getTableLocator()->get('Proposals')->get(1)->toArray();

        $this->post('/proposals/admin-approve/1', ['_csrfToken' => 'wrong-token']);

        $this->assertResponseCode(403);
        $this->assertEquals($before, $this->getTableLocator()->get('Proposals')->get(1)->toArray());
        $this->assertMailCount(0);
    }

    public function testDeleteRequestsRemainSupportedWithCsrfToken(): void
    {
        $this->studentSession();
        $this->enableCsrfToken();

        $this->delete('/attachments/delete/1');

        $this->assertResponseCode(302);
        $this->assertFalse($this->getTableLocator()->get('Attachments')->exists(['id' => 1]));
    }

    public static function toolbarForms(): array
    {
        return [
            ['/proposals/view/1', '/proposals/admin-approve/1'],
            ['/proposals/view/1', '/proposals/admin-reject/1'],
            ['/curricula/view/2', '/curricula/delete/2'],
            ['/degrees/view/2', '/degrees/delete/2'],
            ['/exams/view/2', '/exams/delete/2'],
            ['/groups/view/2', '/groups/delete/2'],
        ];
    }

    #[DataProvider('toolbarForms')]
    public function testToolbarButtonsSubmitTheRenderedCsrfProtectedForm(string $page, string $action): void
    {
        $this->adminSession();
        $this->session(['csrfToken' => base64_encode(str_repeat('t', 32))]);
        if ($page === '/proposals/view/1') {
            $table = $this->getTableLocator()->get('Proposals');
            $proposal = $table->get(1);
            $proposal->state = 'submitted';
            $table->saveOrFail($proposal);
        }

        $this->get($page);

        $this->assertResponseOk(strip_tags((string)$this->_response->getBody()));
        $dom = new \DOMDocument();
        @$dom->loadHTML((string)$this->_response->getBody());
        $xpath = new \DOMXPath($dom);
        $forms = $xpath->query('//form[@action="' . $action . '"]');
        $this->assertCount(1, $forms);
        $form = $forms->item(0);
        $this->assertSame('post', strtolower($form->getAttribute('method')));
        $this->assertCount(1, $xpath->query('.//button[@type="submit"]', $form));
        $button = $xpath->query('.//button[@type="submit"]', $form)->item(0);
        $color = $action === '/proposals/admin-approve/1' ? 'btn-success' : 'btn-danger';
        $this->assertSame('btn btn-sm ' . $color . ' mr-2', $button->getAttribute('class'));
        if ($page === '/proposals/view/1') {
            $approved = $action === '/proposals/admin-approve/1';
            $icon = $approved ? 'fa-check' : 'fa-times';
            $caption = $approved ? 'Accetta' : 'Rifiuta';
            $this->assertCount(1, $xpath->query(
                './/button[@type="submit"]/i[@class="fas ' . $icon . '"]',
                $form
            ));
            $captions = $xpath->query(
                './/button[@type="submit"]/span[@class="d-none d-md-inline"]',
                $form
            );
            $this->assertCount(1, $captions);
            $this->assertSame($caption, $captions->item(0)->textContent);
        }
        $this->assertCount(0, $xpath->query('//a[@href="' . $action . '"]'));
        $tokens = $xpath->query('.//input[@name="_csrfToken"]', $form);
        $this->assertCount(1, $tokens);
        $token = $tokens->item(0)->getAttribute('value');
        $this->assertNotSame('', $token);

        // Submit the actual token emitted by the UI, without test-generated CSRF bypasses.
        $this->post($action, ['_csrfToken' => $token]);

        $this->assertResponseCode(302);
    }

    private function authenticate(bool $admin): void
    {
        if ($admin) {
            $this->adminSession();
        } else {
            $this->studentSession();
        }
    }
}
