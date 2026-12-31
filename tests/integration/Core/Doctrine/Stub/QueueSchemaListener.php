<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Doctrine\Stub;

use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;

/**
 * Does what Symfony does with the table of the queue: adds a table of the platform, defined in its own way.
 */
final class QueueSchemaListener
{
    public const string TABLE = 'ibexa_binary_file';

    public static bool $isActive = false;

    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        $schema = $args->getSchema();
        if (self::$isActive && !$schema->hasTable(self::TABLE)) {
            $schema->createTable(self::TABLE)->addColumn('another_column', 'integer');
            $args->setSchema($schema);
        }
    }
}
