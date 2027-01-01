<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Migration\Fixtures;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Migration4LooksForTable extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // Like the import of the standard data, which needs the table of an earlier migration
        if ($schema->hasTable('runner_test')) {
            $this->addSql('INSERT INTO runner_test (id) VALUES (4)');
        }
    }
}
