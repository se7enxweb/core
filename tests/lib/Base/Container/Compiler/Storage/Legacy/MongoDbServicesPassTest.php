<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Base\Container\Compiler\Storage\Legacy;

use ArrayObject;
use Closure;
use Countable;
use Doctrine\DBAL\Connection;
use Ibexa\Core\Base\Container\Compiler\Storage\Legacy\MongoDbServicesPass;
use Ibexa\Core\Persistence\Legacy\MongoDb\ServiceSwitch;
use Ibexa\Tests\Core\Persistence\DatabaseConnectionFactory;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\BoundArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Every site runs through this pass, so a service for SQL has to stay what it is without it.
 */
#[CoversClass(MongoDbServicesPass::class)]
final class MongoDbServicesPassTest extends TestCase
{
    private const string SQL_ADDRESS = 'sqlite://:memory:';
    private const string MONGODB_ADDRESS = 'mongodb://127.0.0.1:27017/never_asked';

    private const string ID = 'gateway';
    private const string SQL_ID = self::ID . MongoDbServicesPass::SQL_SUFFIX;

    /**
     * @return iterable<string, array{int}>
     */
    public static function providePriorities(): iterable
    {
        yield 'bundle' => [0];
        yield 'bundle, late' => [-500];
        yield 'kernel of a project' => [-10000];
    }

    #[DataProvider('providePriorities')]
    public function testChangesOfAnotherPassArriveInTheServiceForSql(int $priority): void
    {
        $container = $this->createContainer(self::SQL_ADDRESS);
        $container->addCompilerPass($this->createPass(static function (ContainerBuilder $container): void {
            $container->getDefinition(self::ID)
                ->setClass(ChangedGateway::class)
                ->replaceArgument(0, ['changed'])
                ->addMethodCall('append', ['called']);
        }), priority: $priority);
        $container->compile();

        $gateway = $container->get(self::ID);
        self::assertInstanceOf(ChangedGateway::class, $gateway);
        self::assertSame(['changed', 'called'], $gateway->getArrayCopy());
    }

    public function testTheChoiceIsSharedAsTheServiceForSql(): void
    {
        $container = $this->createContainer(self::SQL_ADDRESS);
        $container->getDefinition(self::ID)->setShared(false);
        $container->register('shared', ArrayObject::class)->setPublic(true);
        $container->register('shared.mongodb', ArrayObject::class)
            ->addTag(MongoDbServicesPass::TAG, ['service' => 'shared']);
        $container->compile();

        self::assertNotSame($container->get(self::ID), $container->get(self::ID));
        self::assertSame($container->get('shared'), $container->get('shared'));
    }

    /**
     * The choice must not be lazy: a lazy service has to be of its class, and the one for MongoDB is of another.
     */
    public function testALazyServiceForSqlStaysLazy(): void
    {
        $container = $this->createContainer(self::SQL_ADDRESS);
        $container->getDefinition(self::ID)
            ->setLazy(true)
            ->addTag('proxy', ['interface' => Countable::class])
            ->addTag('other');
        (new MongoDbServicesPass())->process($container);

        $choice = $container->getDefinition(self::ID);
        self::assertFalse($choice->isLazy());
        self::assertSame(['other' => [[]]], $choice->getTags());
        $sql = $container->getDefinition(self::SQL_ID);
        self::assertTrue($sql->isLazy());
        self::assertSame(['proxy' => [['interface' => Countable::class]]], $sql->getTags());
    }

    public function testTheChoiceIsDeprecatedAsTheServiceForSql(): void
    {
        $container = $this->createContainer(self::SQL_ADDRESS);
        $container->getDefinition(self::ID)->setDeprecated('a/package', '1.2', 'Do not use "%service_id%"');
        (new MongoDbServicesPass())->process($container);

        self::assertSame(
            ['package' => 'a/package', 'version' => '1.2', 'message' => 'Do not use "gateway"'],
            $container->getDefinition(self::ID)->getDeprecation(self::ID)
        );
    }

