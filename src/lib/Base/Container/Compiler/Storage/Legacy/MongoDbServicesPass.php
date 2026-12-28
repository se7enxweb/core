<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Base\Container\Compiler\Storage\Legacy;

use Ibexa\Core\Base\Container\Compiler\AbstractFieldTypeBasedPass;
use Ibexa\Core\Persistence\Legacy\MongoDb\ServiceSwitch;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use LogicException;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Puts the choice between a service for SQL and its partner for MongoDB in the place of the service for SQL.
 *
 * The partner names the service it stands for in its tag:
 *
 *     tags: [{ name: ibexa.mongodb.replaces, service: 'id of the service for SQL' }]
 *
 * @internal
 */
final class MongoDbServicesPass extends AbstractFieldTypeBasedPass
{
    public const string TAG = 'ibexa.mongodb.replaces';
    public const string NAMES_SERVICE_ID = 'ibexa.mongodb.names';
    public const string SQL_SUFFIX = '.sql';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(ServiceSwitch::class)) {
            return;
        }

        $container->setDefinition(
            self::NAMES_SERVICE_ID,
            new Definition(ExponentialNames::class, [$this->getStoredFieldTypes($container)])
        );
        foreach ($container->findTaggedServiceIds(self::TAG) as $mongoDbId => $tags) {
            foreach ($tags as $tag) {
                $sqlId = $tag['service'] ?? throw new LogicException(sprintf(
                    'The tag "%s" of "%s" needs "service", the service it stands for',
                    self::TAG,
                    $mongoDbId
                ));
                // A package can have a partner for a service that is not installed
                if ($container->hasDefinition($sqlId)) {
                    $this->replace($container, $sqlId, $mongoDbId);
                }
            }
        }
    }

    private function replace(
        ContainerBuilder $container,
        string $sqlId,
        string $mongoDbId
    ): void {
        $sql = $container->getDefinition($sqlId);
        $choice = (new Definition($sql->getClass() ?? $sqlId))
            ->setFactory([new Reference(ServiceSwitch::class), 'choose'])
            ->setArguments([
                new ServiceClosureArgument(new Reference($sqlId . self::SQL_SUFFIX)),
                new ServiceClosureArgument(new Reference($mongoDbId)),
            ])
            ->setTags($sql->getTags())
            ->setPublic($sql->isPublic());

        $sql->clearTags();
        $sql->setPublic(false);
        $container->setDefinition($sqlId . self::SQL_SUFFIX, $sql);
        $container->setDefinition($sqlId, $choice);
    }
}
