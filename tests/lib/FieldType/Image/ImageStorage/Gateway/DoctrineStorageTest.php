<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\FieldType\Image\ImageStorage\Gateway;

use Doctrine\DBAL\DriverManager;
use Ibexa\Core\FieldType\Image\ImageStorage\Gateway\DoctrineStorage;
use Ibexa\Core\IO\UrlRedecoratorInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(DoctrineStorage::class)]
final class DoctrineStorageTest extends TestCase
{
    private const int FIELD_ID = 125;
    private const string DIRECTORY = 'var/site/storage/images/5/2/1/0/125-1-eng-GB/';

    /**
     * Two images saved one after the other in the same draft lie in the same directory.
     */
    #[DataProvider('provideFileNames')]
    public function testReferenceToAnotherImageStaysWhenOneIsRemoved(
        string $removedFile,
        string $otherFile
    ): void {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement(
            'CREATE TABLE ibexa_image_file (id INTEGER PRIMARY KEY, contentobject_attribute_id INTEGER, filepath TEXT)'
        );
        $connection->executeStatement('CREATE TABLE ibexa_content_field (id INTEGER, version INTEGER, data_text TEXT)');
        $redecorator = self::createStub(UrlRedecoratorInterface::class);
        $redecorator->method('redecorateFromSource')->willReturnArgument(0);

        $gateway = new DoctrineStorage($redecorator, $connection);
        $gateway->storeImageReference(self::DIRECTORY . $removedFile, self::FIELD_ID);
        $gateway->storeImageReference(self::DIRECTORY . $otherFile, self::FIELD_ID);

        $gateway->removeImageReferences(self::DIRECTORY . $removedFile, 1, self::FIELD_ID);

        self::assertFalse($gateway->isImageReferenced(self::DIRECTORY . $removedFile));
        self::assertTrue($gateway->isImageReferenced(self::DIRECTORY . $otherFile));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideFileNames(): iterable
    {
        yield 'underscore' => ['summer_sale.jpg', 'summer-sale.jpg'];
        yield 'percent sign' => ['50%off.jpg', '50-percent-off.jpg'];
        yield 'names without either' => ['summer.jpg', 'winter.jpg'];
    }
}