    public function testBindingsAndAutowiringStayWithTheServiceForSql(): void
    {
        $container = $this->createContainer(self::SQL_ADDRESS);
        $bindings = ['$array' => new BoundArgument(['bound'], false)];
        $container->getDefinition(self::ID)
            ->setBindings($bindings)
            ->setAutowired(true)
            ->setAutoconfigured(true);
        (new MongoDbServicesPass())->process($container);

        $choice = $container->getDefinition(self::ID);
        self::assertSame([], $choice->getBindings());
        self::assertFalse($choice->isAutowired());
        self::assertFalse($choice->isAutoconfigured());
        $sql = $container->getDefinition(self::SQL_ID);
        self::assertSame($bindings, $sql->getBindings());
        self::assertTrue($sql->isAutowired());
        self::assertTrue($sql->isAutoconfigured());
    }

    public function testAServiceThatExtendsTheOneForSqlGetsItsArguments(): void
    {
        $container = $this->createContainer(self::SQL_ADDRESS);
        $container->setDefinition('child', new ChildDefinition(self::ID))
            ->setClass(ChangedGateway::class)
            ->setPublic(true);
        $container->compile();

        $child = $container->get('child');
        self::assertInstanceOf(ChangedGateway::class, $child);
        self::assertSame(['sql'], $child->getArrayCopy());
    }

    /**
     * @return iterable<string, array{string, string[]}>
     */
    public static function provideAddresses(): iterable
    {
        yield 'SQL' => [self::SQL_ADDRESS, ['own']];
        yield 'MongoDB' => [self::MONGODB_ADDRESS, ['mongodb']];
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('provideAddresses')]
    public function testAnAliasInThePlaceOfTheServiceForSqlIsReplaced(
        string $address,
        array $expected
    ): void {
        $container = $this->createContainer($address);
        $container->register('own', ChangedGateway::class)->setArguments([['own']])->setPublic(true);
        $container->setAlias('other_name', 'own');
        $container->setAlias(self::ID, 'other_name')->setPublic(true);
        $container->compile();

        $gateway = $container->get(self::ID);
        self::assertInstanceOf(ArrayObject::class, $gateway);
        self::assertSame($expected, $gateway->getArrayCopy());

        $own = $container->get('own');
        self::assertInstanceOf(ChangedGateway::class, $own);
        self::assertSame(['own'], $own->getArrayCopy());
    }

    public function testAPartnerOfAServiceThatIsNotInstalledIsLeftOut(): void
    {
        $container = $this->createContainer(self::SQL_ADDRESS);
        $container->removeDefinition(self::ID);
        $container->setAlias(self::ID, 'not_installed');
        (new MongoDbServicesPass())->process($container);

        self::assertFalse($container->hasDefinition(self::ID));
    }

    public function testASecondPartnerIsRefused(): void
    {
        $container = $this->createContainer(self::SQL_ADDRESS);
        $container->register('second', ArrayObject::class)->addTag(MongoDbServicesPass::TAG, ['service' => self::ID]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('"gateway" already has a partner for MongoDB, "second" cannot be another one');
        (new MongoDbServicesPass())->process($container);
    }

    private function createContainer(string $address): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register('connection', Connection::class)
            ->setFactory([self::class, 'createConnection'])
            ->setArguments([$address]);
        $container->register(ServiceSwitch::class, ServiceSwitch::class)
            ->setArguments([new Reference('connection')]);
        $container->register(self::ID, ArrayObject::class)->setArguments([['sql']])->setPublic(true);
        $container->register('gateway.mongodb', ArrayObject::class)
            ->setArguments([['mongodb']])
            ->addTag(MongoDbServicesPass::TAG, ['service' => self::ID]);
        $container->addCompilerPass(new MongoDbServicesPass(), priority: MongoDbServicesPass::PRIORITY);

        return $container;
    }

    /**
     * Called by the container.
     */
    public static function createConnection(string $address): Connection
    {
        return (new DatabaseConnectionFactory([]))->createConnection($address);
    }

    /**
     * @param Closure(ContainerBuilder): void $change
     */
    private function createPass(Closure $change): CompilerPassInterface
    {
        return new readonly class($change) implements CompilerPassInterface {
            /**
             * @param Closure(ContainerBuilder): void $change
             */
            public function __construct(private Closure $change) {}

            public function process(ContainerBuilder $container): void
            {
                ($this->change)($container);
            }
        };
    }
}
