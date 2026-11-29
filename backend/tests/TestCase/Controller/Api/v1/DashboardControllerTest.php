<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api\v1;

use App\Test\TestCase\Controller\MyIntegrationTestCase;
use Cake\Core\Configure;
use PHPUnit\Framework\Attributes\DataProvider;

class DashboardControllerTest extends MyIntegrationTestCase
{
    public array $fixtures = [
        'app.Users', 'app.Degrees', 'app.Curricula', 'app.Proposals',
        'app.Forms', 'app.FormTemplates', 'app.Attachments', 'app.ProposalAuths',
        'app.Settings', 'app.ThesisDefenses', 'app.DegreeSessions',
    ];

    public static function nonAdminRoles(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('nonAdminRoles')]
    public function testStudentsAndSupervisorsCannotAccessDashboard(bool $supervisor): void
    {
        $users = $this->getTableLocator()->get('Users');
        $student = $users->get(3);
        $student->supervisor = $supervisor;
        $users->saveOrFail($student);
        $this->studentSession(3);

        $this->get('/api/v1/dashboard');

        $this->assertResponseCode(403);
        $response = json_decode((string)$this->_response->getBody(), true);
        $this->assertNull($response['data']);
        $this->assertStringNotContainsString('Mario Rossi', (string)$this->_response->getBody());
    }

    public function testUnauthenticatedRequestsRequireLogin(): void
    {
        $this->get('/api/v1/dashboard');

        $this->assertRedirect();
    }

    public function testAdministratorsRetainDashboardAccess(): void
    {
        $this->adminSession();

        $this->get('/api/v1/dashboard');

        $this->assertDashboardResponse();
    }

    public function testBearerAdministratorRetainsDashboardAccess(): void
    {
        Configure::write('AdminToken', ['token' => 'dashboard-test-token', 'username' => 'giovanni.blu']);
        $this->configRequest(['headers' => ['Authorization' => 'Bearer dashboard-test-token']]);

        try {
            $this->get('/api/v1/dashboard');

            $this->assertDashboardResponse();
        } finally {
            Configure::delete('AdminToken');
        }
    }

    private function assertDashboardResponse(): void
    {
        $this->assertResponseOk();
        $data = json_decode((string)$this->_response->getBody(), true)['data'];
        $this->assertArrayHasKey('proposal_comments', $data);
        $this->assertCount(24, $data['proposal_submission_counts']);
        $this->assertCount(24, $data['form_submission_counts']);
    }
}
