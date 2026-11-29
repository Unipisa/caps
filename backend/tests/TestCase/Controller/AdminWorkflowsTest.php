<?php
declare(strict_types=1);
namespace App\Test\TestCase\Controller;

use PHPUnit\Framework\Attributes\DataProvider;

class AdminWorkflowsTest extends EndpointTestCase
{
    public static function catalogueEdits(): array
    {
        $cases = [];
        foreach (['degrees' => 'Degrees', 'curricula' => 'Curricula', 'exams' => 'Exams', 'groups' => 'Groups',
            'form-templates' => 'FormTemplates', 'degree-sessions' => 'DegreeSessions'] as $path => $table) {
            foreach (['owner', 'supervisor', 'admin'] as $actor) {
                $cases["$path/$actor"] = [$path, $table, $actor];
            }
        }
        return $cases;
    }

    #[DataProvider('catalogueEdits')]
    public function testCatalogueEditingRequiresAdminAndPersistsData(string $path, string $table, string $actor): void
    {
        $this->asActor($actor);
        $this->enableCsrfToken();
        $before = $this->snapshot([$table, 'Logs']);
        $this->post("/$path/edit/1", ['name' => 'Updated catalogue name']);
        if ($actor !== 'admin') {
            $this->assertResponseCode(403);
            $this->assertEquals($before, $this->snapshot([$table, 'Logs']));
        } else {
            $this->assertRedirect();
            $this->assertSame('Updated catalogue name', $this->getTableLocator()->get($table)->get(1)->name);
        }
        $this->assertMailCount(0);
    }

    public static function catalogueCreation(): array
    {
        return [['degrees', 'Degrees'], ['curricula', 'Curricula'], ['exams', 'Exams'], ['groups', 'Groups'],
            ['form-templates', 'FormTemplates'], ['degree-sessions', 'DegreeSessions']];
    }

