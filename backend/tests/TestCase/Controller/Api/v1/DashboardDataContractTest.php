<?php
declare(strict_types=1);
namespace App\Test\TestCase\Controller\Api\v1;

use App\Test\TestCase\Controller\EndpointTestCase;
use Cake\I18n\DateTime;

class DashboardDataContractTest extends EndpointTestCase
{
    public function testDashboardReturnsExactPendingAndMonthlyCounts(): void
    {
        $proposals = $this->getTableLocator()->get('Proposals');
        $forms = $this->getTableLocator()->get('Forms');
        $proposals->updateAll(['submitted_date' => '2026-06-01 00:00:00'], ['id' => 1]);
        $proposals->updateAll(['submitted_date' => '2026-05-31 23:59:59'], ['id' => 3]);
        $proposals->updateAll(['approved_date' => '2026-06-01 10:00:00'], ['id' => 4]);
        $forms->updateAll(['date_submitted' => '2026-06-01 00:00:00'], ['id' => 1]);
        $forms->updateAll(['date_submitted' => '2026-05-31 23:59:59'], ['id' => 3]);
        $forms->updateAll(['date_managed' => '2026-06-01 10:00:00'], ['id' => 4]);
        $this->seed('ProposalAuths', ['id' => 2, 'proposal_id' => 3, 'email' => 'reviewer@example.test',
            'secret' => 'dashboard-private-secret', 'created' => new DateTime('2026-05-31 12:00:00')]);
        $this->asActor('admin');
        $this->api('get', 'dashboard');
        $data = $this->apiResponse()['data'];
        $this->assertSame(1, $data['submitted_count']);
        $this->assertSame(2, $data['submitted_thesis_defenses_count']);
        $this->assertTrue($data['degree_sessions_enabled']);
        $submissions = array_fill(0, 24, 0);
        $submissions[22] = 1;
        $submissions[23] = 1;
        $approvals = array_fill(0, 24, 0);
        $approvals[23] = 1;
        $this->assertSame($submissions, $data['proposal_submission_counts']);
        $this->assertSame($submissions, $data['form_submission_counts']);
        $this->assertSame($approvals, $data['proposal_approval_counts']);
        $this->assertSame($approvals, $data['form_approval_counts']);
        $this->assertSame([3], $this->recordIds($data['proposal_comments']));
        $this->assertSame('Mario Rossi', $data['proposal_comments'][0]['user_name']);
        $this->assertSame('Algebra', $data['proposal_comments'][0]['curriculum_name']);
        $this->assertResponseNotContains('dashboard-private-secret');
    }
}
