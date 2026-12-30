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
use Symfony\Component\DependencyInjection\Alias;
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

    /**
     * After the passes of all bundles, extensions (-1000) and the kernel of a project (-10000): until then the id of a
     * service for SQL has the definition that is known to them, and what they change there belongs to that service.
     */
    public const int PRIORITY = -20000;

    private const string FIELD_VALUE_HANDLER_TAG = 'ibexa.search.legacy.gateway.criterion_handler.field_value';

    /** Tags that tell the container how to create a service. They stay with it, as when Symfony decorates one. */
    private const array CREATION_TAGS = [
        'proxy',
        'container.do_not_inline',
        'container.service_locator',
        'container.service_subscriber',
        'container.service_subscriber.locator',
    ];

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
                if ($this->findDefinition($container, $sqlId) !== null) {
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
        $definition = $container->findDefinition($id);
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

    /**
     * @return Definition|null the one an alias leads to, too
     */
    private function findDefinition(
        ContainerBuilder $container,
        string $id
    ): ?Definition {
        while ($container->hasAlias($id)) {
            $id = (string)$container->getAlias($id);
        }

        return $container->hasDefinition($id) ? $container->getDefinition($id) : null;
    }

    /**
     * What others see of the service goes to the choice: tags, visibility, whether it is shared or deprecated. How it
     * is created stays with the service for SQL: arguments, calls, bindings, autowiring and whether it is lazy.
     *
     * An alias in the place of the service for SQL stays the service for SQL, under its new id.
     */
    private function replace(
        ContainerBuilder $container,
        string $sqlId,
        string $mongoDbId
    ): void {
        $movedId = $sqlId . self::SQL_SUFFIX;
        if ($container->has($movedId)) {
            throw new LogicException(sprintf(
                'The service "%s" already has a partner for MongoDB, "%s" cannot be another one',
                $sqlId,
                $mongoDbId
            ));
        }

        $choice = (new Definition($this->getClass($container, $sqlId)))
            ->setFactory([new Reference(ServiceSwitch::class), 'choose'])
            ->setArguments([
                new ServiceClosureArgument(new Reference($movedId)),
                new ServiceClosureArgument(new Reference($mongoDbId)),
            ]);
        $sql = $container->hasAlias($sqlId) ? $container->getAlias($sqlId) : $container->getDefinition($sqlId);
        // Before the service for SQL becomes private
        $choice->setPublic($sql->isPublic());
        if ($sql instanceof Alias) {
            $container->setAlias($movedId, new Alias((string)$sql, false));
        } else {
            $this->moveDefinition($container, $sqlId, $sql, $choice);
        }
        if ($sql->isDeprecated()) {
            // Asked with the placeholder, the message comes back as a template
            $choice->setDeprecated(...array_values($sql->getDeprecation('%service_id%')));
        }

        $this->moveChildren($container, $sqlId, $movedId);
        $container->setDefinition($sqlId, $choice);
    }

    private function moveDefinition(
        ContainerBuilder $container,
        string $sqlId,
        Definition $sql,
        Definition $choice
    ): void {
        $creationTags = array_flip(self::CREATION_TAGS);
        $choice
            ->setTags(array_diff_key($sql->getTags(), $creationTags))
            ->setShared($sql->isShared());

        $sql->setTags(array_intersect_key($sql->getTags(), $creationTags));
        $sql->setPublic(false);
        $container->setDefinition($sqlId . self::SQL_SUFFIX, $sql);
    }

    /**
     * A definition that extends the one for SQL gets its arguments, not the ones of the choice.
     */
    private function moveChildren(
        ContainerBuilder $container,
        string $sqlId,
        string $movedId
    ): void {
        foreach ($container->getDefinitions() as $definition) {
            if ($definition instanceof ChildDefinition && $definition->getParent() === $sqlId) {
                $definition->setParent($movedId);
            }
        }
    }
}
