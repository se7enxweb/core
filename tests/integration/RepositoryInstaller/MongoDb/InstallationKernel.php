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
use Ibexa\Core\FieldType\FieldType;
use Ibexa\Core\FieldType\TextBlock;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter\TextBlockConverter;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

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
     * The content types of the start data have rich text, which is in a package of its own. Plain text stands for it.
     */
    protected function loadServices(LoaderInterface $loader): void
    {
        parent::loadServices($loader);

        $loader->load(static function (ContainerBuilder $container): void {
            $alias = ['alias' => 'ibexa_richtext'];
            $container->setDefinition('test.rich_text.type', (new ChildDefinition(FieldType::class))
                ->setClass(TextBlock\Type::class)
                ->addTag('ibexa.field_type', $alias + ['legacy_alias' => 'ezrichtext']));
            $container->setDefinition('test.rich_text.converter', (new Definition(TextBlockConverter::class))
                ->addTag('ibexa.field_type.storage.legacy.converter', $alias));
            $container->setDefinition('test.rich_text.search_field', (new Definition(TextBlock\SearchField::class))
                ->addTag('ibexa.field_type.indexable', $alias));
        });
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
