<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class CreateMcpOauthGrants extends BaseMigration
{
    public function change(): void
    {
        $this->table('mcp_oauth_grants')
            ->addColumn('token_hash', 'string', ['limit' => 64, 'null' => false])
            ->addColumn('kind', 'string', ['limit' => 10, 'null' => false])
            ->addColumn('user_id', 'integer', ['null' => false])
            ->addColumn('client_id', 'string', ['limit' => 100, 'null' => false])
            ->addColumn('resource', 'string', ['limit' => 255, 'null' => false])
            ->addColumn('expires_at', 'biginteger', ['null' => false])
            ->addColumn('revoked', 'boolean', ['default' => false, 'null' => false])
            ->addIndex(['token_hash'], ['unique' => true])
            ->addIndex(['user_id'])
            ->addIndex(['expires_at'])
            ->addForeignKey('user_id', 'users', 'id', ['delete' => 'CASCADE'])
            ->create();
    }
}
