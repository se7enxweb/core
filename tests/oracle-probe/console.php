<?php

use Ibexa\Tests\Integration\Databases\TestKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

$_ENV[TestKernel::NAMES] = '1';
$kernel = new TestKernel('test', true);
$kernel->boot();
exit(new Application($kernel)->run(new ArgvInput()));
