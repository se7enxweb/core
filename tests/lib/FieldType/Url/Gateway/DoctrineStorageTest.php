<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Tests\Core\FieldType\Url\Gateway;

use Doctrine\DBAL\ParameterType;
use Ibexa\Core\FieldType\Url\UrlStorage\Gateway;
use Ibexa\Core\FieldType\Url\UrlStorage\Gateway\DoctrineStorage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\URL\Gateway\DoctrineDatabase;
use Ibexa\Tests\Core\Persistence\Legacy\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(DoctrineStorage::class)]
class DoctrineStorageTest extends TestCase
{
    private DoctrineStorage $storageGateway;

    public function testGetIdUrlMap(): void
    {
        $this->insertDatabaseFixture(__DIR__ . '/_fixtures/urls.php');

        $gateway = $this->getStorageGateway();

        self::assertEquals(
            [
                23 => '/content/view/sitemap/2',
                24 => '/content/view/tagcloud/2',
            ],
            $gateway->getIdUrlMap(
                [23, 24, 'fake']
            )
        );
    }

    public function testGetUrlIdMap(): void
    {
        $this->insertDatabaseFixture(__DIR__ . '/_fixtures/urls.php');

        $gateway = $this->getStorageGateway();

        self::assertEquals(
            [
                '/content/view/sitemap/2' => 23,
                '/content/view/tagcloud/2' => 24,
            ],
            $gateway->getUrlIdMap(
                [
                    '/content/view/sitemap/2',
                    '/content/view/tagcloud/2',
                    'fake',
                ]
            )
        );
    }

    public function testInsertUrl(): void
    {
        $gateway = $this->getStorageGateway();

        $url = 'one/two/three';
        $time = time();
        $id = $gateway->insertUrl($url);

        $query = $this->connection->createQueryBuilder();
        $query
            ->select('*')
            ->from(DoctrineDatabase::URL_TABLE)
            ->where(
                $query->expr()->eq(
                    $this->connection->quoteSingleIdentifier('id'),
                    ':id'
                )
            )
            ->setParameter('id', $id, ParameterType::INTEGER)
        ;

        $statement = $query->executeQuery();
        $result = $statement->fetchAllAssociative();

        $expected = [
            [
                'id' => $id,
                'is_valid' => '1',
                'last_checked' => '0',
                'original_url_md5' => md5($url),
                'url' => $url,
            ],
        ];

        self::assertGreaterThanOrEqual($time, $result[0]['created']);
        self::assertGreaterThanOrEqual($time, $result[0]['modified']);

        unset($result[0]['created']);
        unset($result[0]['modified']);

        self::assertEquals($expected, $result);
    }

    public function testLinkUrl(): void
    {
        $gateway = $this->getStorageGateway();

        $urlId = 12;
        $fieldId = 10;
        $versionNo = 1;
        $gateway->linkUrl($urlId, $fieldId, $versionNo);

        $query = $this->connection->createQueryBuilder();
        $query
            ->select('*')
            ->from(DoctrineDatabase::URL_LINK_TABLE)
            ->where(
                $query->expr()->eq($this->connection->quoteSingleIdentifier('url_id'), ':urlId')
            )
            ->setParameter('urlId', $urlId, ParameterType::INTEGER)
        ;

        $statement = $query->executeQuery();

        $result = $statement->fetchAllAssociative();

        $expected = [
            [
                'contentobject_attribute_id' => $fieldId,
                'contentobject_attribute_version' => $versionNo,
                'url_id' => $urlId,
            ],
        ];

        self::assertEquals($expected, $result);
    }

