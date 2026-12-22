<?php
declare(strict_types=1);

namespace App\Controller;

use App\GraphQL\AnalyticsExecutor;
use App\Mcp\Configuration;
use App\Mcp\OAuthRepository;
use App\Mcp\OAuthService;
use Cake\Controller\Controller;
use Cake\Http\Response;
use Cake\Http\ResponseFactory;
use Cake\Http\StreamFactory;
use GraphQL\Language\AST\OperationDefinitionNode;
use GraphQL\Language\Parser;
use GraphQL\Type\Introspection;
use GraphQL\Utils\BuildClientSchema;
use GraphQL\Utils\SchemaPrinter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser as JwtParser;
use League\OAuth2\Server\Exception\OAuthServerException;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Server;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Throwable;

final class McpController extends Controller
{
    public function protectedResource(): Response
    {
        $path = $this->request->getUri()->getPath();
        if (!in_array($path, ['/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp'], true)) {
            return $this->json(404, ['error' => 'not_found']);
        }
        return $this->metadata(false);
    }

    public function authorizationMetadata(): Response
    {
        if ($this->request->getUri()->getPath() !== '/.well-known/oauth-authorization-server') {
            return $this->json(404, ['error' => 'not_found']);
        }
        return $this->metadata(true);
    }

    private function metadata(bool $authorization): Response
    {
        if (!Configuration::enabled()) {
            return $this->json(404, ['error' => 'not_found']);
        }
        $this->request->allowMethod(['get']);
        try {
            $config = new Configuration();
            return $this->json(200, $authorization ? $config->authorizationMetadata() : $config->resourceMetadata());
        } catch (Throwable) {
            return $this->json(503, ['error' => 'server_not_configured']);
        }
    }

    public function index(): Response
    {
        if (!Configuration::enabled() || $this->request->getUri()->getPath() !== '/mcp') {
            return $this->json(404, ['error' => 'not_found']);
        }
        try {
            $config = new Configuration();
            $repo = new OAuthRepository($config);
        } catch (Throwable) {
            return $this->json(503, ['error' => 'server_not_configured']);
        }
        $challenge = 'Bearer resource_metadata="' . $config->metadataUrl() . '", scope="' . Configuration::SCOPE . '"';
        try {
            if (!preg_match('/\ABearer [^\s,]+\z/iD', $this->request->getHeaderLine('Authorization'))) {
                return $this->json(401, ['error' => 'invalid_token'])->withHeader('WWW-Authenticate', $challenge);
            }
            $request = OAuthService::resource($config, $repo)->validateAuthenticatedRequest($this->request);
            // The League resource server already verified this exact bearer signature and dates.
            $jwt = (new JwtParser(new JoseEncoder()))->parse(substr($request->getHeaderLine('Authorization'), 7));
            if ($jwt->claims()->get('iss') !== $config->issuer
                || $request->getAttribute('oauth_client_id') !== $config->resource
                || !OAuthRepository::isAdmin($request->getAttribute('oauth_user_id'))
                || !in_array(Configuration::SCOPE, $request->getAttribute('oauth_scopes', []), true)) {
                return $this->json(403, ['error' => 'insufficient_scope']);
            }
        } catch (OAuthServerException) {
            return $this->json(401, ['error' => 'invalid_token'])->withHeader('WWW-Authenticate', $challenge);
        } catch (Throwable) {
            return $this->json(503, ['error' => 'server_error']);
        }

        // No MCP sessions or subscriptions are required for these two read-only tools.
        if ($request->getMethod() !== 'POST') {
            return $this->json(405, ['error' => 'method_not_allowed'])->withHeader('Allow', 'POST');
        }

        try {
            $annotations = new ToolAnnotations(readOnlyHint: true, destructiveHint: false,
                idempotentHint: true, openWorldHint: false);
            $server = Server::builder()->setServerInfo('CAPS Analytics', '1.0.0')
                ->setInstructions('Read-only CAPS analytics. Discover available queries and filters with graphql_schema.')
                ->withoutModernEra()
                ->addTool(static fn (): string => SchemaPrinter::doPrint(BuildClientSchema::build(
                    AnalyticsExecutor::execute(Introspection::getIntrospectionQuery())['data']
                )), 'graphql_schema', description: 'Discover the current GraphQL schema and query arguments.',
                    annotations: $annotations)
                ->addTool(static fn (string $query, ?array $variables = null, ?string $operationName = null): string
                    => self::query($query, $variables, $operationName), 'graphql_query',
                    description: 'Execute a read-only GraphQL query. Use variables and operationName if needed.',
                    annotations: $annotations, inputSchema: [
                        'type' => 'object',
                        'properties' => [
                            'query' => ['type' => 'string'],
                            'variables' => ['type' => 'object'],
                            'operationName' => ['type' => 'string'],
                        ],
                        'required' => ['query'], 'additionalProperties' => false,
                    ])
                ->build();
            $responseFactory = new ResponseFactory();
            $streamFactory = new StreamFactory();
            $transport = new StreamableHttpTransport($request, $responseFactory, $streamFactory,
                middleware: [new DnsRebindingProtectionMiddleware(
                    allowedHosts: [parse_url($config->resource, PHP_URL_HOST)],
                    allowedOrigins: [$config->issuer],
                    responseFactory: $responseFactory, streamFactory: $streamFactory
                )], maxBodyBytes: 32768);
            return $server->run($transport)->withHeader('Cache-Control', 'no-store');
        } catch (Throwable) {
            return $this->json(500, ['error' => 'server_error']);
        }
    }

    private static function query(string $query, ?array $variables = null, ?string $operationName = null): string
    {
        if (strlen($query) + strlen(json_encode($variables)) > 16384) {
            throw new \InvalidArgumentException('GraphQL request too large');
        }
        $document = Parser::parse($query, ['recursionLimit' => 64, 'maxTokens' => 2500]);
        foreach ($document->definitions as $definition) {
            if ($definition instanceof OperationDefinitionNode && $definition->operation !== 'query') {
                throw new \InvalidArgumentException('Only GraphQL queries are allowed');
            }
        }
        return json_encode(AnalyticsExecutor::execute($query, $variables, $operationName), JSON_THROW_ON_ERROR);
    }

    private function json(int $status, array $data): Response
    {
        return $this->response->withStatus($status)->withType('application/json')
            ->withHeader('Cache-Control', 'no-store')->withStringBody(json_encode($data, JSON_THROW_ON_ERROR));
    }
}
