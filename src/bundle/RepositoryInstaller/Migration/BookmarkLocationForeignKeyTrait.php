<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Migration;

/**
 * Exponential bookmarks a page of its administration with the location 0, which a foreign key to the locations does not
 * allow. The platform deletes the bookmarks of a location itself.
 *
 * @internal
 */
trait BookmarkLocationForeignKeyTrait
{
    /**
     * Finds the key by its column, as its name differs between installations. Does nothing where it is absent.
     *
     * Reads the keys from the database: a "schema_filter" of the project can keep the table out of the schema a migration
     * gets, and the key would stay without a message.
     */
    private function dropBookmarkLocationForeignKey(): void
    {
        // In SQLite, a foreign key is a part of the table and cannot be dropped
        if ($this->isSqlite()) {
            return;
        }

        foreach (['ezcontentbrowsebookmark', 'ibexa_content_bookmark'] as $tableName) {
            foreach ($this->sm->listTableForeignKeys($tableName) as $foreignKey) {
                if (array_map('strtolower', $foreignKey->getLocalColumns()) === ['node_id']) {
                    $this->addSql($this->platform->getDropForeignKeySQL(
                        $foreignKey->getQuotedName($this->platform),
                        $tableName
                    ));
                }
            }
        }
    }
}
