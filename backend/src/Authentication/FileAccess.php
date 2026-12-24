<?php
declare(strict_types=1);

namespace App\Authentication;

use App\Model\Table\GraphqlTokensTable;
use App\Service\Analytics\RecordQueries;
use Cake\ORM\TableRegistry;
use Psr\Http\Message\ServerRequestInterface;

final class FileAccess
{
    public static function enabled(): bool
    {
        return GraphqlAccess::enabled() && RecordQueries::enabled() && getenv('CAPS_ANALYTICS_FILES_ENABLED') === 'true';
    }

    /** File-only bearer; never sessions, personal GraphQL bearers or MCP OAuth. */
    public static function status(ServerRequestInterface $request): int
    {
        if (!self::enabled()) {
            return 404;
        }
        if ($request->getMethod() !== 'GET' || !preg_match(
            '~\A/api/files/(documents|proposal-attachments|form-attachments|thesis-attachments)/[1-9][0-9]*\z~D',
            $request->getUri()->getPath()
        )) {
            return 404;
        }
        if (!preg_match('/\ABearer (caps_file_[a-f0-9]{64})\z/iD', $request->getHeaderLine('Authorization'), $matches)) {
            return 401;
        }
        /** @var GraphqlTokensTable $tokens */
        $tokens = TableRegistry::getTableLocator()->get('GraphqlTokens');
        $owner = $tokens->findActiveOwner($matches[1], 'files');
        if ($owner === null) {
            return 401;
        }
        $user = TableRegistry::getTableLocator()->get('Users')->find()->where(['id' => $owner])->first();
        return $user !== null && $user->isAdmin() ? 200 : 403;
    }
}
