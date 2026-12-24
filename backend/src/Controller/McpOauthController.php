<?php
declare(strict_types=1);

namespace App\Controller;

use App\Authentication\GraphqlAccess;
use App\Mcp\Configuration;
use App\Mcp\OAuthRepository;
use App\Mcp\OAuthService;
use Cake\Controller\Controller;
use Cake\Http\Response;
use League\OAuth2\Server\Exception\OAuthServerException;
use Throwable;

final class McpOauthController extends Controller
{
    public function authorize(): Response
    {
        $request = $this->request;
        if (!Configuration::enabled() || $request->getUri()->getPath() !== '/oauth/authorize') {
            return $this->error(404, 'not_found');
        }
        $request->allowMethod(['get', 'post']);
        try {
            $config = new Configuration();
            $repo = new OAuthRepository($config);
            $server = OAuthService::authorization($config, $repo);
            $session = $request->getSession();
            $flow = $request->is('post') ? $request->getData('flow') : $request->getQuery('flow');
            if ($flow === null && $request->is('get')) {
                $params = $request->getQueryParams();
                $this->validateParams($params, $config);
                $server->validateAuthorizationRequest($request);
                $flow = bin2hex(random_bytes(24));
                $session->write('McpOAuth.pending', ['flow' => $flow, 'params' => $params, 'expires' => time() + 600]);
            }
            $pending = $session->read('McpOAuth.pending');
            if (!is_string($flow) || !is_array($pending) || !hash_equals($pending['flow'], $flow)
                || $pending['expires'] < time()) {
                return $this->error(400, 'invalid_request');
            }
            $this->validateParams($pending['params'], $config);
            $authorization = $server->validateAuthorizationRequest($request->withQueryParams($pending['params']));
            $user = GraphqlAccess::sessionUser($request);
            if ($user === null) {
                if ($request->is('post') || $request->hasHeader('Authorization')) {
                    return $this->error(403, 'access_denied');
                }
                $redirect = '/oauth/authorize?flow=' . $flow;
                return $this->response->withStatus(302)->withHeader('Location', '/users/login?redirect=' . rawurlencode($redirect))
                    ->withHeader('Cache-Control', 'no-store')->withHeader('Referrer-Policy', 'no-referrer');
            }
            if (!$user->isAdmin()) {
                $session->delete('McpOAuth.pending');
                return $this->error(403, 'access_denied');
            }
            if ($request->is('get')) {
                // Browsers also apply form-action to the redirect that follows the form submission.
                $callback = parse_url($config->redirectUri);
                $callbackOrigin = 'https://' . $callback['host'] . (isset($callback['port']) ? ':' . $callback['port'] : '');
                $csrf = h((string)$request->getAttribute('csrfToken'));
                $safeFlow = h($flow);
                $client = h($config->clientId);
                $username = h($user->username);
                $html = <<<HTML
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>CAPS — Authorize ChatGPT</title></head>
<body><main><h1>CAPS Analytics — Authorize ChatGPT</h1>
<p>Signed in as <strong>{$username}</strong>.</p>
<p>The registered client <strong>{$client}</strong> is requesting read-only access to CAPS analytics. It can discover the GraphQL schema and retrieve data exposed by it, including analytics returned to ChatGPT. It cannot change CAPS data or use your CAPS session.</p>
<p>You can revoke access from Analytics / API access.</p>
<form action="/oauth/authorize" method="post">
<input type="hidden" name="_csrfToken" value="{$csrf}"><input type="hidden" name="flow" value="{$safeFlow}">
<button name="decision" value="allow" type="submit">Authorize</button>
<button name="decision" value="deny" type="submit">Deny</button>
</form></main></body></html>
HTML;
                return $this->response->withType('html')->withStringBody($html)
                    ->withHeader('Content-Security-Policy', "default-src 'none'; form-action 'self' {$callbackOrigin}; frame-ancestors 'none'; base-uri 'none'")
                    ->withHeader('Cache-Control', 'no-store')->withHeader('Referrer-Policy', 'no-referrer');
            }
            $decision = $request->getData('decision');
            if (!in_array($decision, ['allow', 'deny'], true)) {
                return $this->error(400, 'invalid_request');
            }
            $session->delete('McpOAuth.pending');
            $authorization->setUser($repo->user((string)$user->id));
            $authorization->setAuthorizationApproved($decision === 'allow');
            return $this->authorizationResponse($server->completeAuthorizationRequest($authorization, $this->response), $config);
        } catch (OAuthServerException $e) {
            return $this->authorizationResponse($e->generateHttpResponse($this->response), $config);
        } catch (Throwable) {
            return $this->error(503, 'server_error');
        }
    }

    private function authorizationResponse(Response $response, Configuration $config): Response
    {
        if ($response->hasHeader('Location')) {
            $uri = $response->getHeaderLine('Location');
            $response = $response->withHeader('Location', $uri . (str_contains($uri, '?') ? '&' : '?')
                . 'iss=' . rawurlencode($config->issuer));
        }
        return $response->withHeader('Cache-Control', 'no-store')->withHeader('Referrer-Policy', 'no-referrer');
    }

    private function validateParams(array $params, Configuration $config): void
    {
        if (($params['client_id'] ?? null) !== $config->clientId
            || ($params['redirect_uri'] ?? null) !== $config->redirectUri
            || ($params['response_type'] ?? null) !== 'code'
            || ($params['resource'] ?? null) !== $config->resource
            || ($params['code_challenge_method'] ?? null) !== 'S256'
            || !is_string($params['code_challenge'] ?? null)
            || !preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $params['code_challenge'])
            || !is_string($params['scope'] ?? Configuration::SCOPE)
            || !in_array(Configuration::SCOPE, explode(' ', $params['scope'] ?? Configuration::SCOPE), true)
            || !is_string($params['state'] ?? null) || strlen($params['state']) > 1024 || $params['state'] === '') {
            throw OAuthServerException::invalidRequest('authorization');
        }
    }

    public function token(): Response
    {
        $request = $this->request;
        if (!Configuration::enabled() || $request->getUri()->getPath() !== '/oauth/token') {
            return $this->error(404, 'not_found');
        }
        $request->allowMethod(['post']);
        if (strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0])) !== 'application/x-www-form-urlencoded') {
            return $this->error(415, 'invalid_request');
        }
        try {
            $config = new Configuration();
            $params = $request->getParsedBody();
            if (!is_array($params) || ($params['resource'] ?? null) !== $config->resource
                || !in_array($params['grant_type'] ?? null, ['authorization_code', 'refresh_token'], true)) {
                return $this->error(400, 'invalid_request');
            }
            $repo = new OAuthRepository($config);
            $request = $repo->authenticateTokenRequest($request);
            $server = OAuthService::authorization($config, $repo);
            return $repo->db->transactional(fn () => $server->respondToAccessTokenRequest($request, $this->response))
                ->withHeader('Cache-Control', 'no-store')->withHeader('Pragma', 'no-cache');
        } catch (OAuthServerException $e) {
            return $e->generateHttpResponse($this->response)->withHeader('Cache-Control', 'no-store');
        } catch (Throwable) {
            return $this->error(503, 'server_error');
        }
    }

    private function error(int $status, string $error): Response
    {
        return $this->response->withStatus($status)->withType('application/json')
            ->withHeader('Cache-Control', 'no-store')->withStringBody(json_encode(['error' => $error]));
    }
}
