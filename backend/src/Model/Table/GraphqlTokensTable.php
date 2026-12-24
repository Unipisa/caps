<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\I18n\DateTime;
use Cake\ORM\Table;
use InvalidArgumentException;

final class GraphqlTokensTable extends Table
{
    public const PREFIX = 'caps_gql_';
    public const FILE_PREFIX = 'caps_file_';
    public const LIFETIMES = [30, 90, 365];

    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('graphql_tokens');
        $this->setPrimaryKey('id');
        $this->belongsTo('Users');
    }

    /** Return the plaintext once, and persist only its SHA-256 digest. */
    public function issue(int $userId, string $label, int $days, string $scope = 'graphql'): string
    {
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 100 || !in_array($days, self::LIFETIMES, true) || !in_array($scope, ['graphql','files'], true)) {
            throw new InvalidArgumentException('Invalid token label or lifetime');
        }

        $secret = ($scope === 'files' ? self::FILE_PREFIX : self::PREFIX) . bin2hex(random_bytes(32));
        $now = new DateTime();
        $token = $this->newEmptyEntity();
        // Assign trusted server-generated values individually; keep mass assignment disabled.
        $token->set('user_id', $userId);
        $token->set('label', $label);
        $token->set('scope', $scope);
        $token->set('token_hash', hash('sha256', $secret));
        $token->set('created', $now);
        $token->set('expires_at', $now->addDays($days));
        $this->saveOrFail($token);

        return $secret;
    }

    /** This namespace is reserved exclusively for GraphQL bearer tokens. */
    public function findActiveOwner(string $secret, string $scope = 'graphql'): ?int
    {
        if (!in_array($scope, ['graphql','files'], true) || !preg_match(
            '/\A' . ($scope === 'files' ? self::FILE_PREFIX : self::PREFIX) . '[a-f0-9]{64}\z/D', $secret
        )) {
            return null;
        }
        $token = $this->find()
            ->select(['user_id'])
            ->where([
                'token_hash' => hash('sha256', $secret),
                'scope' => $scope,
                'revoked_at IS' => null,
                'expires_at >' => new DateTime(),
            ])
            ->first();

        return $token === null ? null : (int)$token->user_id;
    }

    public function revoke(int $userId, int $id): bool
    {
        return $this->updateAll(
            ['revoked_at' => new DateTime()],
            ['id' => $id, 'user_id' => $userId, 'revoked_at IS' => null],
        ) === 1;
    }
}
