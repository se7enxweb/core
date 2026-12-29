<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\IO\Migration\FileLister\FileRowReader;

use Doctrine\DBAL\DriverManager;
use Ibexa\Bundle\IO\Migration\FileLister\FileRowReader\LegacyStorageBinaryFileRowReader;
use Ibexa\Bundle\IO\Migration\FileLister\FileRowReader\LegacyStorageFileRowReader;
use Ibexa\Bundle\IO\Migration\FileLister\FileRowReader\LegacyStorageMediaFileRowReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs on a real database: SQLite does not report how many rows a SELECT found.
 */
final class LegacyStorageFileRowReaderTest extends TestCase
{
    /**
     * @param class-string<LegacyStorageFileRowReader> $class
     */
    #[DataProvider('provideReaders')]
    public function testRowsAreCountedAndRead(
        string $class,
        string $table
    ): void {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement("CREATE TABLE $table (filename TEXT NOT NULL, mime_type TEXT NOT NULL)");

        $reader = new $class($connection);
        $reader->init();
        self::assertSame(0, $reader->getCount());

        $connection->insert($table, ['filename' => 'a.pdf', 'mime_type' => 'application/pdf']);
        $connection->insert($table, ['filename' => 'b.mp4', 'mime_type' => 'video/mp4']);

        $reader->init();
        self::assertSame(2, $reader->getCount());
        self::assertSame('application/a.pdf', $reader->getRow());
        self::assertSame(2, $reader->getCount());
        self::assertSame('video/b.mp4', $reader->getRow());
        self::assertNull($reader->getRow());
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function provideReaders(): iterable
    {
        yield 'files' => [LegacyStorageBinaryFileRowReader::class, 'ibexa_binary_file'];
        yield 'media' => [LegacyStorageMediaFileRowReader::class, 'ibexa_media'];
    }
}
