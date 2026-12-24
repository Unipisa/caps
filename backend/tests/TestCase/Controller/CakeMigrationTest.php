<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Caps\Utils;
use App\Model\Entity\Degree;
use App\Model\Entity\Form;
use Cake\Core\Configure;
use Cake\Datasource\EntityInterface;
use Cake\Event\EventInterface;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Regression tests for code that relied on methods removed from recent CakePHP versions.
 */
class CakeMigrationTest extends MyIntegrationTestCase
{
    public array $fixtures = [
        'app.Users', 'app.Settings', 'app.Degrees', 'app.Curricula', 'app.Groups', 'app.Exams',
        'app.ExamsGroups', 'app.Tags', 'app.TagsExams', 'app.CompulsoryGroups', 'app.CompulsoryExams',
        'app.FreeChoiceExams', 'app.Forms', 'app.FormTemplates', 'app.Proposals', 'app.Logs',
    ];

    public function setUp(): void
    {
        parent::setUp();

        // A later migration changes these columns to datetime only on MySQL, see RecordSecurityTest
        $schema = $this->getTableLocator()->get('Forms')->getSchema();
        foreach (['modified', 'date_submitted', 'date_managed'] as $field) {
            $schema->setColumnType($field, 'datetime');
        }
    }

    private function create(string $table, array $data): EntityInterface
    {
        $table = $this->getTableLocator()->get($table);
        $entity = $table->newEmptyEntity();
        foreach ($data as $field => $value) {
            $entity->set($field, $value);
        }

        return $table->saveOrFail($entity);
    }

    /** Create a degree with one record for each kind of children. */
    private function degree(): array
    {
        $degree = $this->create('Degrees', [
            'name' => 'Matematica', 'academic_year' => 2024, 'years' => 3, 'enabled' => true, 'enable_sharing' => 1,
        ]);
        $exam = $this->create('Exams', ['name' => 'Algebra', 'code' => 'A1', 'sector' => 'MAT/02', 'credits' => 6]);
        $group = $this->create('Groups', ['name' => 'G', 'degree_id' => $degree->id]);
        $this->getTableLocator()->get('Groups')->Exams->link($group, [$exam]);
        $curriculum = $this->create('Curricula', [
            'name' => 'C', 'degree_id' => $degree->id, 'notes' => '', 'credits_per_year' => '60,50,70',
        ]);
        $row = ['curriculum_id' => $curriculum->id, 'year' => 1, 'position' => 1];
        $compulsoryGroup = $this->create('CompulsoryGroups', $row + ['group_id' => $group->id]);
        $compulsoryExam = $this->create('CompulsoryExams', $row + ['exam_id' => $exam->id]);
        $this->create('FreeChoiceExams', $row + ['group_id' => $group->id]);
        $this->create('FreeChoiceExams', $row + ['group_id' => null]);
        $degrees = $this->getTableLocator()->get('Degrees');
        $degrees->updateAll(['default_group_id' => $group->id], ['id' => $degree->id]);

        return [$degree->id, $exam->id, $compulsoryGroup->id, $compulsoryExam->id];
    }

    private function load(array $conditions): array
    {
        return $this->getTableLocator()->get('Degrees')->find()->where($conditions)->contain([
            'Groups.Exams', 'Curricula.CompulsoryGroups', 'Curricula.CompulsoryExams', 'Curricula.FreeChoiceExams',
        ])->firstOrFail()->toArray();
    }

    private function postAsAdmin(string $url, array $data = []): void
    {
        $this->adminSession();
        $this->enableCsrfToken();
        $this->enableRetainFlashMessages();
        $this->post($url, $data);
    }

    private function flash(): string
    {
        return implode("\n", array_column($this->_flashMessages['flash'] ?? [], 'message'));
    }

    /** Make deletions or saves on a table fail. */
    private function refuse(string $table, string $event): void
    {
        $this->getTableLocator()->get($table)->getEventManager()->on($event, function (EventInterface $event) {
            $event->stopPropagation();
            $event->setResult(false);
        });
    }

