<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

use Ibexa\Tests\Integration\Databases\TestKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;

// Copies the database EXPONENTIAL_TEST_DATABASE to TARGET_DATABASE_URL, for a suite that runs on the copy.

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

$kernel = new TestKernel('test', true);
$kernel->boot();
exit(new Application($kernel)->run(new ArrayInput(['command' => 'exponential:database:switch', '--maintenance-is-on' => true])));
