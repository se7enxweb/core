<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Closure;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Ibexa\Contracts\Core\Persistence\Content\ContentInfo;
use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\FieldValue;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Core\Base\Exceptions\ForbiddenException;
use Ibexa\Core\FieldType\BinaryBase\BinaryBaseStorage;
use Ibexa\Core\FieldType\BinaryFile\BinaryFileStorage;
use Ibexa\Core\FieldType\Image\ImageStorage;
use Ibexa\Core\FieldType\Keyword\KeywordStorage;
use Ibexa\Core\FieldType\MapLocation\MapLocationStorage;
use Ibexa\Core\FieldType\Media\MediaStorage;
use Ibexa\Core\FieldType\Opaque\MongoDbVersionTableStorage;
use Ibexa\Core\FieldType\Url\UrlStorage;
use Ibexa\Core\FieldType\User\UserStorage;
use Ibexa\Core\IO\UrlRedecoratorInterface;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\DoctrineSchema\MongoDb\Exception\MissingValueException;
use Ibexa\DoctrineSchema\MongoDb\Exception\TransactionConflictException;
use Ibexa\DoctrineSchema\MongoDb\IdGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Throwable;

/**
 * The tables that field types have for themselves.
 */
final class FieldStorageTest extends BaseGatewayComparisonTestCase
{
    private const int FIELD_WITH_VERSIONS = 700;

    protected function insertFixtures(): void
    {
        parent::insertFixtures();
        foreach ([1, 2, 3] as $versionNo) {
            $this->getDatabaseConnection()->insert(ContentGateway::CONTENT_FIELD_TABLE, [
                'id' => self::FIELD_WITH_VERSIONS,
                'version' => $versionNo,
                'contentobject_id' => 4,
                'content_type_field_definition_id' => 4,
                'data_type_string' => 'ibexa_keyword',
                'language_code' => 'eng-US',
                'language_id' => 2,
                'sort_key_int' => 0,
                'sort_key_string' => '',
            ]);
        }
        // SQLite does this for a foreign key only when it is told to
        $this->getDatabaseConnection()->executeStatement('PRAGMA foreign_keys = ON');
    }

    protected function tearDown(): void
    {
        if (MongoDbDatabase::getUrl() !== null) {
            $this->getDatabaseConnection()->executeStatement('PRAGMA foreign_keys = OFF');
        }
        parent::tearDown();
    }

    /**
     * @param callable(KeywordStorage\Gateway): mixed $call
     */
    #[DataProvider('provideKeywordCalls')]
    public function testKeywords(callable $call): void
    {
        $sql = new KeywordStorage\Gateway\DoctrineStorage($this->getDatabaseConnection());
        $mongoDb = new KeywordStorage\Gateway\MongoDbStorage($this->storage);

        $this->assertSameBehavior(
            static fn (): mixed => $call($sql),
            static fn (): mixed => $call($mongoDb),
            ['ibexa_keyword', 'ibexa_keyword_field_link']
        );
    }

