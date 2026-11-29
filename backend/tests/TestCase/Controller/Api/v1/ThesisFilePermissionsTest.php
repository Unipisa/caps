<?php
declare(strict_types=1);
namespace App\Test\TestCase\Controller\Api\v1;

use App\Test\TestCase\Controller\EndpointTestCase;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;

class ThesisFilePermissionsTest extends EndpointTestCase
{
    public static function actors(): array
    {
        return [['owner', true], ['other', false], ['supervisor', false], ['admin', true], ['bearer', true]];
    }

    #[DataProvider('actors')]
    public function testDownloadsEnforceParentOwnership(string $actor, bool $allowed): void
    {
        $this->asActor($actor);
        $this->api('get', 'thesis-defense-attachments/1/download');
        $this->assertResponseCode($allowed ? 200 : 403);
        if ($allowed) {
            $this->assertSame('thesis file 1', (string)$this->_response->getBody());
            $this->assertSame('attachment; filename="thesis-1.txt"', $this->_response->getHeaderLine('Content-Disposition'));
        } else {
            $this->assertEmpty($this->apiResponse(403)['data']);
            $this->assertResponseNotContains('thesis file 1');
        }
    }

    #[DataProvider('actors')]
    public function testMultipartUploadsEnforceParentOwnership(string $actor, bool $allowed): void
    {
        $this->asActor($actor);
        $before = $this->snapshot(['ThesisDefenseAttachments', 'ThesisDefenses', 'Logs']);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, 'new thesis file');
        rewind($stream);
        $this->configRequest(['files' => ['file' => new UploadedFile($stream, 15, UPLOAD_ERR_OK, 'new-thesis.txt', 'text/plain')]]);
        $this->api('post', 'thesis-defense-attachments/1');
        $response = $this->apiResponse($allowed ? 200 : 403);
        if (!$allowed) {
            $this->assertEquals($before, $this->snapshot(['ThesisDefenseAttachments', 'ThesisDefenses', 'Logs']));
        } else {
            $this->assertCount(1, $response['data']);
            $this->assertSame('new-thesis.txt', $response['data'][0]['filename']);
            $this->assertArrayNotHasKey('data', $response['data'][0]);
            $row = $this->getTableLocator()->get('ThesisDefenseAttachments')->get($response['data'][0]['id']);
            $this->assertSame(1, $row->thesis_defense_id);
            $this->assertSame('new thesis file', stream_get_contents($row->data));
        }
        $this->assertMailCount(0);
    }

    public function testMissingUploadIsRejectedWithoutChanges(): void
    {
        $this->asActor('owner');
        $before = $this->snapshot(['ThesisDefenseAttachments', 'ThesisDefenses', 'Logs']);
        $this->api('post', 'thesis_defense_attachments/1');
        $this->apiResponse(400);
        $this->assertEquals($before, $this->snapshot(['ThesisDefenseAttachments', 'ThesisDefenses', 'Logs']));
    }
}
