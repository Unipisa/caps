<?php
declare(strict_types=1);

namespace App\Mcp;

use Cake\Http\Client;
use Cake\Database\Connection;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

/**
 * Restricted CIMD profile for the stable ChatGPT client. No arbitrary client
 * URLs, redirects, externally supplied keys, or unsigned/public-client fallback.
 */
final class ChatGptClientAssertion
{
    private const ASSERTION_TYPE = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';
    private const MAX_LIFETIME = 600;
    private const CLOCK_SKEW = 30;

    public function __construct(private readonly Configuration $config, private readonly Connection $db)
    {
    }

    public function authenticate(ServerRequestInterface $request): void
    {
        $params = $request->getParsedBody();
        $assertion = is_array($params) ? ($params['client_assertion'] ?? null) : null;
        if (!$this->config->usesCimd() || !is_array($params)
            || ($params['client_id'] ?? null) !== Configuration::CHATGPT_CLIENT
            || ($params['client_assertion_type'] ?? null) !== self::ASSERTION_TYPE
            || array_key_exists('client_secret', $params) || $request->hasHeader('Authorization')
            || !is_string($assertion) || strlen($assertion) > 16384) {
            throw OAuthServerException::invalidClient($request);
        }

        try {
            $segments = explode('.', $assertion);
            if (count($segments) !== 3) {
                throw new RuntimeException('Invalid assertion');
            }
            [$headerPart, $claimsPart, $signaturePart] = $segments;
            $header = json_decode(self::decode($headerPart), true, 16, JSON_THROW_ON_ERROR);
            $claims = json_decode(self::decode($claimsPart), true, 16, JSON_THROW_ON_ERROR);
            $signature = self::decode($signaturePart);
            if (!is_array($header) || !is_array($claims) || ($header['alg'] ?? null) !== 'RS256'
                || !is_string($header['kid'] ?? null) || strlen($header['kid']) > 256 || $header['kid'] === ''
                || array_intersect(['crit', 'jku', 'jwk', 'x5u', 'x5c', 'b64'], array_keys($header))) {
                throw new RuntimeException('Unsupported assertion header');
            }

            // Accept the issuer audience required by newer profiles and the
            // exact token endpoint documented by OpenAI's current integration.
            // Never accept another instance, the MCP resource, or multiple audiences.
            $audience = $claims['aud'] ?? null;
            if (is_array($audience) && array_is_list($audience) && count($audience) === 1) {
                $audience = $audience[0];
            }
            $now = time();
            $exp = $claims['exp'] ?? null;
            $iat = $claims['iat'] ?? $now;
            $nbf = $claims['nbf'] ?? $now;
            $jti = $claims['jti'] ?? null;
            if (($claims['iss'] ?? null) !== Configuration::CHATGPT_CLIENT
                || ($claims['sub'] ?? null) !== Configuration::CHATGPT_CLIENT
                || !in_array($audience, [$this->config->issuer, $this->config->tokenUrl()], true)
                || !is_int($exp) || $exp <= $now || $exp > $now + self::MAX_LIFETIME
                || !is_int($iat) || $iat < $now - self::MAX_LIFETIME || $iat > $now + self::CLOCK_SKEW || $iat >= $exp
                || !is_int($nbf) || $nbf > $now + self::CLOCK_SKEW || $nbf >= $exp
                || !is_string($jti) || $jti === '' || strlen($jti) > 256) {
                throw new RuntimeException('Invalid assertion claims');
            }

            $metadata = $this->document(Configuration::CHATGPT_CLIENT);
            $methods = $metadata['token_endpoint_auth_methods_supported'] ?? [$metadata['token_endpoint_auth_method'] ?? null];
            if (($metadata['client_id'] ?? null) !== Configuration::CHATGPT_CLIENT
                || ($metadata['jwks_uri'] ?? null) !== Configuration::CHATGPT_JWKS
                || ($metadata['token_endpoint_auth_signing_alg'] ?? null) !== 'RS256'
                || !is_array($methods) || !in_array('private_key_jwt', $methods, true)
                || !is_array($metadata['redirect_uris'] ?? null)
                || !in_array(Configuration::CHATGPT_REDIRECT, $metadata['redirect_uris'], true)) {
                throw new RuntimeException('Invalid client metadata');
            }
            $jwks = $this->document(Configuration::CHATGPT_JWKS);
            $keys = $jwks['keys'] ?? null;
            if (!is_array($keys) || count($keys) > 64) {
                throw new RuntimeException('Invalid client key set');
            }
            $matches = array_values(array_filter($keys, static fn ($key) =>
                is_array($key) && ($key['kid'] ?? null) === $header['kid']));
            if (count($matches) !== 1) {
                throw new RuntimeException('Unknown signing key');
            }
            $key = self::rsaKey($matches[0]);
            if (openssl_verify($headerPart . '.' . $claimsPart, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
                throw new RuntimeException('Invalid assertion signature');
            }

            // Unique, persistent replay claim, outside the authorization-code
            // transaction: even an unsuccessful PKCE/refresh exchange consumes
            // this assertion. Never store the signed assertion itself.
            $hash = hash('sha256', Configuration::CHATGPT_CLIENT . "\0" . $jti);
            $this->db->execute('DELETE FROM mcp_client_assertions WHERE expires_at <= :now', ['now'=>$now]);
            $this->db->insert('mcp_client_assertions', ['assertion_hash'=>$hash, 'expires_at'=>$exp],
                ['expires_at'=>'biginteger']);
        } catch (\Throwable) {
            // Fail closed on network errors, key rotation, replay, and database
            // errors. Never echo an assertion, a remote document, or a token.
            throw OAuthServerException::invalidClient($request);
        }
    }

    private function document(string $url): array
    {
        // Only constants above are used; disable redirects and enforce TLS.
        $response = (new Client(['timeout'=>5, 'redirect'=>false, 'ssl_verify_peer'=>true,
            'ssl_verify_peer_name'=>true, 'ssl_verify_host'=>true]))->get($url, [], ['headers'=>['Accept'=>'application/json']]);
        $body = $response->getStringBody();
        if (!$response->isOk() || strlen($body) > 65536) {
            throw new RuntimeException('Client document unavailable');
        }
        $json = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($json)) {
            throw new RuntimeException('Invalid client document');
        }
        return $json;
    }

