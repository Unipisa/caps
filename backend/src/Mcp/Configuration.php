<?php
declare(strict_types=1);

namespace App\Mcp;

use App\Authentication\GraphqlAccess;
use RuntimeException;

final class Configuration
{
    public const SCOPE = 'mcp:read';
    public const CHATGPT_CLIENT = 'https://chatgpt.com/oauth/client.json';
    public const CHATGPT_REDIRECT = 'https://chatgpt.com/connector_platform_oauth_redirect';
    public const CHATGPT_JWKS = 'https://chatgpt.com/oauth/jwks.json';

    public static function enabled(): bool
    {
        return GraphqlAccess::enabled() && getenv('CAPS_MCP_ENABLED') === 'true';
    }

    public readonly string $mode;
    public readonly string $resource;
    public readonly string $issuer;
    public readonly string $clientId;
    public readonly string $secretHash;
    public readonly string $redirectUri;
    public readonly string $privateKey;
    public readonly string $publicKey;
    public readonly string $encryptionKey;

    public function __construct()
    {
        $this->resource = (string)getenv('CAPS_MCP_URL');
        $this->mode = getenv('CAPS_MCP_CLIENT_MODE') ?: 'static';
        $this->clientId = $this->usesCimd() ? self::CHATGPT_CLIENT : (string)getenv('CAPS_MCP_CLIENT_ID');
        $this->secretHash = $this->usesCimd() ? '' : (string)getenv('CAPS_MCP_CLIENT_SECRET_SHA256');
        $this->redirectUri = $this->usesCimd() ? self::CHATGPT_REDIRECT : (string)getenv('CAPS_MCP_REDIRECT_URI');
        $this->privateKey = (string)getenv('CAPS_MCP_PRIVATE_KEY_FILE');
        $this->publicKey = (string)getenv('CAPS_MCP_PUBLIC_KEY_FILE');
        $key = base64_decode((string)getenv('CAPS_MCP_ENCRYPTION_KEY'), true);
        $url = parse_url($this->resource);
        if (!is_array($url) || ($url['scheme'] ?? '') !== 'https' || empty($url['host'])
            || ($url['path'] ?? '') !== '/mcp' || strlen($this->resource) > 255
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($url))
            || !in_array($this->mode, ['static', 'cimd'], true)
            || (!$this->usesCimd() && (!preg_match('/\A[A-Za-z0-9._-]{1,100}\z/D', $this->clientId)
                || !preg_match('/\A[a-f0-9]{64}\z/D', $this->secretHash)))
            || !filter_var($this->redirectUri, FILTER_VALIDATE_URL)
            || parse_url($this->redirectUri, PHP_URL_SCHEME) !== 'https'
            || parse_url($this->redirectUri, PHP_URL_FRAGMENT) !== null
            || parse_url($this->redirectUri, PHP_URL_USER) !== null
            || !is_readable($this->privateKey) || !is_readable($this->publicKey)
            || $key === false || strlen($key) !== 32) {
            throw new RuntimeException('Invalid CAPS MCP configuration');
        }
        $this->issuer = substr($this->resource, 0, -4);
        $this->encryptionKey = $key;
    }

    public function usesCimd(): bool
    {
        return $this->mode === 'cimd';
    }

    public function tokenUrl(): string
    {
        return $this->issuer . '/oauth/token';
    }

    public function metadataUrl(): string
    {
        return $this->issuer . '/.well-known/oauth-protected-resource/mcp';
    }

    public function scopes(): array
    {
        return [self::SCOPE, 'offline_access'];
    }

    public function resourceMetadata(): array
    {
        return ['resource' => $this->resource, 'authorization_servers' => [$this->issuer],
            'scopes_supported' => $this->scopes(), 'bearer_methods_supported' => ['header']];
    }

    public function authorizationMetadata(): array
    {
        return [
            'issuer' => $this->issuer,
            'authorization_response_iss_parameter_supported' => true,
            'authorization_endpoint' => $this->issuer . '/oauth/authorize',
            'token_endpoint' => $this->tokenUrl(),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'client_id_metadata_document_supported' => $this->usesCimd(),
            'token_endpoint_auth_methods_supported' => $this->usesCimd() ? ['private_key_jwt'] : ['client_secret_basic', 'client_secret_post'],
            ...($this->usesCimd() ? ['token_endpoint_auth_signing_alg_values_supported' => ['RS256']] : []),
            'scopes_supported' => $this->scopes(),
        ];
    }
}
