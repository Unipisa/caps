<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class CreateMcpClientAssertions extends BaseMigration
{
    public function change(): void
    {
        $this->table('mcp_client_assertions')
            ->addColumn('assertion_hash', 'string', ['limit'=>64, 'null'=>false])
            ->addColumn('expires_at', 'biginteger', ['null'=>false])
            ->addIndex(['assertion_hash'], ['unique'=>true])
            ->addIndex(['expires_at'])
            ->create();
    }
}
