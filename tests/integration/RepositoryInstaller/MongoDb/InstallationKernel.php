<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\RepositoryInstaller\MongoDb;

use Doctrine\Bundle\MigrationsBundle\DoctrineMigrationsBundle;
use Ibexa\Bundle\DoctrineMigrations\IbexaDoctrineMigrationsBundle;
use Ibexa\Bundle\DoctrineSchema\DoctrineSchemaBundle;
use Ibexa\Bundle\RepositoryInstaller\IbexaRepositoryInstallerBundle;
use Ibexa\Contracts\Core\Test\IbexaTestKernel;

/**
 * A project with nothing but the content repository. No test data is loaded: the installer makes the content.
 */
final class InstallationKernel extends IbexaTestKernel
{
    public function registerBundles(): iterable
    {
        yield from parent::registerBundles();

        yield new DoctrineSchemaBundle();
        yield new IbexaRepositoryInstallerBundle();
        yield new DoctrineMigrationsBundle();
        yield new IbexaDoctrineMigrationsBundle();
    }

    /**
     * The test and the commands it starts have different environment variables, but use the same container.
     */
    public function getCacheDir(): string
    {
        return sys_get_temp_dir() . '/exponential-mongodb-installation/cache';
    }

    public function getBuildDir(): string
    {
        return sys_get_temp_dir() . '/exponential-mongodb-installation/build';
    }
}
