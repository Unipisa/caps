<?php
declare(strict_types=1);
namespace App\Test\TestCase\Controller;

use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;

/** Executable regressions for defects exposed by the endpoint coverage work. */
class EndpointRegressionsTest extends EndpointTestCase
{
    public static function offsetResources(): array
    {
        return [['forms'], ['proposals']];
    }

    #[DataProvider('offsetResources')]
    public function testOffsetWithoutLimitReturnsAnEmptyPage(string $resource): void
    {
        $this->asActor('owner');
        $this->api('get', "$resource?user_id=1&_offset=99");
        $response = $this->apiResponse();
        $this->assertSame([], $response['data']);
        $this->assertSame(4, $response['pagination']['total']);
        $this->assertSame(99, $response['pagination']['offset']);
    }

    public function testInvalidInputAndMissingRecordsKeepTheirHttpStatus(): void
    {
        $this->asActor('owner');
        foreach (['degrees?enabled=invalid', 'forms?user_id=1&_limit=bad', 'forms?user_id=1&_offset=-1'] as $path) {
            $this->api('get', $path);
            $this->assertResponseCode(400);
        }
        $this->api('get', 'groups/99999');
        $this->assertResponseCode(404);
    }

    public static function authorizationReaders(): array
    {
        return [['owner', [1]], ['other', [2]], ['supervisor', []], ['admin', [1, 2]], ['bearer', [1, 2]]];
    }

    #[DataProvider('authorizationReaders')]
    public function testFormInvitationsUseParentOwnershipAndHideSecrets(string $actor, array $ids): void
    {
        foreach ([1, 2] as $id) {
            $this->seed('FormAuths', ['id' => $id, 'form_id' => $id,
                'email' => "reviewer$id@example.test", 'secret' => "private-secret-$id"]);
        }
        $this->asActor($actor);
        $this->api('get', 'form_auths');
        $response = $this->apiResponse();
        $this->assertSame($ids, $this->recordIds($response['data']));
        $this->assertSame(count($ids), $response['pagination']['total']);
        foreach ($response['data'] as $row) {
            $this->assertArrayNotHasKey('secret', $row);
        }
        $this->assertResponseNotContains('private-secret-');
    }

    public function testDocumentPaginationDoesNotCountOtherOwnersRecords(): void
    {
        $this->asActor('owner');
        $this->api('get', 'documents?_limit=1');
        $response = $this->apiResponse();
        $this->assertSame([1], $this->recordIds($response['data']));
        $this->assertSame(1, $response['pagination']['total']);
    }

    public function testFormAttachmentListsContainMetadataWithoutFileContents(): void
    {
        $this->asActor('owner');
        $this->api('get', 'form_attachments?form_id=1');
        $data = $this->apiResponse()['data'];
        $this->assertSame([1], $this->recordIds($data));
        $this->assertSame('form-1.txt', $data[0]['filename']);
        $this->assertArrayNotHasKey('data', $data[0]);
        $this->assertResponseNotContains('form file 1');
    }

    public function testApiProposalSharingSendsAnInvitation(): void
    {
        $this->asActor('owner');
        $this->api('post', 'proposals/3/share', ['email' => 'reviewer@example.test']);
        $this->apiResponse();
        $this->assertMailCount(1);
        $this->assertMailSentTo('reviewer@example.test');
    }

    public function testSettingsUpdateUsesTheUpdateQueryAndReturnsRedirect(): void
    {
        $this->asActor('admin');
        $this->enableCsrfToken();
        $this->post('/settings', ['Lorem ipsum dolor sit amet' => 'Regression setting']);
        $this->assertRedirect('/settings');
        $this->assertSame('Regression setting', $this->getTableLocator()->get('Settings')->find()
            ->where(['field' => 'Lorem ipsum dolor sit amet'])->firstOrFail()->value);
    }

    public static function templateReaders(): array
    {
        return [['owner', 1, 200], ['owner', 2, 403], ['supervisor', 1, 200], ['supervisor', 2, 403], ['admin', 2, 200]];
    }

    #[DataProvider('templateReaders')]
    public function testBackendTemplateVisibilityMatchesEnabledFlag(string $actor, int $id, int $status): void
    {
        $this->asActor($actor);
        $this->get('/form-templates/view/' . $id);
        $this->assertResponseCode($status);
        if ($status === 200) {
            $this->assertSame($id, $this->viewVariable('form_template')['id']);
        }
    }

    public static function attachmentWriters(): array
    {
        return [['owner', true, 1], ['other', false, 3], ['supervisor', false, 4], ['admin', true, 2]];
    }

    #[DataProvider('attachmentWriters')]
    public function testBackendFormUploadsUseTheFormAndAuthenticatedUploader(string $actor, bool $allowed, int $author): void
    {
        $this->asActor($actor);
        $before = $this->snapshot(['FormAttachments', 'Forms', 'Logs']);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, 'form backend upload');
        rewind($stream);
        $this->configRequest(['files' => ['data' => new UploadedFile($stream, 19, UPLOAD_ERR_OK, 'form-upload.txt', 'text/plain')]]);
        $this->enableCsrfToken();
        $this->post('/form-attachments/add', ['form_id' => 1, 'user_id' => 3, 'comment' => 'Form upload']);
        if (!$allowed) {
            $this->assertResponseCode(403);
            $this->assertEquals($before, $this->snapshot(['FormAttachments', 'Forms', 'Logs']));
        } else {
            $this->assertRedirect('/forms/view/1');
            $row = $this->getTableLocator()->get('FormAttachments')->find()->where(['filename' => 'form-upload.txt'])->firstOrFail();
            $this->assertSame(1, $row->form_id);
            $this->assertSame($author, $row->user_id);
            $this->assertSame('form backend upload', stream_get_contents($row->data));
        }
    }
}
