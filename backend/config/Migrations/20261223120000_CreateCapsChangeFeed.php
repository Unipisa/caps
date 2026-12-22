<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Retired migration. Keep the version so installations that have already
 * recorded it and installations that failed partway can both migrate forward.
 * RemoveCapsChangeFeed handles cleanup in a subsequent migration.
 */
class CreateCapsChangeFeed extends BaseMigration
{
    public function up(): void
    {
        // The incremental change feed has been withdrawn.
    }

    public function down(): void
    {
        // No database objects were created by this version of the migration.
    }
}
