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
 * A listener can add tables of the platform to it, as those of Symfony do for the tables of its components. Doctrine would
 * create them again.
 *
 * @internal
 */
final class HiddenTablesSchemaListener
{
    /** After every listener that adds tables */
    public const PRIORITY = -100;

    private PlatformTablesFilter $filter;

    public function __construct(PlatformTablesFilter $filter)
    {
        $this->filter = $filter;
    }

    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        if (!$this->filter->isActive()) {
            return;
        }

        $schema = $args->getSchema();
        foreach ($schema->getTables() as $table) {
            if (!($this->filter)($table)) {
                $schema->dropTable($table->getName());
            }
        }
        foreach ($schema->getSequences() as $sequence) {
            if (!($this->filter)($sequence)) {
                $schema->dropSequence($sequence->getName());
            }
        }
    }
}
