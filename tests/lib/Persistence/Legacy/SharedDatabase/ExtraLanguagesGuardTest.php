<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ibexa\Core\Persistence\Legacy\Content;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData\DoctrineDatabase;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * @covers \Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard
 */
final class ExtraLanguagesGuardTest extends TestCase
{
    private const TABLE = 'ibexa_site_data';

    /** Gateway => methods that change something in which no translation can be lost */
    private const GATEWAYS = [
        Content\Gateway::class => [
            'insertRelation', 'deleteRelation', 'deleteRelations', 'copyRelations', 'removeReverseFieldRelations',
            'removeRelationsByFieldDefinitionId',
        ],
        Content\Type\Gateway::class => [
            'insertGroup', 'updateGroup', 'deleteGroup', 'insertGroupAssignment', 'deleteGroupAssignment',
            'deleteGroupAssignmentsForType',
        ],
        Content\Language\Gateway::class => [],
        Content\ObjectState\Gateway::class => [
            'setContentState', 'updateObjectStatePriority', 'updateObjectStateLinks', 'deleteObjectStateLinks',
        ],
        Content\UrlAlias\Gateway::class => ['setTable'],
    ];

    public function testOrdinaryDatabase(): void
    {
        $this->assertSaves(new ExtraLanguagesGuard(new DoctrineDatabase($this->createDatabase(null))));
        $this->assertSaves(new ExtraLanguagesGuard(new DoctrineDatabase($this->createDatabase('disabled'))));
    }

    public function testEnabled(): void
    {
        $this->assertRefuses(new ExtraLanguagesGuard(new DoctrineDatabase($this->createDatabase('enabled'))));
        $this->assertRefuses(new ExtraLanguagesGuard(new DoctrineDatabase($this->createDatabase('pending'))));
    }

    public function testSavingGoesOnWhenTheStateCannotBeRead(): void
    {
        $this->assertSaves(new ExtraLanguagesGuard(
            new DoctrineDatabase(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]))
        ));

        $connection = $this->createMock(Connection::class);
        $connection->method('createSchemaManager')->willThrowException(new RuntimeException('No connection'));
        $this->assertSaves(new ExtraLanguagesGuard(new DoctrineDatabase($connection)));
    }

    public function testStateIsReadOnce(): void
    {
        $connection = $this->createDatabase(null);
        $cache = new ArrayAdapter();
        $guard = new ExtraLanguagesGuard(new DoctrineDatabase($connection), $cache);
        $this->assertSaves($guard);

        // Neither the same process nor the next one asks the database again
        $connection->executeStatement('DROP TABLE ' . self::TABLE);
        $this->createTable($connection, 'enabled');
        $this->assertSaves($guard);
        $this->assertSaves(new ExtraLanguagesGuard(new DoctrineDatabase($connection), $cache));

        $cache->clear();
        $next = new ExtraLanguagesGuard(new DoctrineDatabase($connection), $cache);
        $this->assertRefuses($next);
        $connection->executeStatement('DROP TABLE ' . self::TABLE);
        $this->assertRefuses(new ExtraLanguagesGuard(new DoctrineDatabase($connection), $cache));
    }

    public function testBrokenCache(): void
    {
        $cache = $this->createMock(CacheItemPoolInterface::class);
        $cache->method('getItem')->willThrowException(new RuntimeException('No cache'));

        $this->assertSaves(new ExtraLanguagesGuard(new DoctrineDatabase($this->createDatabase(null)), $cache));
        $this->assertRefuses(new ExtraLanguagesGuard(new DoctrineDatabase($this->createDatabase('enabled')), $cache));
    }

    /**
     * Also finds a method that is added later and changes data without asking the guard.
     */
    public function testEveryGatewayRefuses(): void
    {
        $guard = new ExtraLanguagesGuard(new DoctrineDatabase($this->createDatabase('enabled')));

        foreach (self::GATEWAYS as $gateway => $harmless) {
            $class = $gateway . '\ExceptionConversion';
            $wrapper = new $class($this->createMock($gateway), $guard);
            $refused = 0;

            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $name = $method->getName();
                $reads = preg_match('/^(__construct|load|list|count|find|is|can|get(?!FieldIdsByType))/', $name) === 1;
                if ($reads || in_array($name, $harmless, true)) {
                    continue;
                }

                try {
                    $method->invokeArgs($wrapper, $this->createArguments($method));
                    self::fail("$class::$name() saves");
                } catch (RuntimeException $e) {
                    self::assertSame(ExtraLanguagesGuard::MESSAGE, $e->getMessage(), "$class::$name()");
                }
                ++$refused;
            }

            self::assertGreaterThan(2, $refused, $class);
        }
    }

    private function assertSaves(ExtraLanguagesGuard $guard): void
    {
        $guard->refuseSaving();
        $this->addToAssertionCount(1);
    }

    private function assertRefuses(ExtraLanguagesGuard $guard): void
    {
        try {
            $guard->refuseSaving();
        } catch (RuntimeException $e) {
            self::assertSame(ExtraLanguagesGuard::MESSAGE, $e->getMessage());

            return;
        }
        self::fail('Saving was not refused');
    }

    private function createDatabase(?string $state): Connection
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->createTable($connection, $state);

        return $connection;
    }

    private function createTable(
        Connection $connection,
        ?string $state
    ): void {
        $connection->executeStatement('CREATE TABLE ' . self::TABLE . ' (name VARCHAR(60) PRIMARY KEY, value TEXT)');
        if ($state !== null) {
            $connection->insert(self::TABLE, ['name' => ExtraLanguagesGuard::STATE_NAME, 'value' => $state]);
        }
    }

    /**
     * @return array<mixed>
     */
    private function createArguments(ReflectionMethod $method): array
    {
        $arguments = [];
        foreach ($method->getParameters() as $parameter) {
            if ($parameter->isOptional()) {
                break;
            }
            $type = $parameter->getType();
            $name = $type instanceof ReflectionNamedType ? $type->getName() : 'int';
            $values = ['int' => 1, 'string' => '', 'array' => [], 'bool' => false, 'float' => 1.0];
            $arguments[] = $values[$name] ?? $this->createMock($name);
        }

        return $arguments;
    }
}
