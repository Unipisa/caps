<?php
declare(strict_types=1);

namespace App\Mcp;

use DateInterval;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;
use League\OAuth2\Server\Grant\AuthCodeGrant;
use League\OAuth2\Server\Grant\RefreshTokenGrant;

final class OAuthService
{
    public static function authorization(Configuration $config, OAuthRepository $repo): AuthorizationServer
    {
        // Defuse's authenticated encryption protects authorization codes and refresh tokens.
        $server = new AuthorizationServer($repo, $repo, $repo, $config->privateKey, $config->encryptionKey);
        $code = new AuthCodeGrant($repo, $repo, new DateInterval('PT5M'));
        $code->setRefreshTokenTTL(new DateInterval('P30D'));
        $refresh = new RefreshTokenGrant($repo);
        $refresh->setRefreshTokenTTL(new DateInterval('P30D'));
        $server->enableGrantType($code, new DateInterval('PT15M'));
        $server->enableGrantType($refresh, new DateInterval('PT15M'));
        $server->setDefaultScope(Configuration::SCOPE);
        $server->revokeRefreshTokens(true);
        return $server;
    }

    public static function resource(Configuration $config, OAuthRepository $repo): ResourceServer
    {
        return new ResourceServer($repo, $config->publicKey);
    }
}
