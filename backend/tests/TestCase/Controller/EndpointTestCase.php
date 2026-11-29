<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use Cake\Core\Configure;
use Cake\I18n\DateTime;
use Cake\TestSuite\EmailTrait;

/**
 * HTTP tests with deliberately distinguishable actors and records.
 * Existing fixture-based tests retain their original data.
 */
abstract class EndpointTestCase extends MyIntegrationTestCase
{
    use EmailTrait;

    public array $fixtures = [
        'app.Users', 'app.Degrees', 'app.Curricula', 'app.Exams', 'app.Groups',
        'app.ExamsGroups', 'app.Tags', 'app.TagsExams', 'app.CompulsoryExams',
        'app.CompulsoryGroups', 'app.FreeChoiceExams', 'app.Proposals',
        'app.ChosenExams', 'app.ChosenFreeChoiceExams', 'app.ProposalAuths',
        'app.Attachments', 'app.FormTemplates', 'app.Forms', 'app.FormAttachments',
        'app.Documents', 'app.Settings', 'app.DegreeSessions', 'app.ThesisDefenses',
        'app.ThesisDefenseAdvisors', 'app.ThesisDefenseAttachments', 'app.Logs', 'app.FormAuths',
    ];

    private mixed $previousAdminToken;
    private mixed $previousDebug;
    private array $actorHeaders = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->previousAdminToken = Configure::read('AdminToken');
        $this->previousDebug = Configure::read('debug');
        Configure::write('debug', false);
        Configure::write('AdminToken', ['token' => 'endpoint-test-token', 'username' => 'alice.verdi']);
        DateTime::setTestNow(new DateTime('2026-06-01 12:00:00', 'UTC'));

