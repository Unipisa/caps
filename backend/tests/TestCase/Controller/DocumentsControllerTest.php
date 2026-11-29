<?php
declare(strict_types=1);
namespace App\Test\TestCase\Controller;

use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;

class DocumentsControllerTest extends EndpointTestCase
{
    public static function actors(): array
    {
        return [['owner', false, false], ['other', false, false], ['supervisor', true, false], ['admin', true, true]];
    }

    #[DataProvider('actors')]
    public function testDocumentDownloadIsStaffOnly(string $actor, bool $read, bool $write): void
    {
        $this->asActor($actor);
        $this->get('/documents/view/1');
        $this->assertResponseCode($read ? 200 : 403);
        if ($read) {
            $this->assertSame('owner document', (string)$this->_response->getBody());
            $this->assertSame('attachment; filename="owner.txt"', $this->_response->getHeaderLine('Content-Disposition'));
        }
        $this->get('/documents/signatures/1.json');
        $this->assertResponseCode($read ? 200 : 403);
        if ($read) {
            $this->assertSame(['signatures' => []], json_decode((string)$this->_response->getBody(), true));
        }
    }

    #[DataProvider('actors')]
    public function testDocumentUploadIsAdminOnlyAndUsesAuthenticatedAuthor(string $actor, bool $read, bool $write): void
    {
        $this->asActor($actor);
        $before = $this->snapshot(['Documents', 'Logs']);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, 'backend upload');
        rewind($stream);
        $this->configRequest(['files' => ['data' => new UploadedFile($stream, 14, UPLOAD_ERR_OK, 'backend.txt', 'text/plain')]]);
        $this->enableCsrfToken();
        $this->post('/documents/add', ['user_id' => 3, 'owner_id' => 3, 'comment' => 'Backend upload']);
        if (!$write) {
            $this->assertResponseCode(403);
            $this->assertEquals($before, $this->snapshot(['Documents', 'Logs']));
        } else {
            $this->assertRedirect('/users/view/3');
            $stored = $this->getTableLocator()->get('Documents')->find('withData')->where(['filename' => 'backend.txt'])->firstOrFail();
            $this->assertSame(2, $stored->owner_id);
            $this->assertSame(3, $stored->user_id);
            $this->assertSame('backend upload', stream_get_contents($stored->data));
        }
    }

    #[DataProvider('actors')]
    public function testDocumentDeleteCannotBeUsedByOtherRoles(string $actor, bool $read, bool $write): void
    {
        $this->asActor($actor);
        $this->enableCsrfToken();
        $before = $this->snapshot(['Documents', 'Users', 'Logs']);
        $this->post('/documents/delete/1');
        $this->assertRedirect('/users/view/1');
        if ($write) {
            $this->assertFalse($this->getTableLocator()->get('Documents')->exists(['id' => 1]));
            $this->assertTrue($this->getTableLocator()->get('Documents')->exists(['id' => 2]));
        } else {
            $this->assertEquals($before, $this->snapshot(['Documents', 'Users', 'Logs']));
        }
        $this->assertMailCount(0);
    }
}