    /**
     * @return iterable<string, array{callable(KeywordStorage\Gateway): mixed}>
     */
    public static function provideKeywordCalls(): iterable
    {
        $load = static function (
            KeywordStorage\Gateway $gateway,
            int $id,
            int $version
        ): mixed {
            $field = self::createField($id, $version);
            $gateway->getFieldData($field);

            return $field->value->externalData;
        };
        yield 'stored' => [static function (KeywordStorage\Gateway $gateway) use ($load): mixed {
            $gateway->storeFieldData(self::createField(500, 1, ['red', 'Green', '2024']), 2);

            return $load($gateway, 500, 1);
        }];
        yield 'shared and changed' => [static function (KeywordStorage\Gateway $gateway) use ($load): mixed {
            $gateway->storeFieldData(self::createField(500, 1, ['red', 'green']), 2);
            $gateway->storeFieldData(self::createField(500, 2, ['red']), 2);
            $gateway->storeFieldData(self::createField(501, 1, ['Red', 'green']), 2);
            $gateway->storeFieldData(self::createField(501, 1, ['blue']), 2);
            $gateway->storeFieldData(self::createField(502, 1, ['red']), 1);

            return [$load($gateway, 500, 1), $load($gateway, 500, 2), $load($gateway, 501, 1)];
        }];
        yield 'emptied and deleted' => [static function (KeywordStorage\Gateway $gateway) use ($load): mixed {
            $gateway->storeFieldData(self::createField(500, 1, ['red', 'green']), 2);
            $gateway->storeFieldData(self::createField(501, 1, ['red', 'blue']), 2);
            $gateway->storeFieldData(self::createField(500, 1, []), 2);
            $gateway->deleteFieldData(501, 1);

            return $load($gateway, 501, 1);
        }];
        yield 'linked by Exponential' => [static function (KeywordStorage\Gateway $gateway) use ($load): mixed {
            // Version 0 stands for all versions
            $gateway->storeFieldData(self::createField(500, 0, ['red', 'green']), 2);
            $results = [$load($gateway, 500, 1), $load($gateway, 500, 2)];
            $gateway->storeFieldData(self::createField(500, 2, ['blue']), 2);
            array_push($results, $load($gateway, 500, 1), $load($gateway, 500, 2));
            $gateway->deleteFieldData(500, 2);
            $results[] = $load($gateway, 500, 1);

            return $results;
        }];
        yield 'linked by Exponential, one version emptied' => [
            static function (KeywordStorage\Gateway $gateway) use ($load): mixed {
                $gateway->storeFieldData(self::createField(self::FIELD_WITH_VERSIONS, 0, ['red', 'green']), 2);
                $gateway->storeFieldData(self::createField(self::FIELD_WITH_VERSIONS, 2, []), 2);

                return array_map(
                    static fn (int $version): mixed => $load($gateway, self::FIELD_WITH_VERSIONS, $version),
                    [1, 2, 3]
                );
            },
        ];
        yield 'linked by Exponential, versions deleted' => [
            static function (KeywordStorage\Gateway $gateway) use ($load): mixed {
                $gateway->storeFieldData(self::createField(self::FIELD_WITH_VERSIONS, 0, ['red', 'green']), 2);
                $gateway->deleteFieldData(self::FIELD_WITH_VERSIONS, 2);

                return $load($gateway, self::FIELD_WITH_VERSIONS, 1);
            },
        ];
        yield 'type of the field' => [static function (KeywordStorage\Gateway $gateway): mixed {
            return $gateway->getContentTypeId(self::createField(1, 1));
        }];
        yield 'type of an unknown field' => [static function (KeywordStorage\Gateway $gateway): mixed {
            $field = self::createField(1, 1);
            $field->fieldDefinitionId = 99999;

            return $gateway->getContentTypeId($field);
        }];
    }

    public function testMapLocations(): void
    {
        $call = static function (MapLocationStorage\Gateway $gateway): array {
            $version = self::createVersion(4, 1);
            $munich = ['latitude' => 48.137, 'longitude' => 11.575, 'address' => 'Munich'];
            $results = [];
            foreach ([$munich, ['latitude' => 0, 'address' => ''] + $munich, null] as $i => $data) {
                $field = self::createField(500, 1, $data);
                $results[] = [$gateway->storeFieldData($version, $field), $field->value->data];
                $gateway->storeFieldData($version, self::createField(510 + $i, 1, $munich));
                $loaded = self::createField(500, 1);
                $gateway->getFieldData($version, $loaded);
                $results[] = [$loaded->value->externalData];
            }
            $gateway->deleteFieldData($version, []);
            $gateway->deleteFieldData($version, [510, 511]);

            return $results;
        };

        $this->assertSameBehavior(
            fn (): mixed => $call(new MapLocationStorage\Gateway\DoctrineStorage($this->getDatabaseConnection())),
            fn (): mixed => $call(new MapLocationStorage\Gateway\MongoDbStorage($this->storage)),
            ['ibexa_map_location']
        );
    }

    public function testFiles(): void
    {
        $call = static fn (BinaryBaseStorage\Gateway $gateway): array => self::storeFiles(
            $gateway,
            ['downloadCount' => 3],
            ['downloadCount' => 0]
        );

        $this->assertSameBehavior(
            fn (): mixed => $call(new BinaryFileStorage\Gateway\DoctrineStorage($this->getDatabaseConnection())),
            fn (): mixed => $call(new BinaryFileStorage\Gateway\MongoDbStorage($this->storage)),
            ['ibexa_binary_file']
        );
    }

