<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Base\Container\Compiler\Storage\Legacy;

use Ibexa\Core\Base\Container\Compiler\AbstractFieldTypeBasedPass;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SqlHandlers;
use Ibexa\Core\Persistence\Legacy\MongoDb\ServiceSwitch;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use LogicException;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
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

    private const string FIELD_VALUE_HANDLER_TAG = 'ibexa.search.legacy.gateway.criterion_handler.field_value';

    /** The tags of what searches and sorts in SQL, in the order of the arguments of SqlHandlers */
    private const array SQL_HANDLER_TAGS = [
        ['ibexa.filter.criterion.query.builder'],
        [
            'ibexa.search.legacy.gateway.criterion_handler.content',
            'ibexa.search.legacy.gateway.criterion_handler.location',
        ],
        ['ibexa.filter.sort_clause.query.builder'],
        [
            'ibexa.search.legacy.gateway.sort_clause_handler.content',
            'ibexa.search.legacy.gateway.sort_clause_handler.location',
        ],
    ];

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(ServiceSwitch::class)) {
            return;
        }

        $container->setDefinition(
            self::NAMES_SERVICE_ID,
            new Definition(ExponentialNames::class, [$this->getStoredFieldTypes($container)])
        );
        if ($container->hasDefinition(SqlHandlers::class)) {
            $container->getDefinition(SqlHandlers::class)->setArguments([
                ...array_map(
                    fn (array $tags): array => $this->findOwnHandlers($container, $tags),
                    self::SQL_HANDLER_TAGS
                ),
                $this->findOwnFieldValueHandlers($container),
            ]);
        }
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

    /**
     * @param string[] $tags
     *
     * @return string[] classes
     */
    private function findOwnHandlers(
        ContainerBuilder $container,
        array $tags
    ): array {
        $classes = [];
        foreach ($tags as $tag) {
            foreach (array_keys($container->findTaggedServiceIds($tag)) as $id) {
                $class = $this->getClass($container, $id);
                if (!SqlHandlers::isFromCore($class)) {
                    $classes[$class] = $class;
                }
            }
        }

        return array_values($classes);
    }

    private function getClass(
        ContainerBuilder $container,
        string $id
    ): string {
        $definition = $container->getDefinition($id);
        while ($definition->getClass() === null && $definition instanceof ChildDefinition) {
            $definition = $container->findDefinition($definition->getParent());
        }

        return (string)$container->getParameterBag()->resolveValue($definition->getClass() ?? $id);
    }

    /**
     * @return array<string, string> field type => class
     */
    private function findOwnFieldValueHandlers(ContainerBuilder $container): array
    {
        $handlers = [];
        foreach ($container->findTaggedServiceIds(self::FIELD_VALUE_HANDLER_TAG) as $id => $tags) {
            $class = $this->getClass($container, $id);
            foreach ($tags as $tag) {
                if (isset($tag['alias']) && !SqlHandlers::isFromCore($class)) {
                    $handlers[$tag['alias']] = $class;
                }
            }
        }

        return $handlers;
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
