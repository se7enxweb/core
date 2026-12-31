<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Doctrine;

use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;

/**
 * Takes the tables that are hidden in the database out of the schema of the entities as well.
 *
 * Symfony adds the table of the queue to it. Its definition is not the one of the platform, so Doctrine would change the
 * table or build it anew, with the jobs that are waiting in it.
 *
 * @internal
 */
final readonly class HiddenTablesSchemaListener
{
    /** After every listener that adds tables */
    public const int PRIORITY = -100;

    public function __construct(private PlatformTablesFilter $filter) {}

    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        if (!$this->filter->isActive()) {
            return;
        }

        $schema = $args->getSchema();
        $editor = $schema->edit();
        foreach ($schema->getTables() as $table) {
            if (!($this->filter)($table->getObjectName()->getUnqualifiedName()->getValue())) {
                $editor->dropTable($table->getObjectName());
            }
        }
        foreach ($schema->getSequences() as $sequence) {
            if (!($this->filter)($sequence->getObjectName()->getUnqualifiedName()->getValue())) {
                $editor->dropSequence($sequence->getObjectName());
            }
        }
        $args->setSchema($editor->create());
    }
}
