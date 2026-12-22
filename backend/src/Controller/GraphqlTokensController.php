<?php
declare(strict_types=1);

namespace App\Controller;

use App\Authentication\GraphqlAccess;
use App\Authentication\FileAccess;
use App\Mcp\Configuration as McpConfiguration;
use App\Mcp\OAuthRepository;
use App\Model\Table\GraphqlTokensTable;
use App\View\AppView;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\NotFoundException;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;

final class GraphqlTokensController extends AppController
{
    public function explorer()
    {
        $this->getRequest()->allowMethod(['get']);
        $this->requireAdminSession();
        $this->prepareHtmlResponse();

        return $this->render('explorer');
    }

    private function requireAdminSession(): \App\Model\Entity\User
    {
        $user = GraphqlAccess::sessionUser($this->getRequest());
        if ($user === null || !$user->isAdmin()) {
            throw new ForbiddenException();
        }
        if (!GraphqlAccess::enabled()) {
            throw new NotFoundException();
        }

        return $user;
    }

    private function prepareHtmlResponse(): void
    {
        $this->viewBuilder()->setClassName(AppView::class);
        $this->setResponse($this->getResponse()
            ->withType('html')
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Referrer-Policy', 'no-referrer'));
    }

    public function index()
    {
        $request = $this->getRequest();
        $request->allowMethod(['get', 'post']);
        $user = $this->requireAdminSession();

        // This HTML page displays sensitive information once. Never negotiate exports.
        $this->prepareHtmlResponse();

        /** @var GraphqlTokensTable $tokens */
        $tokens = TableRegistry::getTableLocator()->get('GraphqlTokens');
        $id = (int)$user->id;
        $secret = null;

        if ($request->is('post')) {
            $operation = $request->getData('operation');
            if ($operation === 'create') {
                $label = $request->getData('label');
                $days = $request->getData('days');
                if (!is_string($label) || !is_scalar($days)
                    || !in_array((string)$days, ['30', '90', '365'], true)
                    || trim($label) === '' || mb_strlen(trim($label)) > 100) {
                    throw new BadRequestException(__('Nome o durata del token non validi'));
                }
                $scope = $request->getData('scope', 'graphql');
                if ($scope !== 'graphql' && !($scope === 'files' && FileAccess::enabled())) {
                    throw new BadRequestException('Invalid token scope');
                }
                $secret = $tokens->issue($id, $label, (int)$days, $scope);
            } elseif ($operation === 'revoke') {
                $tokenId = $request->getData('token_id');
                if (!is_scalar($tokenId) || !ctype_digit((string)$tokenId) || (int)$tokenId <= 0
                    || !$tokens->revoke($id, (int)$tokenId)) {
                    throw new NotFoundException();
                }
                $this->Flash->success(__('Token revocato'));
                return $this->redirect(['action' => 'index']);
            } elseif ($operation === 'revoke_mcp' && McpConfiguration::enabled()) {
                (new OAuthRepository(new McpConfiguration()))->revokeUser($id);
                $this->Flash->success(__('Accesso MCP revocato'));
                return $this->redirect(['action' => 'index']);
            } else {
                throw new BadRequestException();
            }
        }

        $mcp = null;
        if (McpConfiguration::enabled()) {
            try {
                $mcp = new McpConfiguration();
            } catch (\Throwable) {
                // Do not expose configuration or secrets in the view.
            }
        }
        $this->set([
            'filesEnabled' => FileAccess::enabled(),
            'mcpEnabled' => McpConfiguration::enabled(),
            'mcpInfo' => $mcp === null ? null : [
                'url' => $mcp->resource, 'clientId' => $mcp->clientId, 'redirectUri' => $mcp->redirectUri,
                'cimd' => $mcp->usesCimd(),
            ],
            'tokens' => $tokens->find()
                ->select(['id', 'label', 'scope', 'created', 'expires_at', 'revoked_at'])
                ->where(['user_id' => $id])
                ->orderBy(['created' => 'DESC', 'id' => 'DESC'])
                ->all(),
            'now' => new DateTime(),
            'lifetimes' => GraphqlTokensTable::LIFETIMES,
            'newToken' => $secret !== null,
        ]);

        $response = $this->render('index');
        if ($secret !== null) {
            // Keep the plaintext out of view variables (including debug view panels).
            $response = $response->withStringBody(str_replace(
                'value="__CAPS_NEW_GRAPHQL_TOKEN__"',
                'value="' . h($secret) . '"',
                (string)$response->getBody(),
            ));
        }

        return $response;
    }
}
