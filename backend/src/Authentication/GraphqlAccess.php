<?php
declare(strict_types=1);

namespace App\Authentication;

use Authentication\IdentityInterface;
use Cake\Core\Configure;
use Cake\ORM\TableRegistry;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Endpoint-scoped access, independent of the legacy administrator bearer token.
 * The configured token is a temporary bootstrap mechanism, not a CAPS session.
 */
final class GraphqlAccess
{
    public static function enabled(): bool
    {
        return Configure::read('Graphql.enabled', getenv('CAPS_GRAPHQL_ENABLED') === 'true') === true;
    }

    public static function matchesToken(ServerRequestInterface $request): bool
    {
        if (!self::enabled() || $request->getMethod() !== 'POST'
            || $request->getUri()->getPath() !== '/api/graphql') {
            return false;
        }
        $hash = (string)Configure::read('Graphql.tokenHash', getenv('CAPS_GRAPHQL_TOKEN_SHA256') ?: '');
        $username = (string)Configure::read('Graphql.username', getenv('CAPS_GRAPHQL_TOKEN_USER') ?: '');
        if ($username === '' || !preg_match('/\A[a-f0-9]{64}\z/D', $hash)) {
            return false;
        }
        $header = $request->getHeaderLine('Authorization');
        if (!preg_match('/\ABearer ([a-f0-9]{64})\z/iD', $header, $matches)) {
            return false;
        }

        return hash_equals($hash, hash('sha256', $matches[1]));
    }

    /**
     * Return 200, 401 or 403. Recheck the stored role on every call.
     * An explicit invalid bearer never falls back to a cookie identity.
     */
    public static function status(ServerRequestInterface $request): int
    {
        $users = TableRegistry::getTableLocator()->get('Users');
        if ($request->hasHeader('Authorization')) {
            if (!self::matchesToken($request)) {
                return 401;
            }
            $username = (string)Configure::read('Graphql.username', getenv('CAPS_GRAPHQL_TOKEN_USER') ?: '');
            $user = $users->find()->where(['username' => $username])->first();
        } else {
            $identity = $request->getAttribute('identity');
            if (!$identity instanceof IdentityInterface) {
                return 401;
            }
            // CAPS User::getIdentifier() returns the username, not the
            // integer primary key. Use both persisted identity fields to
            // avoid resolving a stale session to a different account.
            $username = $identity->getIdentifier();
            $id = $identity->getOriginalData()['id'] ?? null;
            if (!is_string($username) || $username === ''
                || (!is_int($id) && !(is_string($id) && ctype_digit($id)))) {
                return 401;
            }
            $user = $users->find()->where(['id' => $id, 'username' => $username])->first();
        }

        return $user !== null && $user->isAdmin() ? 200 : 403;
    }
}
