<?php
declare(strict_types=1);
namespace App\Test\TestCase\Controller;

use PHPUnit\Framework\Attributes\DataProvider;

class StudentWorkflowsTest extends EndpointTestCase
{
    public static function recordPages(): array
    {
        $cases = [];
        foreach (['forms', 'proposals', 'thesis-defenses'] as $resource) {
            foreach (['anonymous', 'owner', 'other', 'supervisor', 'admin'] as $actor) {
                $allowed = in_array($actor, ['owner', 'admin'], true)
                    || ($resource === 'proposals' && $actor === 'supervisor');
                $cases["$resource/$actor"] = [$resource, $actor, $allowed];
            }
        }
        return $cases;
    }

    #[DataProvider('recordPages')]
    public function testBackendRecordPagesRespectPermissions(string $resource, string $actor, bool $allowed): void
    {
        $this->asActor($actor);
        $this->get("/$resource/view/1");
        if ($actor === 'anonymous') {
            $this->assertRedirectContains('/?redirect=');
        } elseif (!$allowed) {
            $this->assertResponseCode(403);
        } else {
            $this->assertResponseOk();
            $variable = ['forms' => 'form', 'proposals' => 'proposal', 'thesis-defenses' => 'defense'][$resource];
            $record = $this->viewVariable($variable);
            $this->assertSame(1, $record['id']);
            $this->assertSame(1, $record['user_id']);
            if ($resource === 'proposals') {
                $this->assertResponseContains('Algebra');
            } elseif ($resource === 'thesis-defenses') {
                $this->assertSame('Thesis 1', $record['title']);
            }
        }
    }

    public static function downloads(): array
    {
        $cases = [];
        foreach ([
            ['/attachments/view/1', 'proposal file 1', 'lorem.txt', true],
            ['/form-attachments/view/1', 'form file 1', 'form-1.txt', false],
            ['/thesis-defenses/attachment/1', 'thesis file 1', 'thesis-1.txt', false],
        ] as [$path, $bytes, $filename, $supervisor]) {
            foreach (['anonymous', 'owner', 'other', 'supervisor', 'admin'] as $actor) {
                $cases["$path/$actor"] = [$path, $bytes, $filename, $actor,
                    in_array($actor, ['owner', 'admin'], true) || ($supervisor && $actor === 'supervisor')];
            }
        }
        return $cases;
    }

    #[DataProvider('downloads')]
    public function testDownloadsReturnExactBytesOnlyToAuthorizedUsers(string $path, string $bytes, string $filename, string $actor, bool $allowed): void
    {
        $this->asActor($actor);
        $this->get($path);
        if ($actor === 'anonymous') {
            $this->assertRedirectContains('/?redirect=');
        } elseif (!$allowed) {
            $this->assertResponseCode(403);
            $this->assertResponseNotContains($bytes);
        } else {
            $this->assertResponseOk();
            $this->assertSame($bytes, (string)$this->_response->getBody());
            $this->assertStringContainsString('text/plain', $this->_response->getHeaderLine('Content-Type'));
            $this->assertSame('attachment; filename="' . $filename . '"', $this->_response->getHeaderLine('Content-Disposition'));
        }
    }

    public static function draftEdits(): array
    {
        return [['owner', true], ['other', false], ['supervisor', false], ['admin', false]];
    }

    #[DataProvider('draftEdits')]
    public function testFormDraftEditsUseOwnerAndTemplateFromServer(string $actor, bool $allowed): void
    {
        $this->asActor($actor);
        $this->enableCsrfToken();
        $before = $this->snapshot(['Forms', 'Logs']);
        $this->post('/forms/edit/1', ['form_template_id' => 1, 'data' => '{"answer":"saved"}',
            'user_id' => 3, 'template_text' => 'forged', 'action' => 'save']);
        if (!$allowed) {
            $this->assertResponseCode(403);
            $this->assertEquals($before, $this->snapshot(['Forms', 'Logs']));
        } else {
            $this->assertRedirectContains('/users/view');
            $form = $this->getTableLocator()->get('Forms')->get(1);
            $this->assertSame(1, $form->user_id);
            $this->assertSame('draft', $form->state);
            $this->assertSame('{"answer":"saved"}', $form->data);
            $this->assertSame('<p>{{answer}}</p>', $form->template_text);
        }
        $this->assertMailCount(0);
    }