    public function testMedia(): void
    {
        $data = ['hasController' => true, 'autoplay' => false, 'loop' => true, 'width' => 640, 'height' => 480];
        $call = static fn (BinaryBaseStorage\Gateway $gateway): array => self::storeFiles(
            $gateway,
            $data,
            ['autoplay' => true, 'width' => 0] + $data
        );

        $this->assertSameBehavior(
            fn (): mixed => $call(new MediaStorage\Gateway\DoctrineStorage($this->getDatabaseConnection())),
            fn (): mixed => $call(new MediaStorage\Gateway\MongoDbStorage($this->storage)),
            ['ibexa_media']
        );
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $changed
     *
     * @return array<mixed>
     */
    private static function storeFiles(
        BinaryBaseStorage\Gateway $gateway,
        array $data,
        array $changed
    ): array {
        $version = self::createVersion(4, 1);
        $first = ['id' => 'application/one.pdf', 'mimeType' => 'application/pdf', 'fileName' => 'One.pdf'];
        $second = ['id' => 'video/two.mp4', 'mimeType' => 'video/mp4', 'fileName' => 'Two.mp4'];
        $gateway->storeFileReference($version, self::createField(500, 1, $first + $data));
        $gateway->storeFileReference($version, self::createField(501, 1, $first + $data));
        $gateway->storeFileReference($version, self::createField(502, 1, $second + $data));
        $gateway->storeFileReference($version, self::createField(502, 1, $second + $data));
        $gateway->storeFileReference($version, self::createField(501, 1, $second + $changed));
        $gateway->storeFileReference(self::createVersion(4, 2), self::createField(500, 2, $first + $changed));

        $results = [
            [$gateway->getFileReferenceData(500, 1)],
            [$gateway->getFileReferenceData(501, 1)],
            [$gateway->getFileReferenceData(999, 1)],
            [$gateway->getReferencedFiles([500, 502], 1)],
            [$gateway->getReferencedFiles([], 1)],
            $gateway->countFileReferences(['application/one.pdf', 'video/two.mp4', 'video/none.mp4']),
            $gateway->countFileReferences([]),
        ];
        $gateway->removeFileReference(500, 2);
        $gateway->removeFileReferences([501, 502], 1);
        $gateway->removeFileReferences([], 1);

        return $results;
    }

    public function testUrls(): void
    {
        $call = static function (UrlStorage\Gateway $gateway): array {
            $one = (int)$gateway->insertUrl('https://example.com/one');
            $two = (int)$gateway->insertUrl('https://example.com/two');
            // The first link is made twice, as when a version is saved again
            foreach ([[$one, 500, 1], [$one, 500, 1], [$two, 500, 1], [$two, 501, 1], [$one, 502, 1]] as [$url, $field, $version]) {
                $gateway->linkUrl($url, $field, $version);
            }
            $results = [
                $gateway->getIdUrlMap([$one, $two, 99999]),
                $gateway->getIdUrlMap([]),
                $gateway->getUrlIdMap(['https://example.com/two', 'https://example.com/none']),
                $gateway->getUrlIdMap([]),
            ];
            $gateway->unlinkUrl(500, 1, [$one]);
            $gateway->unlinkUrl(501, 1);
            $gateway->unlinkUrl(999, 1);

            return $results;
        };

        $this->assertSameBehavior(
            fn (): mixed => $call(new UrlStorage\Gateway\DoctrineStorage($this->getDatabaseConnection())),
            fn (): mixed => $call(new UrlStorage\Gateway\MongoDbStorage($this->storage)),
            ['ibexa_url', 'ibexa_url_content_link']
        );
    }

    /**
     * A field of Exponential can have the ID of a URL in its own data and no link.
     *
     * @param string[] $siteDataNames
     */
    #[TestWith([['ezpublish-version', 'ezpublish-release'], true])]
    #[TestWith([['ezpublish-version', 'ibexa-release'], false])]
    #[TestWith([['ibexa-release'], false])]
    #[TestWith([[], false])]
    public function testUnusedUrlsStayInADatabaseOfExponential(
        array $siteDataNames,
        bool $isKept
    ): void {
        $this->storage->deleteAll('ibexa_site_data');
        foreach ($siteDataNames as $name) {
            $this->storage->insert('ibexa_site_data', ['name' => $name, 'value' => '1']);
        }
        $gateway = new UrlStorage\Gateway\MongoDbStorage($this->storage);
        $id = $gateway->insertUrl('https://example.com/one');
        $gateway->linkUrl($id, 500, 1);
        $gateway->unlinkUrl(500, 1);

        self::assertSame(0, $this->storage->count('ibexa_url_content_link', ['url_id' => $id]));
        self::assertSame($isKept ? [$id => 'https://example.com/one'] : [], $gateway->getIdUrlMap([$id]));
    }

    /**
     * An Exponential data type has documents of its own per version, which the platform copies without knowing them.
     */
    public function testRowsOfAnExponentialDataTypeAreCopied(): void
    {
        $connection = $this->storage->getConnection();
        $connection->runOutsideTransaction(['delete' => 'ezmultipricedata', 'deletes' => [['q' => (object)[], 'limit' => 0]]]);
        $connection->insertMany('ezmultipricedata', [
            ['id' => 7, 'contentobject_attr_id' => 500, 'contentobject_attr_version' => 1, 'currency_code' => 'EUR'],
            ['id' => 8, 'contentobject_attr_id' => 500, 'contentobject_attr_version' => 1, 'currency_code' => 'USD'],
            ['id' => 9, 'contentobject_attr_id' => 501, 'contentobject_attr_version' => 1, 'currency_code' => 'NOK'],
        ]);
        $storage = new MongoDbVersionTableStorage(
            $connection,
            new IdGenerator($connection),
            'ezmultipricedata',
            'contentobject_attr_id',
            'contentobject_attr_version'
        );
        $load = static fn (int $fieldId, int $versionNo): array => $connection->find(
            'ezmultipricedata',
            ['contentobject_attr_id' => $fieldId, 'contentobject_attr_version' => $versionNo],
            ['sort' => ['id' => 1]]
        );

        $original = self::createField(500, 1);
        $storage->copyLegacyField(self::createVersion(4, 2), self::createField(500, 2), $original);
        // The rows are there already
        $storage->copyLegacyField(self::createVersion(4, 2), self::createField(500, 2), $original);

        $copies = $load(500, 2);
        self::assertSame(['EUR', 'USD'], array_column($copies, 'currency_code'));
        self::assertSame([], array_intersect([7, 8, 9], array_column($copies, 'id')));
        self::assertCount(2, array_unique(array_column($copies, 'id')));
        self::assertSame([7, 8], array_column($load(500, 1), 'id'));

        // A copy of the content item has new fields
        $storage->getFieldData(self::createVersion(4, 2), $original);
        $new = self::createField(600, 1, $original->value->externalData);
        $storage->storeFieldData(self::createVersion(5, 1), $new);
        self::assertSame(['EUR', 'USD'], array_column($load(600, 1), 'currency_code'));

        $storage->deleteFieldData(self::createVersion(4, 1), [500, 501]);
        self::assertSame([], [...$load(500, 1), ...$load(501, 1)]);
        self::assertCount(2, $load(500, 2));
    }

    /**
     * @param callable(UserStorage\Gateway): mixed $call
     */
    #[DataProvider('provideUserCalls')]
    public function testUsers(callable $call): void
    {
        $sql = new UserStorage\Gateway\DoctrineStorage($this->getDatabaseConnection());
        $mongoDb = new UserStorage\Gateway\MongoDbStorage($this->storage);

        $this->assertSameBehavior(
            static fn (): mixed => $call($sql),
            static fn (): mixed => $call($mongoDb),
            ['ibexa_user', 'ibexa_user_setting', 'ibexa_content_bookmark']
        );
    }

    /**
     * @return iterable<string, array{callable(UserStorage\Gateway): mixed}>
     */
    public static function provideUserCalls(): iterable
    {
        $data = [
            'login' => 'editor',
            'email' => 'editor@example.com',
            'passwordHash' => 'hash',
            'passwordHashType' => 7,
            'passwordUpdatedAt' => null,
            'enabled' => true,
            'maxLogin' => 5,
        ];
        yield 'loaded' => [static fn (UserStorage\Gateway $g): array => [
            $g->getFieldData(0, 14),
            $g->getFieldData(0, 10),
            $g->getFieldData(0, 99999),
            $g->getFieldData(99999),
        ]];
        yield 'loaded by its field' => [static fn (UserStorage\Gateway $g): array => $g->getFieldData(30)];
        yield 'new' => [static fn (UserStorage\Gateway $g): array => [
            $g->storeFieldData(self::createVersion(4, 1), self::createField(500, 1, $data)),
            $g->getFieldData(500, 4),
        ]];
        yield 'changed' => [static fn (UserStorage\Gateway $g): array => [
            $g->storeFieldData(self::createVersion(14, 1), self::createField(30, 1, [
                'enabled' => false,
                'passwordUpdatedAt' => 1700000000,
            ] + $data)),
            $g->getFieldData(30, 14),
        ]];
        yield 'login of another user' => [static fn (UserStorage\Gateway $g): bool => $g->storeFieldData(
            self::createVersion(4, 1),
            self::createField(500, 1, ['login' => 'admin'] + $data)
        )];
        yield 'without data' => [static fn (UserStorage\Gateway $g): bool => $g->storeFieldData(
            self::createVersion(14, 1),
            self::createField(30, 1)
        )];
        yield 'deleted' => [static fn (UserStorage\Gateway $g): bool => $g->deleteFieldData(
            self::createVersion(14, 1),
            [28, 29, 30]
        )];
        yield 'one of several versions deleted' => [static fn (UserStorage\Gateway $g): bool => $g->deleteFieldData(
            self::createVersion(4, 1),
            [7, 8]
        )];
        yield 'old hashes' => [static fn (UserStorage\Gateway $g): array => [
            $g->countUsersWithUnsupportedHashType([7]),
            $g->countUsersWithUnsupportedHashType([1, 2, 6]),
        ]];
    }

    /**
     * The logins differ in upper and lower case, so the unique index does not refuse the second one.
     *
     * The second transaction has written nothing yet. So it waits for the first one, and once that has ended, it sees
     * the user. While the first one goes on, the second one gives up in the end.
     *
     * @param bool $isFirstStored whether the first transaction ends before the second one stores its user
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTwoTransactionsCannotStoreTheSameLogin(bool $isFirstStored): void
    {
        $other = MongoDbDatabase::openAgain();
        $store = static fn (Storage $storage, int $userId, string $login): bool => (
            new UserStorage\Gateway\MongoDbStorage($storage)
        )->storeFieldData(
            self::createVersion($userId, 1),
            self::createField(500, 1, self::getUserData($login, 'new@example.com'))
        );

        $first = $this->storage->getConnection();
        $second = $other->getConnection();
        $first->beginTransaction();
        $second->beginTransaction();
        // From here on, the second transaction sees the database as it is now
        self::assertSame(0, $other->count('ibexa_user', ['login' => ['sameText' => 'editor']]));
        $store($this->storage, 4, 'Editor');
        if ($isFirstStored) {
            $first->commit();
        }
        self::assertInstanceOf(
            $isFirstStored ? ForbiddenException::class : TransactionConflictException::class,
            self::catchException(static fn (): bool => $store($other, 11, 'editor'))
        );
        $second->rollBack();
        if (!$isFirstStored) {
            $first->commit();
        }

        $second->beginTransaction();
        self::assertInstanceOf(
            ForbiddenException::class,
            self::catchException(static fn (): bool => $store($other, 11, 'editor'))
        );
        $second->rollBack();
        self::assertSame(
            ['Editor'],
            $this->storage->findColumn('ibexa_user', 'login', ['login' => ['sameText' => 'editor']])
        );
    }

    /**
     * An older database of Exponential can have them. Each can still be saved, but nobody gets such a login anew.
     */
    public function testUsersWhoseLoginsDifferOnlyInCaseCanBeSaved(): void
    {
        $this->getDatabaseConnection()->update('ibexa_user', ['login' => 'ADMIN'], ['contentobject_id' => 10]);
        $this->storage->update('ibexa_user', ['contentobject_id' => 10], ['login' => 'ADMIN']);
        $call = static function (UserStorage\Gateway $gateway): array {
            $users = [];
            foreach ([10 => 'ADMIN', 14 => 'admin'] as $userId => $login) {
                $gateway->storeFieldData(
                    self::createVersion($userId, 1),
                    self::createField(500, 1, self::getUserData($login, "$userId@example.com"))
                );
                $users[] = $gateway->getFieldData(500, $userId);
            }

            return $users;
        };
        $sql = new UserStorage\Gateway\DoctrineStorage($this->getDatabaseConnection());
        $mongoDb = new UserStorage\Gateway\MongoDbStorage($this->storage);
        $this->assertSameBehavior(
            static fn (): array => $call($sql),
            static fn (): array => $call($mongoDb),
            ['ibexa_user', 'ibexa_user_setting']
        );

        $this->expectException(ForbiddenException::class);
        $mongoDb->storeFieldData(
            self::createVersion(14, 1),
            self::createField(500, 1, self::getUserData('Admin', '14@example.com'))
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function getUserData(
        string $login,
        string $email
    ): array {
        return [
            'login' => $login,
            'email' => $email,
            'passwordHash' => 'hash',
            'passwordHashType' => 7,
            'passwordUpdatedAt' => null,
            'enabled' => true,
            'maxLogin' => 5,
        ];
    }

    /**
     * The same call can end differently, depending on what is in the database.
     *
     * @phpstan-impure
     */
    private static function catchException(Closure $call): ?Throwable
    {
        try {
            $call();
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    }

    public function testUserWithoutLoginIsRefused(): void
    {
        $data = [
            'login' => null,
            'email' => 'editor@example.com',
            'passwordHash' => 'hash',
            'passwordHashType' => 7,
            'passwordUpdatedAt' => null,
            'enabled' => true,
            'maxLogin' => 5,
        ];
        $refused = [];
        foreach ([
            new UserStorage\Gateway\DoctrineStorage($this->getDatabaseConnection()),
            new UserStorage\Gateway\MongoDbStorage($this->storage),
        ] as $gateway) {
            try {
                $gateway->storeFieldData(self::createVersion(14, 1), self::createField(30, 1, $data));
            } catch (NotNullConstraintViolationException | MissingValueException $e) {
                $refused[] = get_class($e);
            }
            self::assertSame('admin', $gateway->getFieldData(30, 14)['login']);
        }

        self::assertSame([NotNullConstraintViolationException::class, MissingValueException::class], $refused);
    }

    public function testImages(): void
    {
        $redecorator = self::createStub(UrlRedecoratorInterface::class);
        $redecorator->method('redecorateFromSource')->willReturnCallback(
            static fn (string $uri): string => ltrim($uri, '/')
        );
        $redecorator->method('redecorateFromTarget')->willReturnCallback(
            static fn (string $uri): string => '/' . ltrim($uri, '/')
        );
        $call = static function (ImageStorage\Gateway $gateway): array {
            $xml = '<ezimage dirpath="var/images" url="var/images/a.jpg">'
                . '<alias name="small" url="var/images/a_small.jpg"/></ezimage>';
            $version = self::createVersion(14, 1);
            foreach (['/var/images/a.jpg', '/var/images/a.jpg', '/var/images/a_small.jpg', '/var/images/b.jpg'] as $uri) {
                $gateway->storeImageReference($uri, 28);
            }
            $gateway->storeImageReference('/var/images/a.jpg', 29);
            $gateway->updateImageData(28, 3, $xml);
            $gateway->updateImageData(28, 4, $xml);
            $gateway->updateImagePath(28, 'var/images/b.jpg', 'var/images/c.jpg');
            $results = [
                [$gateway->getXmlForImages(4, [28, 29])],
                [$gateway->getAllVersionsImageXmlForFieldId(28)],
                [$gateway->extractFilesFromXml($xml), $gateway->extractFilesFromXml('')],
                [
                    $gateway->countImageReferences('/var/images/a.jpg'),
                    $gateway->isImageReferenced('/var/images/c.jpg'),
                    $gateway->isImageReferenced('/var/images/b.jpg'),
                    $gateway->hasImageReference('/var/images/a.jpg', 29),
                    $gateway->hasImageReference('/var/images/c.jpg', 29),
                ],
                [$gateway->getImagesData(0, 100)],
            ];
            // The only version shows it, so nothing else needs the file
            $gateway->removeImageReferences('/var/images/a.jpg', 1, 28);
            // Seen from another version, version 1 still shows it
            $gateway->removeImageReferences('/var/images/a.jpg', 2, 28);
            $results[] = [$gateway->countImageReferences('/var/images/a.jpg')];
            $results[] = [$gateway->getNodePathString($version)];

            return $results;
        };

        $this->assertSameBehavior(
            fn (): mixed => $call(new ImageStorage\Gateway\DoctrineStorage($redecorator, $this->getDatabaseConnection())),
            fn (): mixed => $call(new ImageStorage\Gateway\MongoDbStorage($redecorator, $this->storage)),
            ['ibexa_image_file', ContentGateway::CONTENT_FIELD_TABLE]
        );
    }

    /**
     * @param array<mixed>|null $data
     */
    private static function createField(
        int $id,
        int $versionNo,
        ?array $data = null
    ): Field {
        return new Field([
            'id' => $id,
            'versionNo' => $versionNo,
            'fieldDefinitionId' => 4,
            'value' => new FieldValue(['externalData' => $data]),
        ]);
    }

    private static function createVersion(
        int $contentId,
        int $versionNo
    ): VersionInfo {
        return new VersionInfo(['versionNo' => $versionNo, 'contentInfo' => new ContentInfo(['id' => $contentId])]);
    }
}