    private static function decode(string $part): string
    {
        if ($part === '' || !preg_match('/\A[A-Za-z0-9_-]+\z/D', $part)) {
            throw new RuntimeException('Invalid base64url');
        }
        $decoded = base64_decode(strtr($part, '-_', '+/'), true);
        if ($decoded === false || rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=') !== $part) {
            throw new RuntimeException('Invalid base64url');
        }
        return $decoded;
    }

    /** Convert the RSA public JWK to a PKCS#1 PEM for OpenSSL verification. */
    private static function rsaKey(array $jwk): \OpenSSLAsymmetricKey
    {
        if (($jwk['kty'] ?? null) !== 'RSA' || ($jwk['alg'] ?? 'RS256') !== 'RS256'
            || ($jwk['use'] ?? 'sig') !== 'sig' || !is_string($jwk['n'] ?? null)
            || !is_string($jwk['e'] ?? null)
            || (isset($jwk['key_ops']) && (!is_array($jwk['key_ops']) || !in_array('verify',$jwk['key_ops'],true)))) {
            throw new RuntimeException('Unsuitable client key');
        }
        $n = self::decode($jwk['n']);
        $e = self::decode($jwk['e']);
        if (strlen($n) < 256 || strlen($n) > 1024 || strlen($e) > 8) {
            throw new RuntimeException('Unsuitable RSA size');
        }
        $integer = static function (string $x): string {
            $x = ltrim($x, "\0");
            if ($x === '') {
                throw new RuntimeException('Invalid RSA integer');
            }
            return self::der(2, (ord($x[0]) & 128 ? "\0" : '') . $x);
        };
        $der = self::der(48, $integer($n) . $integer($e));
        $pem = "-----BEGIN RSA PUBLIC KEY-----\n" . chunk_split(base64_encode($der),64,"\n") . "-----END RSA PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        if ($key === false || (openssl_pkey_get_details($key)['bits'] ?? 0) < 2048) {
            throw new RuntimeException('Invalid RSA public key');
        }
        return $key;
    }

    private static function der(int $tag, string $value): string
    {
        $length = strlen($value);
        $bytes = $length < 128 ? chr($length) : ltrim(pack('N', $length), "\0");
        return chr($tag) . ($length < 128 ? $bytes : chr(128 | strlen($bytes)) . $bytes) . $value;
    }
}