    public function testCloneDegreeCreatesIndependentCopy(): void
    {
        [$id, $examId] = $this->degree();
        $before = $this->load(['Degrees.id' => $id]);

        $this->postAsAdmin('/degrees', ['clone' => '1', 'year' => '2030', 'selection' => [$id]]);

        $this->assertRedirect('/degrees');
        $this->assertEquals($before, $this->load(['Degrees.id' => $id]));

        $copy = $this->load(['Degrees.academic_year' => 2030]);
        $this->assertNotSame($id, $copy['id']);
        $this->assertSame('Matematica', $copy['name']);
        $this->assertFalse($copy['enabled']);
        $this->assertCount(1, $copy['groups']);
        $group = $copy['groups'][0];
        $this->assertNotSame($before['groups'][0]['id'], $group['id']);
        $this->assertSame([$examId], array_column($group['exams'], 'id'));
        $this->assertSame($group['id'], $copy['default_group_id']);

        $this->assertCount(1, $copy['curricula']);
        $curriculum = $copy['curricula'][0];
        $this->assertNotSame($before['curricula'][0]['id'], $curriculum['id']);
        $this->assertSame('60,50,70', $curriculum['credits_per_year']);
        $this->assertSame([$group['id']], array_column($curriculum['compulsory_groups'], 'group_id'));
        $this->assertSame([$examId], array_column($curriculum['compulsory_exams'], 'exam_id'));
        $this->assertEqualsCanonicalizing(
            [$group['id'], null],
            array_column($curriculum['free_choice_exams'], 'group_id')
        );
    }

    public function testStudentsSeeEnabledFormTemplatesOnly(): void
    {
        $templates = $this->getTableLocator()->get('FormTemplates');
        $templates->updateAll(['enabled' => true], ['id' => 1]);
        $this->studentSession();
        $this->get('/form-templates/view/1');
        $this->assertResponseOk();

        $templates->updateAll(['enabled' => false], ['id' => 1]);
        $this->get('/form-templates/view/1');
        $this->assertResponseCode(404);

        $this->adminSession();
        $this->get('/form-templates/view/1');
        $this->assertResponseOk();
    }

    public function testInvalidExamUploadReportsErrors(): void
    {
        $count = $this->getTableLocator()->get('Exams')->find()->count();
        $this->postAsAdmin('/exams', ['payload' => json_encode([
            ['name' => 'Bad', 'code' => 'B', 'sector' => 'M', 'credits' => 'x'],
        ])]);

        $this->assertRedirect('/exams');
        $this->assertStringContainsString('credits', $this->flash());
        $this->assertSame($count, $this->getTableLocator()->get('Exams')->find()->count());
    }

    public static function failingSaves(): array
    {
        return [
            ['Curricula', '/curricula/edit', ['name' => 'x', 'degree_id' => 1], 'curriculum non aggiornato'],
            ['FormTemplates', '/form-templates/edit', ['name' => 'x', 'text' => 'x'], 'modulo non aggiornato'],
            ['Groups', '/groups/edit', ['name' => 'x', 'degree_id' => 1], 'gruppo non creato'],
        ];
    }

    #[DataProvider('failingSaves')]
    public function testFailedSavesShowTheFormAgain(string $table, string $url, array $data, string $message): void
    {
        $this->refuse($table, 'Model.beforeSave');
        $this->postAsAdmin($url, $data);

        $this->assertResponseOk();
        $this->assertResponseContains($message);
    }

    public function testInvalidFormReportsErrors(): void
    {
        $this->refuse('Forms', 'Model.beforeSave');
        $this->studentSession();
        $this->enableCsrfToken();
        $this->post('/forms/edit', ['form_template_id' => 1, 'data' => '{}', 'action' => 'save']);

        $this->assertResponseCode(302);
    }

    public function testFailedDeletionsReportErrors(): void
    {
        [, , $groupId, $examId] = $this->degree();
        foreach (['CompulsoryGroups' => $groupId, 'CompulsoryExams' => $examId] as $table => $id) {
            $this->refuse($table, 'Model.beforeDelete');
            $url = $table === 'CompulsoryGroups' ? '/compulsory-groups' : '/compulsory-exams';
            $this->postAsAdmin("$url/delete/$id");
            $this->assertResponseCode(302);
            $this->assertStringContainsString('Cancellazione non riuscita', $this->flash());
            $this->assertTrue($this->getTableLocator()->get($table)->exists(['id' => $id]));
        }

        $unused = $this->create('Curricula', [
            'name' => 'U', 'degree_id' => 1, 'notes' => '', 'credits_per_year' => '60',
        ]);
        $this->refuse('Curricula', 'Model.beforeDelete');
        $this->postAsAdmin('/curricula/delete/' . $unused->id);
        $this->assertStringContainsString('Cancellazione del curriculum non riuscita', $this->flash());
    }

