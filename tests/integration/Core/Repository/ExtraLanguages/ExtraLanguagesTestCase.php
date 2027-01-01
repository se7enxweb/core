<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository\ExtraLanguages;

use Doctrine\DBAL\Connection;
use Ibexa\Contracts\Core\Persistence\Content\Handler as ContentHandler;
use Ibexa\Contracts\Core\Persistence\Handler;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;
use Psr\Cache\CacheItemPoolInterface;

/**
 * A website with two languages that have no place: gsw-CH and ita-IT.
 */
abstract class ExtraLanguagesTestCase extends RepositoryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $connection = $this->getConnection();
        foreach (require __DIR__ . '/_fixtures/extra_languages.php' as $table => $rows) {
            foreach ($rows as $row) {
                $connection->insert($table, $row);
            }
        }

        // The kernel is new for every test, a cache on disk or in Redis is not
        $cache = self::getContainer()->get('ibexa.cache_pool');
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);
        $cache->clear();
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function fetch(string $sql): array
    {
        return $this->getConnection()->fetchAllAssociative($sql);
    }

    protected function getRepository(): Repository
    {
        return $this->getIbexaTestCore()->getServiceByClassName(Repository::class);
    }

    /**
     * Publishing through the repository also writes URL aliases, which are not part of the tests of content.
     */
    protected function getContentHandler(): ContentHandler
    {
        return $this->getIbexaTestCore()->getServiceByClassName(Handler::class)->contentHandler();
    }

    protected function getConnection(): Connection
    {
        return $this->getIbexaTestCore()->getDoctrineConnection();
    }
}
