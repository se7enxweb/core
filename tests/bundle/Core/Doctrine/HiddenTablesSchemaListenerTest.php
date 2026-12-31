<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Doctrine;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Ibexa\Bundle\Core\Doctrine\HiddenTablesSchemaListener;
use Ibexa\Bundle\Core\Doctrine\PlatformTablesFilter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(HiddenTablesSchemaListener::class)]
final class HiddenTablesSchemaListenerTest extends TestCase
{
    private PlatformTablesFilter $filter;

    protected function setUp(): void
    {
        $this->filter = new PlatformTablesFilter();
    }

    public function testHiddenTablesAndSequencesAreTakenOut(): void
    {
        $this->filter->hide(['platform', 'platform_id_seq']);

        self::assertSame([false, true, false, true], $this->generateSchema());
    }

    public function testNothingIsTakenOutWithoutTheFilter(): void
    {
        self::assertSame([true, true, true, true], $this->generateSchema());
    }

    /**
     * @return bool[] whether the schema has the table of the platform, the one of the project, and the same for sequences
     */
    private function generateSchema(): array
    {
        $schema = new Schema();
        foreach (['platform', 'project'] as $name) {
            $schema->createTable($name)->addColumn('id', 'integer');
            $schema->createSequence($name . '_id_seq');
        }
        $args = new GenerateSchemaEventArgs(self::createStub(EntityManagerInterface::class), $schema);

        (new HiddenTablesSchemaListener($this->filter))->postGenerateSchema($args);

        $schema = $args->getSchema();

        return [
            $schema->hasTable('platform'),
            $schema->hasTable('project'),
            $schema->hasSequence('platform_id_seq'),
            $schema->hasSequence('project_id_seq'),
        ];
    }
}
