<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Persistence\Search\Content;

use DateTimeImmutable;
use Doctrine\DBAL\Exception;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Search\Legacy\Content\IndexerGateway;
use Ibexa\Tests\Integration\Core\BaseGatewayTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 */
#[CoversClass(IndexerGateway::class)]
#[Group('sql')]
final class IndexerGatewayTest extends BaseGatewayTestCase
{
    /** @var IndexerGateway */
    private $gateway;

    /**
     * @throws \ErrorException
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = new IndexerGateway($this->getRawDatabaseConnection());
    }

    public static function getDataForContentSince(): iterable
    {
        yield '1999-01-01' => [
            new DateTimeImmutable('1999-01-01'),
            9,
            2,
        ];

        yield 'now' => [
            new DateTimeImmutable('now'),
            0,
            2,
        ];
    }

    public static function getDataForContentInSubtree(): iterable
    {
        yield '/1/5/' => [
            '/1/5/',
            8,
            1,
        ];

        yield '/999/888/' => [
            '/999/888/',
            0,
            1,
        ];
    }

    /**
     * @throws Exception
     */
    #[DataProvider('getDataForContentSince')]
    public function testGetContentSince(
        DateTimeImmutable $since,
        int $expectedCount,
        int $iterationCount
    ): void {
        self::assertCount($expectedCount, iterator_to_array($this->gateway->getContentSince($since, $iterationCount)));
    }

    /**
     * @throws Exception
     */
    #[DataProvider('getDataForContentSince')]
    public function testCountContentSince(
        DateTimeImmutable $since,
        int $expectedCount,
        int $iterationCount
    ): void {
        self::assertSame(
            $expectedCount * $iterationCount,
            $this->gateway->countContentSince($since)
        );
    }

    /**
     * @throws Exception
     */
    #[DataProvider('getDataForContentInSubtree')]
    public function testGetContentInSubtree(
        string $subtreePath,
        int $expectedCount,
        int $iterationCount
    ): void {
        self::assertCount(
            $expectedCount,
            iterator_to_array($this->gateway->getContentInSubtree($subtreePath, $iterationCount))
        );
    }

    /**
     * @throws Exception
     */
    #[DataProvider('getDataForContentInSubtree')]
    public function testCountContentInSubtree(
        string $subtreePath,
        int $expectedCount,
        int $iterationCount
    ): void {
        self::assertSame(
            $expectedCount * $iterationCount,
            $this->gateway->countContentInSubtree($subtreePath)
        );
    }

    /**
     * @throws Exception
     */
    public function testContentWithSeveralLocationsIsCountedOnce(): void
    {
        $connection = $this->getRawDatabaseConnection();
        $location = $connection->fetchAssociative(
            'SELECT * FROM ' . LocationGateway::CONTENT_TREE_TABLE . ' WHERE node_id = 5'
        );
        self::assertIsArray($location);
        unset($location['node_id']);
        $connection->insert(
            LocationGateway::CONTENT_TREE_TABLE,
            ['path_string' => '/1/5/99999/', 'remote_id' => 'second-location'] + $location
        );

        self::assertCount(8, iterator_to_array($this->gateway->getContentInSubtree('/1/5/', 1)));
        self::assertSame(8, $this->gateway->countContentInSubtree('/1/5/'));
    }

    public function testCountAllContent(): void
    {
        self::assertCount(9, iterator_to_array($this->gateway->getAllContent(2)));
    }

    public function testGetAllContent(): void
    {
        self::assertSame(18, $this->gateway->countAllContent());
    }
}
