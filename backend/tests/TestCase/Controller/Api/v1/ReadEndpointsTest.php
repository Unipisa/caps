<?php
declare(strict_types=1);
namespace App\Test\TestCase\Controller\Api\v1;

use App\Test\TestCase\Controller\EndpointTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ReadEndpointsTest extends EndpointTestCase
{
    public static function catalogueReads(): array
    {
        $cases = [];
        foreach (['owner', 'other', 'supervisor', 'admin', 'bearer'] as $actor) {
            foreach ([
                ['degrees', [1, 2], 'name', 'Mathematics'],
                ['degrees?enabled=true', [1], 'name', 'Mathematics'],
                ['curricula?degree_id=1', [1], 'name', 'Algebra'],
                ['exams', [1], 'code', 'GEO'],
                ['groups?degree_id=1', [1], 'name', 'Gruppo di prova'],
                ['degree_sessions', [1], 'name', 'June session'],
                ['degree-sessions', [1], 'name', 'June session'],
                ['form_templates?enabled=true', [1], 'name', 'Enabled request'],
                ['form-templates?enabled=true', [1], 'name', 'Enabled request'],
            ] as [$path, $ids, $field, $value]) {
                $cases["$actor/$path"] = [$actor, $path, $ids, $field, $value];
            }
        }
        return $cases;
    }

    #[DataProvider('catalogueReads')]
    public function testCatalogueListsReturnExpectedRecords(string $actor, string $path, array $ids, string $field, string $value): void
    {
        $this->asActor($actor);
        $this->api('get', $path);
        $response = $this->apiResponse();
        $this->assertSame($ids, $this->recordIds($response['data']));
        $this->assertSame($value, $response['data'][0][$field]);
        $this->assertSame(count($ids), $response['pagination']['total']);
    }

    public static function catalogueItems(): array
    {
        return [
            ['degrees/1', 'name', 'Mathematics'], ['curricula/1', 'name', 'Algebra'],
            ['groups/1', 'name', 'Gruppo di prova'], ['degree_sessions/1', 'name', 'June session'],
            ['form_templates/1', 'name', 'Enabled request'],
        ];
    }

    #[DataProvider('catalogueItems')]
    public function testCatalogueItemsAndMissingRecords(string $path, string $field, string $value): void
    {
        $this->asActor('owner');
        $this->api('get', $path);
        $data = $this->apiResponse()['data'];
        $this->assertSame(1, $data['id']);
        $this->assertSame($value, $data[$field]);
        if ($path === 'degrees/1') {
            $this->assertSame([1], $this->recordIds($data['curricula']));
            $this->assertSame([1], $this->recordIds($data['groups']));
        }
        if ($path === 'curricula/1') {
            $this->assertSame('Mathematics', $data['degree']['name']);
            $this->assertArrayHasKey('compulsory_exams', $data);
        }
        $this->api('get', preg_replace('~/1$~', '/99999', $path));
        $this->assertResponseCode(404);
    }

    public static function privateItems(): array
    {
        $cases = [];
        foreach (['forms', 'proposals', 'users', 'thesis_defenses'] as $resource) {
            foreach (['owner', 'other', 'supervisor', 'admin', 'bearer'] as $actor) {
                $allowed = in_array($actor, ['owner', 'admin', 'bearer'], true)
                    || ($resource === 'proposals' && $actor === 'supervisor');
                $cases["$resource/$actor"] = [$resource, $actor, $allowed];
            }
        }
        return $cases;
    }

    #[DataProvider('privateItems')]
    public function testPrivateItemsEnforceOwnership(string $resource, string $actor, bool $allowed): void
    {
        $this->asActor($actor);
        $this->api('get', "$resource/1");
        $response = $this->apiResponse($allowed ? 200 : 403);
        if (!$allowed) {
            $this->assertEmpty($response['data']);
            $this->assertResponseNotContains('owner draft');
            $this->assertResponseNotContains('Thesis 1');
            return;
        }
        $data = $response['data'];
        $this->assertSame(1, $data['id']);
        if ($resource === 'forms') {
            $this->assertSame(['answer' => 'owner draft'], $data['data']);
            $this->assertSame('Enabled request', $data['form_template']['name']);
        } elseif ($resource === 'proposals') {
            $this->assertSame('Algebra', $data['curriculum']['name']);
            $this->assertSame(1, $data['user_id']);
        } elseif ($resource === 'users') {
            $this->assertSame('mario.rossi', $data['username']);
            $this->assertSame([1], $this->recordIds($data['documents']));
            $this->assertArrayNotHasKey('data', $data['documents'][0]);
        } else {
            $this->assertSame('Thesis 1', $data['title']);
            $this->assertSame('Advisor 1', $data['thesis_defense_advisors'][0]['name']);
            $this->assertSame('June session', $data['degree_session']['name']);
            $this->assertArrayNotHasKey('data', $data['thesis_defense_attachments'][0]);
        }
    }

    public static function privateLists(): array
    {
        $cases = [];
        foreach (['forms', 'proposals', 'thesis_defenses'] as $resource) {
            foreach (['owner', 'other', 'supervisor', 'admin', 'bearer'] as $actor) {
                $ownerQuery = $actor === 'owner' ? '?user_id=1' : '';
                $allowed = in_array($actor, ['owner', 'admin', 'bearer'], true)
                    || ($resource === 'proposals' && $actor === 'supervisor');
                $ids = $resource === 'thesis_defenses' ? [1, 2] : [1, 2, 3, 4, 5];
                if ($actor === 'owner') {
                    $ids = $resource === 'thesis_defenses' ? [1] : [1, 3, 4, 5];
                }
                $cases["$resource/$actor"] = [$actor, $resource . $ownerQuery, $allowed, $ids];
            }
        }
        foreach (['owner', 'other', 'supervisor', 'admin', 'bearer'] as $actor) {
            $staff = in_array($actor, ['supervisor', 'admin', 'bearer'], true);
            $cases["documents/$actor"] = [$actor, 'documents', true, $staff ? [1, 2] : ($actor === 'owner' ? [1] : [])];
            $cases["attachments/$actor"] = [$actor, 'form_attachments', true,
                in_array($actor, ['admin', 'bearer'], true) ? [1, 2] : ($actor === 'supervisor' ? [] : [$actor === 'owner' ? 1 : 2])];
            $cases["logs/$actor"] = [$actor, 'logs', in_array($actor, ['admin', 'bearer'], true), [1]];
        }
        return $cases;
    }

    #[DataProvider('privateLists')]
    public function testPrivateListsReturnOnlyAllowedRecords(string $actor, string $path, bool $allowed, array $ids): void
    {
        $this->asActor($actor);
        $this->api('get', $path);
        $response = $this->apiResponse($allowed ? 200 : 403);
        if (!$allowed) {
            $this->assertEmpty($response['data']);
            $this->assertNull($response['pagination']['total']);
            return;
        }
        $actual = $this->recordIds($response['data']);
        sort($actual);
        $this->assertSame($ids, $actual);
        if (str_starts_with($path, 'form_attachments') || str_starts_with($path, 'documents')) {
            foreach ($response['data'] as $row) {
                $this->assertArrayNotHasKey('data', $row);
            }
        }
    }

    public static function paginatedResources(): array
    {
        return [['forms'], ['proposals']];
    }

    #[DataProvider('paginatedResources')]
    public function testFilteringSortingAndPaginationHaveExactResults(string $resource): void
    {
        $this->asActor('owner');
        $this->api('get', "$resource?user_id=1&_sort=state&_direction=asc&_limit=2&_offset=1");
        $response = $this->apiResponse();
        $this->assertSame([1, 5], $this->recordIds($response['data']));
        $this->assertSame(['offset' => 1, 'limit' => 2, 'total' => 4, 'sort' => 'state', 'direction' => 'asc'], $response['pagination']);
        $this->api('get', "$resource?user_id=1&state=submitted");
        $this->assertSame([3], $this->recordIds($this->apiResponse()['data']));
        $this->api('get', "$resource?user_id=1&_offset=99");
        $this->assertSame([], $this->apiResponse()['data']);
    }

    public static function templateAccess(): array
    {
        return [['owner', false], ['supervisor', false], ['admin', true], ['bearer', true]];
    }

    #[DataProvider('templateAccess')]
    public function testDisabledTemplatesAreRestricted(string $actor, bool $allowed): void
    {
        $this->asActor($actor);
        $this->api('get', 'form_templates/2');
        $response = $this->apiResponse($allowed ? 200 : 403);
        if ($allowed) {
            $this->assertSame('Hidden request', $response['data']['name']);
        } else {
            $this->assertEmpty($response['data']);
        }
    }

    public static function protectedReads(): array
    {
        return array_map(static fn($p) => [$p], [
            'status', 'degrees', 'degrees/1', 'curricula', 'curricula/1', 'exams', 'groups', 'groups/1',
            'degree_sessions', 'degree_sessions/1', 'form_templates?enabled=true', 'form_templates/1',
            'users/1', 'forms?user_id=1', 'forms/1', 'proposals?user_id=1', 'proposals/1', 'documents',
            'form_attachments', 'form_auths', 'logs', 'dashboard', 'thesis_defenses?user_id=1',
            'thesis_defenses/1', 'thesis_defense_attachments/1/download',
        ]);
    }

    #[DataProvider('protectedReads')]
    public function testAnonymousReadsRequireLogin(string $path): void
    {
        $this->api('get', $path);
        $this->assertRedirectContains('/?redirect=');
        $this->assertResponseNotContains('owner draft');
        $this->assertResponseNotContains('owner document');
    }

    public function testSharingSecretIsScopedToOneProposal(): void
    {
        $this->asActor('other');
        $this->api('get', 'proposals/1?secret=' . urlencode('Lorem ipsum dolor sit amet'));
        $this->assertSame(1, $this->apiResponse()['data']['id']);
        $this->api('get', 'proposals/3');
        $this->assertEmpty($this->apiResponse(403)['data']);
    }

    public function testInvalidFilterValuesAreRejected(): void
    {
        $this->asActor('owner');
        foreach (['degrees?enabled=invalid', 'forms?user_id=1&state=invalid', 'forms?user_id=1&_sort=state&_direction=invalid'] as $path) {
            $this->api('get', $path);
            $this->assertResponseCode(400, substr(strip_tags((string)$this->_response->getBody()), 0, 2000));
        }
    }

    public function testAdminFormAuthorizationsExcludeSecrets(): void
    {
        $this->seed('FormAuths', ['id' => 1, 'form_id' => 1, 'email' => 'reviewer@example.test', 'secret' => 'private-form-secret']);
        $this->asActor('admin');
        $this->api('get', 'form_auths?form_id=1');
        $data = $this->apiResponse()['data'];
        $this->assertSame([1], $this->recordIds($data));
        $this->assertSame('reviewer@example.test', $data[0]['email']);
        $this->assertArrayNotHasKey('secret', $data[0]);
    }
}
