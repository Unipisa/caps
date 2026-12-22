<?php
declare(strict_types=1);

use Migrations\BaseMigration;
use App\Service\Analytics\ChangeTracking;

class CreateCapsChangeFeed extends BaseMigration
{
    public function up(): void
    {
        $this->table('caps_change_sequence', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer')
            ->addColumn('revision', 'biginteger', ['null' => false])
            ->addColumn('epoch', 'string', ['limit' => 32, 'null' => false])
            ->create();
        $this->table('caps_change_events', ['id' => false, 'primary_key' => ['revision']])
            ->addColumn('revision', 'biginteger')
            ->addColumn('resource', 'string', ['limit' => 24, 'null' => false])
            ->addColumn('entity_id', 'integer', ['null' => false])
            ->addColumn('operation', 'string', ['limit' => 8, 'null' => false])
            ->addColumn('category', 'string', ['limit' => 32, 'null' => false])
            ->addColumn('changed_at', 'datetime', ['null' => false])
            ->addIndex(['resource', 'revision'])
            ->create();
        $epoch = bin2hex(random_bytes(16));
        $this->execute("INSERT INTO caps_change_sequence (id, revision, epoch) VALUES (1, 0, '$epoch')");
        ChangeTracking::install($this->getAdapter()->getAdapterType(), fn ($sql) => $this->execute($sql));
    }

    public function down(): void
    {
        ChangeTracking::uninstall($this->getAdapter()->getAdapterType(), fn ($sql) => $this->execute($sql));
        $this->table('caps_change_events')->drop()->save();
        $this->table('caps_change_sequence')->drop()->save();
    }
}
