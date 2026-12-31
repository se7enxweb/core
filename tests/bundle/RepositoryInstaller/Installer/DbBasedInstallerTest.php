<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Installer;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Ibexa\Bundle\RepositoryInstaller\Installer\DbBasedInstaller;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * @covers \Ibexa\Bundle\RepositoryInstaller\Installer\DbBasedInstaller
 */
final class DbBasedInstallerTest extends TestCase
{
    public function testTheFilterOfTheProjectIsPutBackAfterAnError(): void
    {
        $filter = static function (): bool {
            return false;
        };
        $configuration = new Configuration();
        $configuration->setSchemaAssetsFilter($filter);
        $connection = $this->createMock(Connection::class);
        $connection->method('getConfiguration')->willReturn($configuration);
        $connection->method('getSchemaManager')->willThrowException(new RuntimeException('No connection'));
        $method = new ReflectionMethod(DbBasedInstaller::class, 'listAllTableNames');
        $method->setAccessible(true);

        try {
            $method->invoke(new DbBasedInstaller($connection));
            self::fail('The error has to reach the caller.');
        } catch (RuntimeException $e) {
            self::assertSame('No connection', $e->getMessage());
        }

        self::assertSame($filter, $configuration->getSchemaAssetsFilter());
    }
}