    public function testSubmittedFormCannotBeEdited(): void
    {
        $this->asActor('owner');
        $this->enableCsrfToken();
        $before = $this->snapshot(['Forms', 'Logs']);
        $this->post('/forms/edit/3', ['form_template_id' => 1, 'data' => '{"answer":"forged"}', 'action' => 'save']);
        $this->assertResponseCode(403);
        $this->assertEquals($before, $this->snapshot(['Forms', 'Logs']));
        $this->assertMailCount(0);
    }

    public function testProposalDraftSavePersistsOnlyTheExpectedChanges(): void
    {
        $this->asActor('owner');
        $this->enableCsrfToken();
        $this->post('/proposals/edit/1', ['curriculum_id' => 1, 'user_id' => 3, 'note' => 'Saved note', 'data' => []]);
        $this->assertRedirectContains('/users/view');
        $proposal = $this->getTableLocator()->get('Proposals')->get(1);
        $this->assertSame(1, $proposal->user_id);
        $this->assertSame('Saved note', $proposal->note);
        $this->assertSame('draft', $proposal->state);
        $log = $this->getTableLocator()->get('Logs')->find()->where(['action' => 'save'])->firstOrFail();
        $this->assertSame(1, $log->user_id);
        $this->assertSame(1, $log->external_id);
        $this->assertMailCount(0);
    }

    public function testSubmittedProposalCannotBeChangedThroughEdit(): void
    {
        $this->asActor('owner');
        $this->enableCsrfToken();
        $before = $this->snapshot(['Proposals', 'ChosenExams', 'ChosenFreeChoiceExams', 'Logs']);
        $this->post('/proposals/edit/3', ['curriculum_id' => 2, 'note' => 'forged', 'data' => []]);
        $this->assertRedirect('/proposals/view/3');
        $this->assertEquals($before, $this->snapshot(['Proposals', 'ChosenExams', 'ChosenFreeChoiceExams', 'Logs']));
        $this->assertMailCount(0);
    }

    public function testThesisSubmissionSetsOwnerAndPreservesAdvisors(): void
    {
        $this->getTableLocator()->get('ThesisDefenses')->updateAll(['state' => 'approved'], ['id' => 1]);
        $this->asActor('owner');
        $this->enableCsrfToken();
        $this->post('/thesis-defenses/add', ['degree_session_id' => 1, 'title' => 'Backend thesis', 'enrollment_year' => 2022,
            'user_id' => 3, 'state' => 'approved', 'thesis_defense_advisors' => [['name' => 'Backend advisor', 'email' => 'advisor@example.test']]]);
        $this->assertRedirectContains('/users/view');
        $defense = $this->getTableLocator()->get('ThesisDefenses')->find()->where(['title' => 'Backend thesis'])
            ->contain(['ThesisDefenseAdvisors'])->firstOrFail();
        $this->assertSame(1, $defense->user_id);
        $this->assertSame('submitted', $defense->state);
        $this->assertSame('Backend advisor', $defense->thesis_defense_advisors[0]->name);
    }

    public static function pdfActors(): array
    {
        return [['owner', true], ['other', false], ['supervisor', true], ['admin', true]];
    }

    #[DataProvider('pdfActors')]
    public function testProposalPdfUsesTheSameReadPermissions(string $actor, bool $allowed): void
    {
        $this->asActor($actor);
        $this->get('/proposals/pdf/1');
        $this->assertResponseCode($allowed ? 200 : 403);
        if ($allowed) {
            $this->assertStringStartsWith('%PDF-', (string)$this->_response->getBody());
            $this->assertStringContainsString('application/pdf', $this->_response->getHeaderLine('Content-Type'));
        }
    }

