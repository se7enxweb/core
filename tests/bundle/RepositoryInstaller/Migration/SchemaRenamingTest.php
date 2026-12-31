<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Migration;

use Ibexa\Bundle\RepositoryInstaller\Migration\SchemaRenaming;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Bundle\RepositoryInstaller\Migration\SchemaRenaming
 */
final class SchemaRenamingTest extends TestCase
{
    public function testAddsNoKeyToTheLocations(): void
    {
        $additions = SchemaRenaming::getAdditions([
            'ezcontentobject_attribute_co_id_ver',
            'ezcontentbrowsebookmark_location_fk',
            'ezcontentbrowsebookmark_user_fk',
            'eznotification',
        ]);

        self::assertSame(
            ['ezcontentobject_attribute_co_id_ver', 'ezcontentbrowsebookmark_user_fk'],
            array_keys($additions)
        );
    }

    /**
     * @testWith ["mysql"]
     *           ["postgresql"]
     *           ["sqlite"]
     */
    public function testRenamingNeitherNeedsNorCreatesTheKeyToTheLocations(string $database): void
    {
        $directory = dirname(__DIR__, 4) . '/src/bundle/RepositoryInstaller/Migration/sql/';

        self::assertStringNotContainsString(
            'bookmark_location_fk',
            (string)file_get_contents($directory . "rename-schema-to-5-0-$database.sql")
        );
    }
}
