<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

class SettingsSaveTest extends MyIntegrationTestCase
{
    public array $fixtures = ['app.Users', 'app.Settings'];

    public function setUp(): void
    {
        parent::setUp();
        $settings = $this->getTableLocator()->get('Settings');
        foreach (['cds', 'department'] as $field) {
            $settings->deleteAll(['field' => $field]);
            $settings->saveOrFail($settings->newEntity(['field' => $field, 'value' => 'old', 'fieldtype' => 'text']));
        }
    }

    private function value(string $field): string
    {
        return $this->getTableLocator()->get('Settings')->find()->where(['field' => $field])->firstOrFail()->value;
    }

    public function testAdminSavesOnlyTheSubmittedSettings(): void
    {
        $this->adminSession();
        $this->enableCsrfToken();
        $this->post('/settings', ['cds' => "Matematica & l'altro"]);

        $this->assertRedirect('/settings');
        $this->assertSame("Matematica & l'altro", $this->value('cds'));
        $this->assertSame('old', $this->value('department'));
    }

    public function testStudentsCannotSaveSettings(): void
    {
        $this->studentSession();
        $this->enableCsrfToken();
        $this->post('/settings', ['cds' => 'changed']);

        $this->assertResponseForbidden();
        $this->assertSame('old', $this->value('cds'));
    }
}
