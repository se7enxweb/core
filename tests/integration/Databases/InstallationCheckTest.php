<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Databases;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialDatabaseCheck;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesSchemaManagerFactory;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The platform is not installed over the content of Exponential, also when both have recorded their version.
 */
final class InstallationCheckTest extends TestCase
{
    private const array BOTH_VERSIONS = ['ezpublish-version', 'ibexa-release'];

    #[DataProvider('provideEngines')]
    public function testDatabasesWithTheVersionsOfBoth(string $engine): void
    {
        $database = $this->createDatabase($engine, 'check');
        $connection = $database->connect();
        $connection->executeStatement('CREATE TABLE ezsite_data (name VARCHAR(60) NOT NULL PRIMARY KEY)');
        foreach (['ezcontentobject', 'ezworkflow'] as $table) {
            $connection->executeStatement("CREATE TABLE $table (id INT NOT NULL PRIMARY KEY)");
        }
        $platformNames = $connection;
        $exponentialNames = $this->withExponentialNames($connection);

        // A site installed with the names of Exponential can be installed again
        $this->record($connection, ['ibexa-release']);
        self::assertNull(ExponentialDatabaseCheck::getReasonToStop($exponentialNames, false));
        self::assertNull(ExponentialDatabaseCheck::getReasonToStop($platformNames, false));

        $this->record($connection, self::BOTH_VERSIONS);
        foreach ([$platformNames, $exponentialNames] as $used) {
            self::assertStringEndsWith(
                'Nothing was changed.',
                (string)ExponentialDatabaseCheck::getReasonToStop($used, false)
            );
        }

        // A project with the kernel of Exponential in it: the content is in the table of the platform
        $connection->executeStatement('CREATE TABLE ibexa_content (id INT NOT NULL PRIMARY KEY)');
        self::assertNull(ExponentialDatabaseCheck::getReasonToStop($platformNames, false));
        self::assertNotNull(ExponentialDatabaseCheck::getReasonToStop($platformNames, true));

        $exponentialNames->close();
        $connection->close();
    }

    /**
     * @param list<string> $names
     */
    private function record(
        Connection $connection,
        array $names
    ): void {
        $connection->executeStatement('DELETE FROM ezsite_data');
        foreach ($names as $name) {
            $connection->insert('ezsite_data', ['name' => $name]);
        }
    }

    private function withExponentialNames(Connection $connection): Connection
    {
        $names = new ExponentialNames();
        $configuration = new Configuration();
        $configuration->setMiddlewares([...$connection->getConfiguration()->getMiddlewares(), new NamesMiddleware($names)]);
        $configuration->setSchemaManagerFactory(new NamesSchemaManagerFactory(new DefaultSchemaManagerFactory(), $names));

        return DriverManager::getConnection($connection->getParams(), $configuration);
    }
}
