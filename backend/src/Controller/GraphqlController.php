<?php
declare(strict_types=1);

namespace App\Controller;

use App\Authentication\GraphqlAccess;
use App\GraphQL\AnalyticsSchema;
use App\GraphQL\BoundedRequestBody;
use App\Service\Analytics\AnalyticsQueries;
use App\Service\Analytics\StudyPlanStatistics;
use Cake\Controller\Controller;
use Cake\Http\Response;
use JsonException;
use RuntimeException;
use Throwable;

final class GraphqlController extends Controller
{
    private const MAX_BODY = 16384;

    public function index(): Response
    {
        if (!GraphqlAccess::enabled()) {
            return $this->json(404, ['errors' => [['message' => 'Not found']]]);
        }
        if ($this->request->getMethod() !== 'POST') {
            return $this->json(405, ['errors' => [['message' => 'POST required']]])->withHeader('Allow', 'POST');
        }
        $status = GraphqlAccess::status($this->request);
        if ($status !== 200) {
            $response = $this->json($status, ['errors' => [['message' => 'Access denied']]]);
            return $status === 401 ? $response->withHeader('WWW-Authenticate', 'Bearer') : $response;
        }
        $mediaType = strtolower(trim(explode(';', $this->request->getHeaderLine('Content-Type'))[0]));
        if ($mediaType !== 'application/json') {
            return $this->json(415, ['errors' => [['message' => 'application/json required']]]);
        }
        try {
            $body = BoundedRequestBody::read($this->request->getBody(), self::MAX_BODY);
        } catch (RuntimeException $exception) {
            return $this->json(400, ['errors' => [['message' => 'Unable to read request body']]]);
        }
        if ($body === null) {
            return $this->json(413, ['errors' => [['message' => 'Request too large']]]);
        }
        try {
            $input = json_decode($body, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return $this->json(400, ['errors' => [['message' => 'Invalid JSON']]]);
        }
        if (!$input instanceof \stdClass || !is_string($input->query ?? null)
            || trim($input->query) === ''
            || (isset($input->variables) && !$input->variables instanceof \stdClass)
            || (isset($input->operationName) && !is_string($input->operationName))) {
            return $this->json(400, ['errors' => [['message' => 'Invalid GraphQL request']]]);
        }
        try {
            $result = AnalyticsSchema::execute(
                $input->query,
                isset($input->variables) ? (array)$input->variables : null,
                $input->operationName ?? null,
                static fn ($year, $degree, $state, $limit) => StudyPlanStatistics::fromConfiguration()
                    ->summarize($year, $degree, $state, $limit),
                [
                    'degrees' => static fn (array $a) => AnalyticsQueries::fromConfiguration()
                        ->degrees($a['academicYear'] ?? null, $a['afterId'] ?? null, $a['limit']),
                    'curricula' => static fn (array $a) => AnalyticsQueries::fromConfiguration()
                        ->curricula($a['academicYear'] ?? null, $a['degreeId'] ?? null, $a['afterId'] ?? null, $a['limit']),
                    'courses' => static fn (array $a) => AnalyticsQueries::fromConfiguration()
                        ->courses($a['search'] ?? null, $a['sector'] ?? null, $a['afterId'] ?? null, $a['limit']),
                    'coursePopularity' => static fn (array $a) => AnalyticsQueries::fromConfiguration()
                        ->coursePopularity($a['academicYear'], $a['degreeId'] ?? null, $a['curriculumId'] ?? null, $a['state'], $a['limit']),
                ]
            );
        } catch (Throwable $exception) {
            return $this->json(500, ['errors' => [['message' => 'GraphQL execution failed']]]);
        }

        return $this->json(200, $result);
    }

    private function json(int $status, array $result): Response
    {
        return $this->response->withStatus($status)->withType('application/json')
            ->withHeader('Cache-Control', 'no-store')
            ->withStringBody(json_encode($result, JSON_THROW_ON_ERROR));
    }
}