    public function testLinkUrlAddsEachLinkOnce(): void
    {
        $gateway = $this->getStorageGateway();

        $gateway->linkUrl(12, 10, 1);
        $gateway->linkUrl(12, 10, 1);
        // another URL, another version and another field are links of their own
        $gateway->linkUrl(13, 10, 1);
        $gateway->linkUrl(12, 10, 2);
        $gateway->linkUrl(12, 11, 1);

        $rows = $this->connection->fetchAllNumeric(
            'SELECT url_id, contentobject_attribute_id, contentobject_attribute_version FROM ibexa_url_content_link'
            . ' WHERE contentobject_attribute_id IN (10, 11)'
            . ' ORDER BY contentobject_attribute_id, contentobject_attribute_version, url_id'
        );

        self::assertEquals([[12, 10, 1], [13, 10, 1], [12, 10, 2], [12, 11, 1]], $rows);
    }

    public function testUnlinkUrl(): void
    {
        $this->insertDatabaseFixture(__DIR__ . '/_fixtures/urls.php');

        $gateway = $this->getStorageGateway();

        $fieldId = 42;
        $versionNo = 5;
        $gateway->unlinkUrl($fieldId, $versionNo);

        $query = $this->connection->createQueryBuilder();
        $query->select('*')->from(DoctrineDatabase::URL_LINK_TABLE);

        $statement = $query->executeQuery();
        $result = $statement->fetchAllAssociative();

        $expected = [
            [
                'contentobject_attribute_id' => 43,
                'contentobject_attribute_version' => 6,
                'url_id' => 24,
            ],
        ];

        self::assertEquals($expected, $result);

        // Check that orphaned URLs are correctly removed
        $query = $this->connection->createQueryBuilder();
        $query->select('*')->from(DoctrineDatabase::URL_TABLE);

        $statement = $query->executeQuery();

        $result = $statement->fetchAllAssociative();

        $expected = [
            [
                'created' => '1343140541',
                'id' => '24',
                'is_valid' => '1',
                'last_checked' => '0',
                'modified' => '1343140541',
                'original_url_md5' => 'c86bcb109d8e70f9db65c803baafd550',
                'url' => '/content/view/tagcloud/2',
            ],
        ];

        self::assertEquals($expected, $result);
    }

    /**
     * A field of Exponential can have the ID of a URL in its own data and no row in ibexa_url_content_link.
     *
     * @param string[] $siteDataNames
     * @param int[] $expectedUrlIds
     */
    #[DataProvider('providerForSharedDatabase')]
    public function testUnlinkUrlKeepsUrlsInSharedDatabase(
        array $siteDataNames,
        array $expectedUrlIds
    ): void {
        $this->insertDatabaseFixture(__DIR__ . '/_fixtures/urls.php');
        $connection = $this->getDatabaseConnection();
        if (!NamesMiddleware::isUsedBy($connection) && $expectedUrlIds === [23, 24]) {
            self::markTestSkipped('A database with the table names of the platform is not one of Exponential.');
        }
        foreach ($siteDataNames as $name) {
            $connection->insert('ibexa_site_data', ['name' => $name, 'value' => '1']);
        }

        $this->getStorageGateway()->unlinkUrl(42, 5);

        self::assertEquals([24], $connection->fetchFirstColumn('SELECT url_id FROM ibexa_url_content_link'));
        self::assertEquals($expectedUrlIds, $connection->fetchFirstColumn('SELECT id FROM ibexa_url ORDER BY id'));
    }

    /**
     * @return iterable<string, array{string[], int[]}>
     */
    public static function providerForSharedDatabase(): iterable
    {
        yield 'Exponential' => [['ezpublish-version', 'ezpublish-release'], [23, 24]];
        yield 'platform' => [['ibexa-release'], [24]];
        yield 'platform, upgraded from Exponential' => [['ezpublish-version', 'ibexa-release'], [24]];
        yield 'earlier platform, upgraded from Exponential' => [['ezpublish-version', 'ezplatform-release'], [24]];
        yield 'unknown' => [[], [24]];
    }

    protected function getStorageGateway(): Gateway
    {
        return $this->storageGateway ??= new DoctrineStorage($this->getDatabaseConnection());
    }
}