    #[DataProvider('catalogueCreation')]
    public function testCatalogueCreationReturnsTheCreatedRecord(string $path, string $tableName): void
    {
        $this->asActor('admin');
        $this->enableCsrfToken();
        $table = $this->getTableLocator()->get($tableName);
        $payload = $table->get(1)->extract($table->getSchema()->columns());
        unset($payload['id'], $payload['created'], $payload['modified']);
        $payload['name'] = 'New catalogue entry';
        if ($tableName === 'Exams') {
            $payload['code'] = 'NEW';
        }
        foreach ($payload as &$value) {
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d');
            }
        }
        unset($value);
        $count = $table->find()->count();
        $this->post("/$path/edit", $payload);
        $this->assertRedirect();
        $this->assertSame($count + 1, $table->find()->count());
        $new = $table->find()->where(['name' => 'New catalogue entry'])->firstOrFail();
        $this->assertNotSame(1, $new->id);
    }

    public static function restrictedPages(): array
    {
        $cases = [];
        foreach (['/users', '/forms', '/degree-sessions', '/degree-sessions/edit/1', '/thesis-defenses',
            '/thesis-defenses/manage/1', '/form-templates/edit/1'] as $path) {
            foreach (['anonymous', 'owner', 'supervisor', 'admin'] as $actor) {
                $cases["$path/$actor"] = [$path, $actor];
            }
        }
        return $cases;
    }

    #[DataProvider('restrictedPages')]
    public function testAdministrativePagesEnforceRole(string $path, string $actor): void
    {
        $this->asActor($actor);
        $this->get($path);
        if ($actor === 'anonymous') {
            $this->assertRedirectContains('/?redirect=');
        } else {
            $this->assertResponseCode($actor === 'admin' ? 200 : 403);
        }
    }

    public static function roleChanges(): array
    {
        $cases = [];
        foreach (['set_admin', 'clear_admin', 'set_supervisor', 'clear_supervisor'] as $action) {
            foreach (['owner', 'supervisor', 'admin'] as $actor) {
                $cases["$action/$actor"] = [$action, $actor];
            }
        }
        return $cases;
    }

    #[DataProvider('roleChanges')]
    public function testOnlyAdminsCanChangeUserRoles(string $action, string $actor): void
    {
        $table = $this->getTableLocator()->get('Users');
        $field = str_contains($action, 'supervisor') ? 'supervisor' : 'admin';
        $enable = str_starts_with($action, 'set_');
        $table->updateAll([$field => !$enable], ['id' => 3]);
        $this->asActor($actor);
        $before = $this->snapshot(['Users', 'Logs']);
        $this->enableCsrfToken();
        $this->post('/users', [$action => 1, 'selection' => [3]]);
        if ($actor !== 'admin') {
            $this->assertResponseCode(403);
            $this->assertEquals($before, $this->snapshot(['Users', 'Logs']));
        } else {
            $this->assertRedirect('/users');
            $this->assertSame($enable, $table->get(3)->get($field));
            $this->assertTrue($table->get(2)->admin);
        }
    }

    public function testAdminCannotRemoveOwnAdministratorRole(): void
    {
        $this->asActor('admin');
        $this->enableCsrfToken();
        $this->post('/users', ['clear_admin' => 1, 'selection' => [2]]);
        $this->assertRedirect('/users');
        $this->assertTrue($this->getTableLocator()->get('Users')->get(2)->admin);
    }

    public static function thesisManagement(): array
    {
        return [['owner', false], ['supervisor', false], ['admin', true]];
    }

    #[DataProvider('thesisManagement')]
    public function testThesisManagementUpdatesOnlyAllowedFields(string $actor, bool $allowed): void
    {
        $this->asActor($actor);
        $this->enableCsrfToken();
        $before = $this->snapshot(['ThesisDefenses', 'ThesisDefenseAdvisors', 'Logs']);
        $this->post('/thesis-defenses/manage/1', ['state' => 'approved', 'venue' => 'Room B', 'title' => 'forged', 'user_id' => 3]);
        if (!$allowed) {
            $this->assertResponseCode(403);
            $this->assertEquals($before, $this->snapshot(['ThesisDefenses', 'ThesisDefenseAdvisors', 'Logs']));
        } else {
            $this->assertRedirect('/thesis-defenses');
            $defense = $this->getTableLocator()->get('ThesisDefenses')->get(1);
            $this->assertSame('approved', $defense->state);
            $this->assertSame('Room B', $defense->venue);
            $this->assertSame('Thesis 1', $defense->title);
            $this->assertSame(1, $defense->user_id);
        }
        $this->assertMailCount(0);
    }

    public function testAdminUserExportOmitsPasswordHashes(): void
    {
        $this->asActor('admin');
        $this->get('/users/index.json');
        $this->assertResponseOk();
        $data = json_decode((string)$this->_response->getBody(), true)['users'];
        $this->assertNoPassword($data);
        $this->assertSame([1, 2, 3, 4], $this->recordIds($data));
    }
    public static function curriculumLinks(): array
    {
        $cases = [];
        foreach (['compulsory-exams' => 'CompulsoryExams', 'compulsory-groups' => 'CompulsoryGroups', 'free-choice-exams' => 'FreeChoiceExams'] as $path => $table) {
            foreach (['owner', 'supervisor', 'admin'] as $actor) {
                $cases["$path/$actor"] = [$path, $table, $actor];
            }
        }
        return $cases;
    }

    #[DataProvider('curriculumLinks')]
    public function testCurriculumLinksCanOnlyBeAddedAndDeletedByAdmin(string $path, string $tableName, string $actor): void
    {
        $this->asActor($actor);
        $this->enableCsrfToken();
        $before = $this->snapshot([$tableName, 'Curricula', 'Logs']);
        $this->post("/$path/admin-add", ['curriculum_id' => 1, 'exam_id' => 1, 'group_id' => 1, 'year' => 1, 'position' => 1]);
        $table = $this->getTableLocator()->get($tableName);
        if ($actor !== 'admin') {
            $this->assertResponseCode(403);
            $this->assertEquals($before, $this->snapshot([$tableName, 'Curricula', 'Logs']));
            return;
        }
        $this->assertRedirect('/curricula/edit/1');
        $row = $table->find()->orderBy(['id' => 'DESC'])->firstOrFail();
        $this->assertSame(1, $row->curriculum_id);
        $this->assertSame(1, $row->year);
        $this->post("/$path/delete/" . $row->id);
        $this->assertRedirect('/curricula/edit/1');
        $this->assertFalse($table->exists(['id' => $row->id]));
    }

    public static function selectedExports(): array
    {
        return [['degrees', 'degrees'], ['curricula', 'curricula'], ['exams', 'exams'], ['groups', null], ['forms', null]];
    }

    #[DataProvider('selectedExports')]
    public function testJsonExportsRespectSelection(string $path, ?string $key): void
    {
        $this->asActor('admin');
        $this->get("/$path/index.json?selection[]=1");
        $this->assertResponseOk();
        $data = json_decode((string)$this->_response->getBody(), true);
        $this->assertSame([1], $this->recordIds($key === null ? $data : $data[$key]));
        $this->assertNoPassword($data);
        $this->get("/$path/index.json?selection[]=bad");
        $this->assertResponseCode(400);
    }

    public static function bulkProposalActions(): array
    {
        $cases = [];
        foreach (['approve' => 'approved', 'reject' => 'rejected', 'resubmit' => 'submitted', 'redraft' => 'draft', 'delete' => null] as $action => $state) {
            foreach (['owner', 'supervisor', 'admin'] as $actor) {
                $cases["$action/$actor"] = [$action, $state, $actor];
            }
        }
        return $cases;
    }

    #[DataProvider('bulkProposalActions')]
    public function testBulkProposalActionsAreAdminOnlyAndAffectOnlySelection(string $action, ?string $state, string $actor): void
    {
        $this->asActor($actor);
        $before = $this->snapshot(['Proposals', 'Logs']);
        $other = $this->getTableLocator()->get('Proposals')->get(2)->toArray();
        $this->enableCsrfToken();
        $this->post('/proposals', [$action => 1, 'selection' => [3]]);
        if ($actor !== 'admin') {
            $this->assertResponseCode(403);
            $this->assertEquals($before, $this->snapshot(['Proposals', 'Logs']));
            $this->assertMailCount(0);
            return;
        }
        $this->assertRedirect();
        $table = $this->getTableLocator()->get('Proposals');
        if ($state === null) {
            $this->assertFalse($table->exists(['id' => 3]));
        } else {
            $this->assertSame($state, $table->get(3)->state);
        }
        $this->assertEquals($other, $table->get(2)->toArray());
        $this->assertMailCount(in_array($action, ['approve', 'reject'], true) ? 1 : 0);
    }

    #[DataProvider('curriculumLinks')]
    public function testCurriculumLinkDeletionIsAdminOnly(string $path, string $tableName, string $actor): void
    {
        $fields = ['id' => 99, 'curriculum_id' => 1, 'year' => 1, 'position' => 1];
        $fields[$tableName === 'CompulsoryExams' ? 'exam_id' : 'group_id'] = 1;
        $this->seed($tableName, $fields);
        $this->asActor($actor);
        $before = $this->snapshot([$tableName, 'Curricula', 'Logs']);
        $this->enableCsrfToken();
        $this->post("/$path/delete/99");
        if ($actor === 'admin') {
            $this->assertRedirect('/curricula/edit/1');
            $this->assertFalse($this->getTableLocator()->get($tableName)->exists(['id' => 99]));
        } else {
            $this->assertResponseCode(403);
            $this->assertEquals($before, $this->snapshot([$tableName, 'Curricula', 'Logs']));
        }
    }

}
