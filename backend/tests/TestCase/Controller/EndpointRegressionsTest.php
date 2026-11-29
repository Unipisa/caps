<?php
declare(strict_types=1);
namespace App\Test\TestCase\Controller;

use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;

/** Executable regressions for defects exposed by the endpoint coverage work. */
class EndpointRegressionsTest extends EndpointTestCase
{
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
