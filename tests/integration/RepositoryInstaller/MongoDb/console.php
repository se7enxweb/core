<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

use Ibexa\Tests\Integration\RepositoryInstaller\MongoDb\InstallationKernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\InputOption;

// What bin/console of a project does, for the kernel of the installation test

require_once dirname(__DIR__, 4) . '/vendor/autoload.php';

// PHP fills $_ENV only with some settings, and the configuration of the test kernel looks for the address there
$_ENV['DATABASE_URL'] ??= (string)getenv('DATABASE_URL');

$application = new Application(new InstallationKernel('test', true));
$application->getDefinition()->addOption(new InputOption('siteaccess', null, InputOption::VALUE_OPTIONAL));
$application->run();
