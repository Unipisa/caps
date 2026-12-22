<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddGraphqlTokenScope extends BaseMigration
{
    public function change(): void
    {
        $this->table('graphql_tokens')
            ->addColumn('scope', 'string', ['limit' => 16, 'null' => false, 'default' => 'graphql'])
            ->update();
    }
}