        // A MySQL-only migration changes these types; preserve TimestampBehavior on SQLite too.
        $forms = $this->getTableLocator()->get('Forms');
        foreach (['modified', 'date_submitted', 'date_managed'] as $field) {
            $forms->getSchema()->setColumnType($field, 'datetime');
        }
        $this->copyRecord('Users', 3, ['id' => 4, 'username' => 'supervisor.test', 'supervisor' => true,
            'name' => 'Supervisor Test', 'givenname' => 'SUPERVISOR', 'surname' => 'TEST',
            'email' => 'supervisor@example.test', 'number' => '400004']);
        $this->getTableLocator()->get('Users')->updateAll(['password' => 'sentinel-password-hash'], []);
        $this->getTableLocator()->get('Degrees')->updateAll(['name' => 'Mathematics'], ['id' => 1]);
        $this->copyRecord('Degrees', 1, ['id' => 2, 'name' => 'Physics', 'enabled' => false]);
        $this->getTableLocator()->get('Curricula')->updateAll(['name' => 'Algebra'], ['id' => 1]);
        $this->copyRecord('Curricula', 1, ['id' => 2, 'name' => 'Analysis', 'degree_id' => 2]);
        $this->seed('Exams', ['id' => 1, 'name' => 'Geometry', 'code' => 'GEO', 'credits' => 6, 'sector' => 'MAT/03']);
        $this->getTableLocator()->get('FormTemplates')->updateAll(
            ['name' => 'Enabled request', 'text' => '<p>{{answer}}</p>'], ['id' => 1]
        );
        $this->copyRecord('FormTemplates', 1, ['id' => 2, 'name' => 'Hidden request', 'enabled' => false]);
        $forms->updateAll(['data' => '{"answer":"owner draft"}', 'template_text' => '<p>{{answer}}</p>'], ['id' => 1]);
        foreach ([2 => [3, 'draft'], 3 => [1, 'submitted'], 4 => [1, 'approved'], 5 => [1, 'rejected']] as $id => [$user, $state]) {
            $this->copyRecord('Forms', 1, ['id' => $id, 'user_id' => $user, 'state' => $state,
                'data' => json_encode(['answer' => "form $id"])]);
            $this->copyRecord('Proposals', 1, ['id' => $id, 'user_id' => $user, 'state' => $state]);
        }
        // Legacy fixture streams are reused across data-provider cases; seed stable bytes explicitly.
        $this->getTableLocator()->get('Attachments')->updateAll(
            ['created' => '2026-06-01 10:00:00', 'data' => 'proposal file 1'], []
        );
        foreach ([1 => 1, 2 => 2] as $id => $form) {
            $this->seed('FormAttachments', ['id' => $id, 'form_id' => $form, 'user_id' => $id === 1 ? 1 : 3,
                'filename' => "form-$id.txt", 'mimetype' => 'text/plain', 'data' => "form file $id", 'comment' => "comment $id"]);
        }
        $this->getTableLocator()->get('Documents')->updateAll(
            ['filename' => 'owner.txt', 'mimetype' => 'text/plain', 'data' => 'owner document', 'comment' => 'Owner document'], ['id' => 1]
        );
        $this->copyRecord('Documents', 1, ['id' => 2, 'owner_id' => 2, 'user_id' => 3,
            'filename' => 'other.txt', 'data' => 'other document', 'comment' => 'Other document']);
        $this->seed('DegreeSessions', ['id' => 1, 'type' => 'bachelor', 'name' => 'June session', 'start_date' => '2026-06-15']);
        foreach ([1 => 1, 2 => 3] as $id => $user) {
            $this->seed('ThesisDefenses', ['id' => $id, 'user_id' => $user, 'degree_session_id' => 1,
                'title' => "Thesis $id", 'state' => 'submitted', 'enrollment_year' => 2022,
                'submitted_at' => new DateTime('2026-05-01 12:00:00')]);
            $this->seed('ThesisDefenseAdvisors', ['id' => $id, 'thesis_defense_id' => $id,
                'name' => "Advisor $id", 'email' => "advisor$id@example.test"]);
            $this->seed('ThesisDefenseAttachments', ['id' => $id, 'thesis_defense_id' => $id,
                'filename' => "thesis-$id.txt", 'mimetype' => 'text/plain', 'data' => "thesis file $id"]);
        }
        $this->seed('Logs', ['id' => 1, 'user_id' => 1, 'external_type' => 'proposal', 'external_id' => 1,
            'timestamp' => new DateTime('2026-05-01 12:00:00'), 'action' => 'fixture', 'detail' => '{}']);
    }

    public function tearDown(): void
    {
        DateTime::setTestNow();
        Configure::write('AdminToken', $this->previousAdminToken);
        Configure::write('debug', $this->previousDebug);
        parent::tearDown();
    }

    protected function seed(string $name, array $fields): void
    {
        $table = $this->getTableLocator()->get($name);
        $entity = $table->newEmptyEntity();
        foreach ($fields as $field => $value) {
            $entity->set($field, $value);
        }
        $table->saveOrFail($entity);
    }

    protected function copyRecord(string $name, int $source, array $overrides): void
    {
        $table = $this->getTableLocator()->get($name);
        $fields = $table->get($source)->extract($table->getSchema()->columns());
        // Copy identities without feeding stored password hashes through the password setter.
        if ($name === 'Users') {
            unset($fields['password']);
        }
        $this->seed($name, $overrides + $fields);
    }

    protected function asActor(string $actor): void
    {
        $this->actorHeaders = [];
        if ($actor === 'anonymous') {
            return;
        }
        if ($actor === 'bearer') {
            $this->actorHeaders = ['Authorization' => 'Bearer endpoint-test-token'];
            return;
        }
        $ids = ['owner' => 1, 'other' => 3, 'admin' => 2, 'supervisor' => 4];
        $this->session(['Auth' => $this->getTableLocator()->get('Users')->get($ids[$actor])]);
    }

    protected function api(string $method, string $path, mixed $payload = null): void
    {
        $headers = $this->actorHeaders + ['Accept' => 'application/json', 'Content-Type' => 'application/json'];
        if (!in_array($method, ['get', 'head'], true) && $this->actorHeaders === []) {
            $token = base64_encode(str_repeat('c', 32));
            $this->session(['csrfToken' => $token]);
            $headers['X-CSRF-Token'] = $token;
        }
        $this->configRequest(['headers' => $headers]);
        $this->{$method}('/api/v1/' . $path, $payload === null ? [] : json_encode($payload, JSON_THROW_ON_ERROR));
    }

    protected function apiResponse(int $status = 200): array
    {
        $this->assertResponseCode($status, substr(strip_tags((string)$this->_response->getBody()), 0, 2000));
        $this->assertStringContainsString('application/json', $this->_response->getHeaderLine('Content-Type'));
        $response = json_decode((string)$this->_response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        foreach (['data', 'code', 'message', 'pagination'] as $key) {
            $this->assertArrayHasKey($key, $response);
        }
        $this->assertSame($status, $response['code']);
        $this->assertNoPassword($response);

        return $response;
    }

    protected function assertNoPassword(array $data): void
    {
        $this->assertArrayNotHasKey('password', $data);
        foreach ($data as $value) {
            if (is_array($value)) {
                $this->assertNoPassword($value);
            }
        }
        $this->assertStringNotContainsString('sentinel-password-hash', json_encode($data));
    }

    protected function recordIds(array $rows): array
    {
        return array_map('intval', array_column($rows, 'id'));
    }

    protected function snapshot(array $tables): array
    {
        $snapshot = [];
        foreach ($tables as $name) {
            $table = $this->getTableLocator()->get($name);
            $finder = in_array($name, ['Documents', 'Attachments'], true) ? 'withData' : 'all';
            $order = array_fill_keys((array)$table->getPrimaryKey(), 'ASC');
            $rows = $table->find($finder)->orderBy($order)->all();
            $snapshot[$name] = [];
            foreach ($rows as $row) {
                $fields = $row->extract($table->getSchema()->columns());
                foreach ($fields as &$value) {
                    if (is_resource($value)) {
                        $value = stream_get_contents($value);
                    }
                }
                unset($value);
                $snapshot[$name][] = $fields;
            }
        }

        return $snapshot;
    }
}
