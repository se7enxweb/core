<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Imagine\VariationPurger;

use Doctrine\DBAL\DriverManager;
use Ibexa\Bundle\Core\Imagine\VariationPurger\LegacyStorageImageFileRowReader;
use PHPUnit\Framework\TestCase;

/**
 * Runs on a real database: SQLite does not report how many rows a SELECT found.
 */
final class LegacyStorageImageFileRowReaderTest extends TestCase
{
    public function testRowsAreCountedAndRead(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE ibexa_image_file (filepath TEXT NOT NULL)');
        $connection->insert('ibexa_image_file', ['filepath' => 'var/images/a.png']);
        $connection->insert('ibexa_image_file', ['filepath' => 'var/images/b.png']);

        $reader = new LegacyStorageImageFileRowReader($connection);
        $reader->init();

        self::assertSame(2, $reader->getCount());
        self::assertSame('var/images/a.png', $reader->getRow());
        self::assertSame('var/images/b.png', $reader->getRow());
        self::assertNull($reader->getRow());
    }
}
