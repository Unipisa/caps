<?php
declare(strict_types=1);
namespace App\Test\Database;

use App\Test\TestCase\Controller\MyIntegrationTestCase;
use Cake\Database\Driver\Mysql;
use Cake\Datasource\ConnectionManager;

/**
 * Run explicitly with --testsuite database against the isolated MySQL test database.
 * These fixtures avoid the legacy overlong catalogue strings used in SQLite tests.
 */
class MySqlApiQueryTest extends MyIntegrationTestCase
{
    public array $fixtures = ['app.Users', 'app.Forms', 'app.FormTemplates', 'app.Settings', 'app.DegreeSessions'];

    public function testJsonDateFilteringAndOwnershipOnMySql(): void
    {
        $this->assertInstanceOf(Mysql::class, ConnectionManager::get('test')->getDriver());
        $forms = $this->getTableLocator()->get('Forms');
        $forms->updateAll(['data' => ['data' => '2026-06-15', 'answer' => 'first']], ['id' => 1]);
        $base = $forms->get(1)->extract($forms->getSchema()->columns());
        foreach ([
            2 => [1, ['data' => '2026-06-16']],
            3 => [3, ['data' => '2026-06-15', 'answer' => 'private']],
            4 => [1, '{"data":"2026-06-15","answer":"legacy encoded"}'],
        ] as $id => [$user, $data]) {
            $row = $forms->newEmptyEntity();
            foreach (['id' => $id, 'user_id' => $user, 'data' => $data] + $base as $field => $value) {
                $row->set($field, $value);
            }
            $forms->saveOrFail($row);
        }
        $this->studentSession();
        $this->get('/api/v1/forms?user_id=1&data__data=2026-06-15');
        $this->assertResponseOk();
        $response = json_decode((string)$this->_response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $ids = array_column($response['data'], 'id');
        sort($ids);
        $this->assertSame([1, 4], $ids);
        $this->assertSame(2, $response['pagination']['total']);
        $this->assertResponseNotContains('private');
        foreach ([1 => 'first', 4 => 'legacy encoded'] as $id => $answer) {
            $this->get('/api/v1/forms/' . $id);
            $this->assertResponseOk();
            $form = json_decode((string)$this->_response->getBody(), true)['data'];
            $this->assertSame(['data' => '2026-06-15', 'answer' => $answer], $form['data']);
        }

        $this->get('/api/v1/forms?user_id=1&data__data=2026-06-17');
        $this->assertResponseOk();
        $this->assertSame([], json_decode((string)$this->_response->getBody(), true)['data']);
        $this->get('/api/v1/forms?user_id=1&data__data=2026-02-31');
        $this->assertResponseCode(400);
    }
}
