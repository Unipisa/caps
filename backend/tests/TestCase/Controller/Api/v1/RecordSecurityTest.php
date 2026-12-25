<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api\v1;

use App\Test\TestCase\Controller\MyIntegrationTestCase;
use Cake\Core\Configure;
use PHPUnit\Framework\Attributes\DataProvider;

class RecordSecurityTest extends MyIntegrationTestCase
{
    public array $fixtures = [
        'app.Users', 'app.Proposals', 'app.Curricula', 'app.Degrees',
        'app.Tags', 'app.TagsExams', 'app.Exams', 'app.ExamsGroups', 'app.Groups',
        'app.Settings', 'app.Attachments', 'app.ProposalAuths', 'app.ChosenExams',
        'app.ChosenFreeChoiceExams', 'app.CompulsoryExams', 'app.CompulsoryGroups',
        'app.FreeChoiceExams', 'app.Forms', 'app.FormTemplates',
        'app.Documents', 'app.FormAttachments', 'app.DegreeSessions',
    ];

    public function setUp(): void
    {
        parent::setUp();

        // The 20221020081713 migration changes these columns to datetime only on MySQL.
        // Match that schema in SQLite tests so TimestampBehavior remains enabled.
        $schema = $this->getTableLocator()->get('Forms')->getSchema();
        foreach (['modified', 'date_submitted', 'date_managed'] as $field) {
            $schema->setColumnType($field, 'datetime');
        }
    }

    public static function unauthorizedPatches(): array
    {
        $cases = [];
        foreach (['forms' => 'Forms', 'proposals' => 'Proposals'] as $endpoint => $table) {
            foreach (['draft', 'submitted'] as $state) {
                foreach ([[], ['state' => 'approved'], ['data' => '{"answer":"changed"}', 'note' => 'changed']] as $i => $payload) {
                    foreach ([false, true] as $supervisor) {
                        $cases["$endpoint/$state/$i/" . (int)$supervisor] = [$endpoint, $table, $state, $payload, $supervisor];
                    }
                }
            }
        }
        return $cases;
    }

    #[DataProvider('unauthorizedPatches')]
    public function testOtherStudentsAndSupervisorsCannotReadOrChangeRecords(
        string $endpoint,
        string $tableName,
        string $state,
        array $payload,
        bool $supervisor,
    ): void {
        $table = $this->getTableLocator()->get($tableName);
        $record = $table->get(1);
        $record->state = $state;
        $table->saveOrFail($record);
        $before = $table->get(1)->toArray();
        $logCount = $this->getTableLocator()->get('Logs')->find()->count();
        $users = $this->getTableLocator()->get('Users');
        $otherStudent = $users->get(3);
        $otherStudent->supervisor = $supervisor;
        $users->saveOrFail($otherStudent);
        $this->studentSession(3);

        $this->patchJson($endpoint, $payload);

        $this->assertResponseCode(403);
        $response = json_decode((string)$this->_response->getBody(), true);
        $this->assertNull($response['data']);
        $this->assertSame(403, $response['code']);
        $this->assertEquals($before, $table->get(1)->toArray());
        $this->assertSame($logCount, $this->getTableLocator()->get('Logs')->find()->count());
    }

    public static function privilegedStates(): array
    {
        return [
            ['forms', 'Forms', 'approved'], ['forms', 'Forms', 'rejected'],
            ['proposals', 'Proposals', 'approved'], ['proposals', 'Proposals', 'rejected'],
        ];
    }

    #[DataProvider('privilegedStates')]
    public function testDraftOwnersCannotApproveOrReject(string $endpoint, string $tableName, string $state): void
    {
        $table = $this->getTableLocator()->get($tableName);
        $before = $table->get(1)->toArray();
        $logCount = $this->getTableLocator()->get('Logs')->find()->count();
        $this->studentSession();

        $this->patchJson($endpoint, ['state' => $state, 'data' => '{"answer":"changed"}']);

        $this->assertResponseCode(403);
        $this->assertEquals($before, $table->get(1)->toArray());
        $this->assertSame($logCount, $this->getTableLocator()->get('Logs')->find()->count());
    }

    public static function studentTransitions(): array
    {
        return [
            ['forms', 'Forms', 'draft'], ['forms', 'Forms', 'submitted'],
            ['proposals', 'Proposals', 'draft'], ['proposals', 'Proposals', 'submitted'],
        ];
    }

    #[DataProvider('studentTransitions')]
    public function testOwnersCanSaveAndSubmitDrafts(string $endpoint, string $tableName, string $state): void
    {
        $this->studentSession();

        $this->patchJson($endpoint, ['state' => $state]);

        $this->assertResponseOk();
        $this->assertSame($state, $this->getTableLocator()->get($tableName)->get(1)->state);
    }

    public static function administrativeTransitions(): array
    {
        $cases = [];
        foreach (['forms' => 'Forms', 'proposals' => 'Proposals'] as $endpoint => $table) {
            foreach (['draft', 'submitted', 'approved', 'rejected'] as $state) {
                foreach ([false, true] as $bearer) {
                    $cases[] = [$endpoint, $table, $state, $bearer];
                }
            }
        }
        return $cases;
    }

