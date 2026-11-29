<?php
declare(strict_types=1);
namespace App\Test\TestCase\Controller\Api\v1;

use App\Test\TestCase\Controller\EndpointTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** API regressions exposed by the response and authorization contract tests. */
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

    public static function forbiddenLists(): array
    {
        return [['forms?user_id=3'], ['proposals?user_id=3'], ['logs']];
    }

    #[DataProvider('forbiddenLists')]
    public function testForbiddenListsDoNotDisclosePaginationCounts(string $path): void
    {
        $this->asActor('owner');
        $this->api('get', $path);
        $response = $this->apiResponse(403);
        $this->assertEmpty($response['data']);
        $this->assertNull($response['pagination']['total']);
    }

}
