<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Ibexa\Bundle\Core\Command\UpdateTimestampsToUTCCommand;
use Ibexa\Contracts\Core\Test\IbexaTestKernel;
use Ibexa\Core\Persistence\Legacy\Maintenance\Gateway as MaintenanceGateway;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

// The console that UpdateTimestampsToUTCCommand starts for each page

require_once dirname(__DIR__, 5) . '/vendor/autoload.php';

ini_set('display_errors', 'stderr');
// PHP fills this only with an "E" in variables_order, and the configuration of the kernel reads the database from it
$_ENV += getenv();

$kernel = new IbexaTestKernel('test', true);
$kernel->boot();
$connection = $kernel->getContainer()->get(IbexaTestKernel::getAliasServiceId(Connection::class));
assert($connection instanceof Connection);

// The gateway is private, and the container of the tests shows it
$services = $kernel->getContainer()->get('test.service_container');
assert($services instanceof ContainerInterface);
$gateway = $services->get(MaintenanceGateway::class);
assert($gateway instanceof MaintenanceGateway);

$command = new UpdateTimestampsToUTCCommand($connection, null, $gateway);
exit($command->run(new ArgvInput(array_slice($_SERVER['argv'], 1)), new ConsoleOutput()));