    public function testSharedProposalDoesNotGrantEditingPermission(): void
    {
        $this->asActor('other');
        $this->get('/proposals/view/1?secret=' . urlencode('Lorem ipsum dolor sit amet'));
        $this->assertResponseOk();
        $before = $this->snapshot(['Proposals', 'Logs']);
        $this->enableCsrfToken();
        $this->post('/proposals/edit/1', ['curriculum_id' => 1, 'note' => 'forged']);
        $this->assertResponseCode(403);
        $this->assertEquals($before, $this->snapshot(['Proposals', 'Logs']));
    }
    public function testNewFormSubmissionUsesAuthenticatedOwnerAndServerState(): void
    {
        $this->asActor('owner');
        $this->enableCsrfToken();
        $this->post('/forms/edit', ['form_template_id' => 1, 'user_id' => 3, 'state' => 'approved',
            'data' => '{"answer":"new submission"}', 'action' => 'submit']);
        $this->assertRedirectContains('/users/view');
        $row = $this->getTableLocator()->get('Forms')->find()->where(['id >' => 5])->firstOrFail();
        $this->assertSame(1, $row->user_id);
        $this->assertSame('submitted', $row->state);
        $this->assertSame('{"answer":"new submission"}', $row->data);
        $this->assertSame('<p>{{answer}}</p>', $row->template_text);
        $this->assertSame('2026-06-01 12:00:00', $row->date_submitted->format('Y-m-d H:i:s'));
        $this->assertMailCount(1);
        $this->assertMailSentTo('mario.rossi@rossi.com');
    }

    public function testConfiguredFormNotificationRecipientHasReadButNotEditAccess(): void
    {
        $this->getTableLocator()->get('FormTemplates')->updateAll(
            ['notify_emails' => 'giovanni.blu@email.com'], ['id' => 1]
        );
        $this->asActor('other');
        $this->get('/forms/view/1.json');
        $this->assertResponseOk();
        $this->assertSame(1, $this->viewVariable('form')['id']);
        $before = $this->snapshot(['Forms', 'Logs']);
        $this->enableCsrfToken();
        $this->post('/forms/edit/1', ['form_template_id' => 1, 'data' => '{"answer":"forged"}', 'action' => 'save']);
        $this->assertResponseCode(403);
        $this->assertEquals($before, $this->snapshot(['Forms', 'Logs']));
    }

    public static function signatureReaders(): array
    {
        $cases = [];
        foreach (['attachments', 'form-attachments'] as $path) {
            foreach (['owner', 'other', 'supervisor', 'admin'] as $actor) {
                $cases[] = [$path, $actor, in_array($actor, ['owner', 'admin'], true)
                    || ($path === 'attachments' && $actor === 'supervisor')];
            }
        }
        return $cases;
    }

    #[DataProvider('signatureReaders')]
    public function testSignatureMetadataUsesAttachmentPermissions(string $path, string $actor, bool $allowed): void
    {
        $this->asActor($actor);
        $this->get("/$path/signatures/1.json");
        $this->assertResponseCode($allowed ? 200 : 403);
        if ($allowed) {
            $this->assertSame(['signatures' => []], json_decode((string)$this->_response->getBody(), true));
        }
    }

    public static function proposalCollectionReaders(): array
    {
        return [['owner', [1, 3, 4, 5]], ['other', [2]], ['supervisor', [1, 2, 3, 4, 5]], ['admin', [1, 2, 3, 4, 5]]];
    }

    #[DataProvider('proposalCollectionReaders')]
    public function testBackendProposalExportEnforcesTheSameRecordVisibility(string $actor, array $ids): void
    {
        $this->asActor($actor);
        $this->get('/proposals/index.json');
        $this->assertResponseOk();
        $data = json_decode((string)$this->_response->getBody(), true);
        $actual = $this->recordIds($data);
        sort($actual);
        $this->assertSame($ids, $actual);
        $this->assertNoPassword($data);
    }

}
