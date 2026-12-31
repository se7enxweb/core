<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Ibexa\Bundle\Core\Command\UpdateTimestampsToUTCCommand;
use Ibexa\Contracts\Core\Test\IbexaTestKernel;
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

$command = new UpdateTimestampsToUTCCommand($connection);
exit($command->run(new ArgvInput(array_slice($_SERVER['argv'], 1)), new ConsoleOutput()));
