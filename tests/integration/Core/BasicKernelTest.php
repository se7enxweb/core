<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Test\Core\IbexaKernelTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Schema and fixtures are imported once, before the suite runs, by tests/integration/bootstrap.php —
 * this test only needs to boot the kernel.
 *
 * @coversNothing
 */
final class BasicKernelTest extends IbexaKernelTestCase
{
    public function testBasicKernelCompiles(): void
    {
        $this->getIbexaTestCore()->getServiceByClassName(Repository::class);
        $this->expectNotToPerformAssertions();
    }

    public function testRouterIsAvailable(): void
    {
        $router = self::getContainer()->get('router');
        $router->match('/');
        $this->expectNotToPerformAssertions();
    }

    /**
     * Doctrine would remove the tables of Exponential, see SharedDatabaseCommandListener.
     */
    public function testCommandStopsOnDatabaseOfExponential(): void
    {
        $doctrine = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $connection = $doctrine->getConnection();
        self::assertInstanceOf(Connection::class, $connection);
        $connection->beginTransaction();
        try {
            $connection->executeStatement('DELETE FROM ibexa_site_data');
            $connection->insert('ibexa_site_data', ['name' => 'ezpublish-version', 'value' => '6.0.0']);

            self::assertNotNull(self::$kernel);
            $application = new Application(self::$kernel);
            $application->setAutoExit(false);
            $tester = new ApplicationTester($application);
            // The message is wrapped to the width of the terminal
            $getDisplay = static function () use ($tester): string {
                return (string)preg_replace('/\s+/', ' ', $tester->getDisplay());
            };
            $tester->run(['command' => 'doctrine:schema:update', '--complete' => true, '--dump-sql' => true]);

            self::assertSame(ConsoleCommandEvent::RETURN_CODE_DISABLED, $tester->getStatusCode(), $tester->getDisplay());
            self::assertStringContainsString('Exponential uses this database too', $getDisplay());

            $tester->run(['command' => 'doctrine:schema:update', '--dump-sql' => true]);
            self::assertStringNotContainsString('was not run', $getDisplay());
        } finally {
            $connection->rollBack();
        }
    }
}