    #[DataProvider('administrativeTransitions')]
    public function testAdministratorsAndBearerTokensRetainStateManagement(
        string $endpoint,
        string $tableName,
        string $state,
        bool $bearer,
    ): void {
        $table = $this->getTableLocator()->get($tableName);
        $record = $table->get(1);
        $record->state = 'submitted';
        $table->saveOrFail($record);
        $headers = [];
        if ($bearer) {
            Configure::write('AdminToken', ['token' => 'record-security-token', 'username' => 'giovanni.blu']);
            $headers['Authorization'] = 'Bearer record-security-token';
        } else {
            $this->adminSession();
        }

        try {
            $this->patchJson($endpoint, ['state' => $state], $headers);

            $this->assertResponseOk();
            $saved = $table->get(1);
            $this->assertSame($state, $saved->state);
            if ($tableName === 'Proposals' && $state === 'approved') {
                $this->assertNotNull($saved->approved_date);
            }
            if ($tableName === 'Proposals' && $state === 'rejected') {
                $this->assertNull($saved->approved_date);
            }
        } finally {
            Configure::delete('AdminToken');
        }
    }

    public static function nonDraftRecords(): array
    {
        $cases = [];
        foreach (['forms' => 'Forms', 'proposals' => 'Proposals'] as $endpoint => $table) {
            foreach (['submitted', 'approved', 'rejected'] as $state) {
                $cases[] = [$endpoint, $table, $state];
            }
        }
        return $cases;
    }

    #[DataProvider('nonDraftRecords')]
    public function testOwnersCannotReopenNonDraftRecords(string $endpoint, string $tableName, string $state): void
    {
        $table = $this->getTableLocator()->get($tableName);
        $record = $table->get(1);
        $record->state = $state;
        $table->saveOrFail($record);
        $this->studentSession();

        $this->patchJson($endpoint, ['state' => 'draft']);

        $this->assertResponseCode(403);
        $this->assertSame($state, $table->get(1)->state);
    }

    public static function recordEndpoints(): array
    {
        return [['forms', 'Forms'], ['proposals', 'Proposals']];
    }

    #[DataProvider('recordEndpoints')]
    public function testStateChangeCannotUnlockDataInSamePatch(string $endpoint, string $tableName): void
    {
        $table = $this->getTableLocator()->get($tableName);
        $record = $table->get(1);
        $record->state = 'submitted';
        $table->saveOrFail($record);
        $before = $table->get(1)->toArray();
        $this->adminSession();

        $this->patchJson($endpoint, ['state' => 'draft', 'data' => '{"answer":"changed"}', 'note' => 'changed']);

        $this->assertResponseCode(403);
        $this->assertEquals($before, $table->get(1)->toArray());
    }

    #[DataProvider('recordEndpoints')]
    public function testInvalidStatesAreRejectedEvenForAdministrators(string $endpoint, string $tableName): void
    {
        $this->adminSession();
        $before = $this->getTableLocator()->get($tableName)->get(1)->toArray();

        $this->patchJson($endpoint, ['data' => '{"answer":"changed"}', 'state' => 'invalid']);

        $this->assertResponseCode(400);
        $this->assertEquals($before, $this->getTableLocator()->get($tableName)->get(1)->toArray());
    }

    public function testStudentCanSubmitFormDataRegardlessOfFieldOrder(): void
    {
        $this->studentSession();

        $this->patchJson('forms', ['state' => 'submitted', 'data' => '{"answer":"updated"}']);

        $this->assertResponseOk();
        $saved = $this->getTableLocator()->get('Forms')->get(1);
        $this->assertSame('submitted', $saved->state);
        $this->assertSame('{"answer":"updated"}', $saved->data);
    }

    public function testProfileDoesNotExposeDocumentOwnersPassword(): void
    {
        $users = $this->getTableLocator()->get('Users');
        $admin = $users->get(2);
        $admin->password = 'admin-secret-for-regression-test';
        $users->saveOrFail($admin);
        $documents = $this->getTableLocator()->get('Documents');
        $document = $documents->get(1);
        $document->owner_id = 2;
        $documents->saveOrFail($document);
        // Only administrators see the documents attached to a user
        $this->adminSession();

        $this->get('/api/v1/users/1');

        $this->assertResponseOk();
        $data = json_decode((string)$this->_response->getBody(), true)['data'];
        $this->assertSame(2, $data['documents'][0]['owner']['id']);
        $this->assertArrayNotHasKey('password', $data);
        $this->assertArrayNotHasKey('password', $data['documents'][0]['owner']);
        $this->assertArrayNotHasKey('password', $data['documents'][0]['user']);
        $this->assertStringNotContainsString($admin->password, (string)$this->_response->getBody());
    }

    public function testFormAttachmentsDoNotExposeUploadersPassword(): void
    {
        $users = $this->getTableLocator()->get('Users');
        $admin = $users->get(2);
        $admin->password = 'attachment-uploader-secret';
        $users->saveOrFail($admin);
        $attachments = $this->getTableLocator()->get('FormAttachments');
        $attachment = $attachments->newEmptyEntity();
        $attachment->user_id = 2;
        $attachment->form_id = 1;
        $attachment->filename = 'review.txt';
        $attachment->mimetype = 'text/plain';
        $attachments->saveOrFail($attachment);
        $this->studentSession();

        $this->get('/api/v1/form_attachments?form_id=1');

        $this->assertResponseOk();
        $data = json_decode((string)$this->_response->getBody(), true)['data'];
        $this->assertSame(2, $data[0]['user']['id']);
        $this->assertArrayNotHasKey('password', $data[0]['user']);
        $this->assertStringNotContainsString($admin->password, (string)$this->_response->getBody());
    }

    private function patchJson(string $endpoint, array $payload, array $headers = []): void
    {
        $token = 'record-security-csrf-token';
        $this->session(['csrfToken' => $token]);
        $this->configRequest(['headers' => $headers + [
            'Content-Type' => 'application/json',
            'X-CSRF-Token' => $token,
        ]]);
        $this->patch('/api/v1/' . $endpoint . '/1', json_encode((object)$payload, JSON_THROW_ON_ERROR));
    }
}
