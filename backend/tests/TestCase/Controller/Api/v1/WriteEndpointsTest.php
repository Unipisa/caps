<?php
declare(strict_types=1);
namespace App\Test\TestCase\Controller\Api\v1;

use App\Test\TestCase\Controller\EndpointTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class WriteEndpointsTest extends EndpointTestCase
{
    public static function deletions(): array
    {
        $cases = [];
        foreach (['forms' => 'Forms', 'proposals' => 'Proposals'] as $resource => $table) {
            foreach ([1 => 'draft', 3 => 'submitted', 4 => 'approved', 5 => 'rejected'] as $id => $state) {
                foreach (['owner', 'other', 'supervisor', 'admin', 'bearer'] as $actor) {
                    $allowed = in_array($actor, ['admin', 'bearer'], true) || ($actor === 'owner'
                        && ($resource === 'forms' ? $state !== 'submitted' : $state === 'draft'));
                    $cases["$resource/$state/$actor"] = [$resource, $table, $id, $actor, $allowed];
                }
            }
        }
        foreach (['documents' => 'Documents', 'form_attachments' => 'FormAttachments'] as $resource => $table) {
            foreach (['owner', 'other', 'supervisor', 'admin', 'bearer'] as $actor) {
                $cases["$resource/$actor"] = [$resource, $table, 1, $actor,
                    in_array($actor, ['admin', 'bearer'], true) || ($resource === 'form_attachments' && $actor === 'owner')];
            }
        }
        return $cases;
    }

    #[DataProvider('deletions')]
    public function testDeletePermissionsAndDatabaseEffects(string $resource, string $table, int $id, string $actor, bool $allowed): void
    {
        $this->asActor($actor);
        $tables = [$table, 'Users', 'Logs'];
        if ($table === 'Forms') {
            $tables = [...$tables, 'FormAttachments', 'FormAuths'];
        }
        if ($table === 'Proposals') {
            $tables = [...$tables, 'Attachments', 'ProposalAuths', 'ChosenExams', 'ChosenFreeChoiceExams'];
        }
        $before = $this->snapshot($tables);
        $count = $this->getTableLocator()->get($table)->find()->count();
        $this->api('delete', "$resource/$id");
        $this->apiResponse($allowed ? 200 : 403);
        if ($allowed) {
            $this->assertFalse($this->getTableLocator()->get($table)->exists(['id' => $id]));
            $this->assertSame($count - 1, $this->getTableLocator()->get($table)->find()->count());
            $this->assertTrue($this->getTableLocator()->get($table)->exists(['id' => 2]));
        } else {
            $this->assertEquals($before, $this->snapshot($tables));
        }
        $this->assertMailCount(0);
    }

    public static function uploads(): array
    {
        $cases = [];
        foreach (['documents' => 'Documents', 'form_attachments' => 'FormAttachments'] as $resource => $table) {
            foreach (['owner', 'other', 'supervisor', 'admin', 'bearer'] as $actor) {
                $allowed = in_array($actor, ['admin', 'bearer'], true) || ($resource === 'form_attachments' && $actor === 'owner');
                $cases["$resource/$actor"] = [$resource, $table, $actor, $allowed];
            }
        }
        return $cases;
    }

    #[DataProvider('uploads')]
    public function testJsonUploadsUseAuthenticatedAuthor(string $resource, string $table, string $actor, bool $allowed): void
    {
        $this->asActor($actor);
        $before = $this->snapshot([$table, 'Logs']);
        $this->api('post', "$resource/0", [
            'filename' => 'uploaded.txt', 'mimetype' => 'text/plain', 'data' => base64_encode('uploaded bytes'),
            'comment' => 'Uploaded comment', 'user_id' => 3, 'owner_id' => 3, 'form_id' => 1,
        ]);
        $response = $this->apiResponse($allowed ? 200 : 403);
        if (!$allowed) {
            $this->assertEquals($before, $this->snapshot([$table, 'Logs']));
        } else {
            $data = $response['data'];
            $this->assertSame('uploaded.txt', $data['filename']);
            if ($resource === 'form_attachments') {
                $this->assertArrayNotHasKey('data', $data);
            }
            $id = $data['id'];
            $stored = $this->getTableLocator()->get($table)->get($id, finder: $table === 'Documents' ? 'withData' : 'all');
            $this->assertSame('uploaded bytes', stream_get_contents($stored->data));
            $author = in_array($actor, ['admin', 'bearer'], true) ? 2 : 1;
            $this->assertSame($author, $stored->get($resource === 'documents' ? 'owner_id' : 'user_id'));
            $this->assertSame($resource === 'documents' ? 3 : 1, $stored->get($resource === 'documents' ? 'user_id' : 'form_id'));
        }
        $this->assertMailCount(0);
    }

    public static function shares(): array
    {
        $cases = [];
        foreach (['forms' => 'FormAuths', 'proposals' => 'ProposalAuths'] as $resource => $table) {
            foreach (['owner', 'other', 'supervisor', 'admin', 'bearer'] as $actor) {
                $cases["$resource/$actor"] = [$resource, $table, $actor,
                    in_array($actor, ['owner', 'admin', 'bearer'], true)];
            }
        }
        return $cases;
    }

    #[DataProvider('shares')]
    public function testSharingIsAuthorizedAndSendsOneInvitation(string $resource, string $table, string $actor, bool $allowed): void
    {
        $this->asActor($actor);
        $before = $this->snapshot([$table, 'Logs']);
        $count = $this->getTableLocator()->get($table)->find()->count();
        $this->api('post', "$resource/3/share", ['email' => 'reviewer@example.test']);
        $this->apiResponse($allowed ? 200 : 403);
        if (!$allowed) {
            $this->assertEquals($before, $this->snapshot([$table, 'Logs']));
            $this->assertMailCount(0);
            return;
        }
        $this->assertSame($count + 1, $this->getTableLocator()->get($table)->find()->count());
        $auth = $this->getTableLocator()->get($table)->find()->where(['email' => 'reviewer@example.test'])->firstOrFail();
        $this->assertSame(3, $auth->get($resource === 'forms' ? 'form_id' : 'proposal_id'));
        $this->assertNotEmpty($auth->secret);
        $this->assertMailCount(1);
        $this->assertMailSentTo('reviewer@example.test');
    }

    public static function invalidShares(): array
    {
        return [['forms', 1, 'reviewer@example.test', 403], ['proposals', 1, 'reviewer@example.test', 403],
            ['forms', 3, 'invalid', 400], ['proposals', 3, 'invalid', 400]];
    }

    #[DataProvider('invalidShares')]
    public function testInvalidSharingHasNoEffects(string $resource, int $id, string $email, int $status): void
    {
        $this->asActor('owner');
        $before = $this->snapshot(['Forms', 'Proposals', 'FormAuths', 'ProposalAuths', 'Logs']);
        $this->api('post', "$resource/$id/share", ['email' => $email]);
        $this->apiResponse($status);
        $this->assertEquals($before, $this->snapshot(['Forms', 'Proposals', 'FormAuths', 'ProposalAuths', 'Logs']));
        $this->assertMailCount(0);
    }

    public static function thesisManagement(): array
    {
        $cases = [];
        foreach (['owner', 'other', 'supervisor', 'admin', 'bearer'] as $actor) {
            foreach (['approve', 'reject', 'patch'] as $action) {
                $cases["$actor/$action"] = [$actor, $action, in_array($actor, ['admin', 'bearer'], true)];
            }
        }
        return $cases;
    }

    #[DataProvider('thesisManagement')]
    public function testThesisManagementIsAdminOnly(string $actor, string $action, bool $allowed): void
    {
        $this->asActor($actor);
        $before = $this->snapshot(['ThesisDefenses', 'ThesisDefenseAdvisors', 'Logs']);
        $payload = ['state' => 'approved', 'venue' => 'Room A', 'user_id' => 3, 'title' => 'Tampered title'];
        $this->api($action === 'patch' ? 'patch' : 'post', 'thesis_defenses/1' . ($action === 'patch' ? '' : "/$action"), $payload);
        $response = $this->apiResponse($allowed ? 200 : 403);
        if (!$allowed) {
            $this->assertEquals($before, $this->snapshot(['ThesisDefenses', 'ThesisDefenseAdvisors', 'Logs']));
        } else {
            $stored = $this->getTableLocator()->get('ThesisDefenses')->get(1);
            $this->assertSame($action === 'reject' ? 'rejected' : 'approved', $stored->state);
            $this->assertSame($stored->state, $response['data']['state']);
            $this->assertSame(1, $stored->user_id);
            $this->assertSame('Thesis 1', $stored->title);
            $this->assertSame('2026-06-01 12:00:00', $stored->managed_at->format('Y-m-d H:i:s'));
            if ($action === 'patch') {
                $this->assertSame('Room A', $stored->venue);
            }
        }
        $this->assertMailCount(0);
    }

    public function testThesisCreationSetsOwnerAndStateOnServer(): void
    {
        $this->getTableLocator()->get('ThesisDefenses')->updateAll(['state' => 'approved'], ['id' => 1]);
        $this->asActor('owner');
        $this->api('post', 'thesis_defenses', [
            'degree_session_id' => 1, 'title' => 'New thesis', 'enrollment_year' => 2022,
            'user_id' => 3, 'state' => 'approved', 'thesis_defense_advisors' => [['name' => 'New advisor', 'email' => 'new@example.test']],
        ]);
        $data = $this->apiResponse()['data'];
        $this->assertSame(1, $data['user_id']);
        $this->assertSame('submitted', $data['state']);
        $this->assertSame('New thesis', $data['title']);
        $stored = $this->getTableLocator()->get('ThesisDefenses')->get($data['id'], contain: ['ThesisDefenseAdvisors']);
        $this->assertSame('New advisor', $stored->thesis_defense_advisors[0]->name);
        $this->assertSame(3, $this->getTableLocator()->get('ThesisDefenses')->find()->count());
    }

    public static function invalidTheses(): array
    {
        return [[[]], [['degree_session_id' => 1]], [['degree_session_id' => 1, 'title' => 'No advisor']],
            [['degree_session_id' => 1, 'title' => 'Empty advisor', 'thesis_defense_advisors' => []]]];
    }

    #[DataProvider('invalidTheses')]
    public function testInvalidThesisCreationIsAtomic(array $payload): void
    {
        $this->asActor('owner');
        $before = $this->snapshot(['ThesisDefenses', 'ThesisDefenseAdvisors', 'Logs']);
        $this->api('post', 'thesis_defenses', $payload);
        $this->apiResponse(400);
        $this->assertEquals($before, $this->snapshot(['ThesisDefenses', 'ThesisDefenseAdvisors', 'Logs']));
        $this->assertMailCount(0);
    }

    public static function malformedPatches(): array
    {
        $cases = [];
        foreach (['forms', 'proposals'] as $resource) {
            foreach ([null, [], 'string', ['state' => 'invalid']] as $payload) {
                $cases[] = [$resource, $payload];
            }
        }
        return $cases;
    }

    #[DataProvider('malformedPatches')]
    public function testMalformedPatchesLeaveRecordsUnchanged(string $resource, mixed $payload): void
    {
        $this->asActor('owner');
        $before = $this->snapshot(['Forms', 'Proposals', 'Logs']);
        $this->api('patch', "$resource/1", $payload);
        $this->apiResponse(400);
        $this->assertEquals($before, $this->snapshot(['Forms', 'Proposals', 'Logs']));
        $this->assertMailCount(0);
    }
    public function testReadOnlyModeStopsApiWritesWithoutSideEffects(): void
    {
        $readonly = \Cake\Core\Configure::read('Caps.readonly');
        \Cake\Core\Configure::write('Caps.readonly', true);
        try {
            $this->asActor('admin');
            $before = $this->snapshot(['Forms', 'Proposals', 'ThesisDefenses', 'Logs']);
            $this->api('patch', 'forms/1', ['state' => 'approved']);
            $this->assertRedirect();
            $this->assertEquals($before, $this->snapshot(['Forms', 'Proposals', 'ThesisDefenses', 'Logs']));
            $this->assertMailCount(0);
        } finally {
            \Cake\Core\Configure::write('Caps.readonly', $readonly);
        }
    }

    public static function missingWriteTargets(): array
    {
        return [['delete', 'forms/99999'], ['patch', 'forms/99999'], ['delete', 'proposals/99999'],
            ['patch', 'proposals/99999'], ['delete', 'documents/99999'], ['delete', 'form_attachments/99999'],
            ['patch', 'thesis_defenses/99999']];
    }

    #[DataProvider('missingWriteTargets')]
    public function testMissingTargetsReturnNotFoundWithoutSideEffects(string $method, string $path): void
    {
        $this->asActor('admin');
        $before = $this->snapshot(['Forms', 'Proposals', 'Documents', 'FormAttachments', 'ThesisDefenses', 'Logs']);
        $this->api($method, $path, ['state' => 'approved']);
        $this->assertResponseCode(404);
        $this->assertEquals($before, $this->snapshot(['Forms', 'Proposals', 'Documents', 'FormAttachments', 'ThesisDefenses', 'Logs']));
        $this->assertMailCount(0);
    }

    public static function anonymousWrites(): array
    {
        return [['patch', 'forms/1'], ['delete', 'forms/1'], ['post', 'documents/0'],
            ['post', 'form_attachments/0'], ['post', 'thesis_defenses']];
    }

    #[DataProvider('anonymousWrites')]
    public function testAnonymousWritesRequireLoginEvenWithValidCsrf(string $method, string $path): void
    {
        $before = $this->snapshot(['Forms', 'Proposals', 'Documents', 'FormAttachments', 'ThesisDefenses', 'Logs']);
        $this->api($method, $path, ['state' => 'approved', 'admin' => true, 'user_id' => 1,
            'form_id' => 1, 'filename' => 'anonymous.txt', 'mimetype' => 'text/plain', 'data' => base64_encode('forged')]);
        $this->assertRedirectContains('/?redirect=');
        $this->assertEquals($before, $this->snapshot(['Forms', 'Proposals', 'Documents', 'FormAttachments', 'ThesisDefenses', 'Logs']));
        $this->assertMailCount(0);
    }

}