    public function testErrorsAreFlattened(): void
    {
        $this->assertSame("a\nb", Utils::error_to_string(['x' => ['r' => 'a'], 'y' => [0 => ['z' => ['r' => 'b']]]]));
        $this->assertSame('', Utils::error_to_string([]));
    }

    /** With debug enabled the warnings are printed before the response, and break the JSON. */
    public function testApiDoesNotRaiseDeprecations(): void
    {
        [$degreeId] = $this->degree();
        $curriculum = $this->getTableLocator()->get('Curricula')->find()->where(['degree_id' => $degreeId])->firstOrFail();
        $proposal = $this->create('Proposals', [
            'user_id' => 1, 'curriculum_id' => $curriculum->id, 'state' => 'submitted',
        ]);
        $form = $this->create('Forms', [
            'user_id' => 1, 'form_template_id' => 1, 'state' => 'submitted', 'data' => '{}', 'template_text' => '',
        ]);
        $this->adminSession();

        $errorConfig = Configure::read('Error');
        Configure::write('Error.errorLevel', E_ALL);
        Configure::write('Error.allowDuplicateDeprecations', true);
        $deprecations = [];
        set_error_handler(function (int $level, string $message) use (&$deprecations, &$url) {
            $deprecations[] = $url . ': ' . strtok($message, "\n");

            return true;
        }, E_DEPRECATED | E_USER_DEPRECATED);

        try {
            foreach ([
                'dashboard', 'proposals', "proposals/{$proposal->id}", 'forms', 'forms?_sort=id', "forms/{$form->id}",
                'degrees', "degrees/$degreeId", 'curricula', "curricula/{$curriculum->id}", 'exams', 'groups', 'logs',
                'form_templates', 'users/1', 'status',
            ] as $path) {
                $url = "/api/v1/$path";
                $this->get($url);
                $this->assertResponseOk($url);
                $this->assertJson((string)$this->_response->getBody(), $url);
            }
        } finally {
            restore_error_handler();
            Configure::write('Error', $errorConfig);
        }

        $this->assertSame([], $deprecations);
    }

    public function testAcademicYearsAtTheEndOfTheCentury(): void
    {
        foreach ([2008 => '2008/09', 2025 => '2025/26', 2099 => '2099/00'] as $year => $expected) {
            $this->assertSame($expected, (new Degree(['academic_year' => $year]))->academic_years());
        }
    }

    /** Native JSON columns, as in MySQL, are already decoded by the ORM. */
    public function testFormsWithNativeJsonData(): void
    {
        $this->getTableLocator()->get('Forms')->getSchema()->setColumnType('data', 'json');
        $ids = [];
        foreach ([['a' => 'x', 'l' => [1, 2]], '{"a":"x","l":[1,2]}'] as $data) {
            $ids[] = $this->create('Forms', [
                'user_id' => 1, 'form_template_id' => 1, 'state' => 'submitted', 'data' => $data, 'template_text' => '',
            ])->id;
        }
        $this->adminSession();

        $this->get('/api/v1/forms/?_limit=10&_sort=modified&_direction=desc');
        $this->assertResponseOk();
        $forms = json_decode((string)$this->_response->getBody(), true)['data'];
        foreach ($ids as $id) {
            $form = current(array_filter($forms, fn($form) => $form['id'] === $id));
            $this->assertSame(['a' => 'x', 'l' => [1, 2]], $form['data']);

            $this->get("/api/v1/forms/$id");
            $this->assertResponseOk();
            $form = json_decode((string)$this->_response->getBody(), true)['data'];
            $this->assertSame(['a' => 'x', 'l' => [1, 2]], $form['data']);
        }
    }

    public function testDecodedFormData(): void
    {
        $this->assertEquals((object)['a' => 1], (new Form(['data' => ['a' => 1]]))->decodedData());
        $this->assertEquals((object)['a' => 1], (new Form(['data' => '{"a":1}']))->decodedData());
        $this->assertEquals((object)[], (new Form(['data' => []]))->decodedData());
        $this->assertNull((new Form(['data' => null]))->decodedData());
    }
}
