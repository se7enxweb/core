<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\EventListener;

use Doctrine\Bundle\DoctrineBundle\ConnectionFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Ibexa\Bundle\Core\EventListener\MongoDbCommandListener;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbConnectionFactory;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * The entity manager "own" and the connection "own" are those of the project, on SQLite.
 */
#[CoversClass(MongoDbCommandListener::class)]
final class MongoDbCommandListenerTest extends TestCase
{
    private const array SWITCHES = ['force', 'dump-sql', 'dry-run', 'apply', 'skip-sync'];
    private const int RUNS = 42;

    private BufferedOutput $output;

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('provideCommands')]
    public function testCommandsOnMongoDb(
        string $command,
        array $input,
        int $exitCode
    ): void {
        self::assertSame($exitCode, $this->runCommand($command, $input));
        $output = (string)preg_replace('/[\s!]+/', ' ', $this->output->fetch());
        if ($exitCode === self::RUNS) {
            self::assertSame('', $output);

            return;
        }

        self::assertSame(1, substr_count($output, 'MongoDB (test version)'), $output);
        self::assertStringContainsString(
            $exitCode === 0 ? 'nothing to check' : sprintf('"%s" was not run, nothing was changed', $command),
            $output
        );
        self::assertStringNotContainsString('mongodb://', $output);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, int}>
     */
    public static function provideCommands(): iterable
    {
        $looks = [
            'doctrine:migrations:status' => [],
            'doctrine:migrations:list' => [],
            'doctrine:migrations:up-to-date' => [],
            'ibexa:doctrine:migrations:status' => [],
            'ibexa:doctrine:migrations:versions' => [],
            'doctrine:migrations:migrate' => ['--dry-run' => true],
            'doctrine:schema:validate' => [],
            'doctrine:schema:update' => ['--dump-sql' => true],
        ];
        foreach ($looks as $command => $input) {
            yield $command . ' ' . implode(' ', array_keys($input)) => [$command, $input, 0];
        }

        $changes = [
            ['doctrine:migrations:migrate', []],
            ['doctrine:migrations:diff', []],
            ['doctrine:migrations:execute', []],
            ['doctrine:migrations:version', []],
            ['ibexa:doctrine:migrations:migrate', []],
            ['ibexa:doctrine:migrations:migrate', ['--em' => 'own']],
            ['doctrine:schema:create', []],
            ['doctrine:schema:update', []],
            ['doctrine:schema:update', ['--force' => true]],
            ['doctrine:schema:update', ['--force' => true, '--dump-sql' => true]],
            ['doctrine:schema:drop', ['--force' => true]],
            ['doctrine:database:create', []],
            ['doctrine:database:drop', []],
            ['doctrine:database:drop', ['--force' => true]],
            ['exponential:database:convert', []],
            ['exponential:database:convert', ['--apply' => true]],
            ['exponential:database:repair-keywords', []],
            ['exponential:database:repair-keywords', ['--apply' => true]],
        ];
        foreach ($changes as [$command, $input]) {
            yield $command . ' ' . implode(' ', array_keys($input)) => [
                $command, $input, ConsoleCommandEvent::RETURN_CODE_DISABLED,
            ];
        }

        yield 'only the mapping' => ['doctrine:schema:validate', ['--skip-sync' => true], self::RUNS];
        yield 'an empty migration' => ['doctrine:migrations:generate', [], self::RUNS];
        yield 'another command' => ['cache:clear', [], self::RUNS];
        yield 'migrate, own database' => ['doctrine:migrations:migrate', ['--em' => 'own'], self::RUNS];
        yield 'update, own database' => ['doctrine:schema:update', ['--em' => 'own', '--force' => true], self::RUNS];
        yield 'drop, own database' => ['doctrine:database:drop', ['--connection' => 'own'], self::RUNS];
        yield 'unknown connection' => ['doctrine:database:drop', ['--connection' => 'unknown'], self::RUNS];
    }

    public function testTheRepairOfKeywordsHasAnAdviceOfItsOwn(): void
    {
        $this->runCommand('exponential:database:repair-keywords', []);
        $output = (string)preg_replace('/[\s!]+/', ' ', $this->output->fetch());

        self::assertStringContainsString('edit the content and enter them again', $output);
        // It would bring no keywords back
        self::assertStringNotContainsString('exponential:install', $output);
    }

    public function testNothingChangesOnSql(): void
    {
        foreach (self::provideCommands() as [$command, $input]) {
            self::assertSame(self::RUNS, $this->runCommand($command, $input, $this->createSqlConnection()));
            self::assertSame('', $this->output->fetch());
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runCommand(
        string $name,
        array $input,
        ?Connection $default = null
    ): int {
        if ($default === null) {
            if (!class_exists(MongoDbConnectionFactory::class)) {
                self::markTestSkipped('This version of doctrine-schema has no driver for MongoDB');
            }
            // No server answers there, and none is asked
            $default = (new MongoDbConnectionFactory(new ConnectionFactory()))
                ->createConnection(['url' => 'mongodb://127.0.0.1:1/site']);
        }
        $connections = ['' => $default, 'own' => $this->createSqlConnection()];
        $registry = self::createStub(ManagerRegistry::class);
        $registry->method('getManagerNames')->willReturn(['default' => 'default', 'own' => 'own']);
        $registry->method('getConnection')->willReturnCallback(
            static fn (?string $name = null): Connection => $connections[(string)$name]
                ?? throw new InvalidArgumentException('Unknown connection')
        );
        $registry->method('getManager')->willReturnCallback(static function (?string $name = null) use ($connections) {
            $entityManager = self::createStub(EntityManagerInterface::class);
            $entityManager->method('getConnection')->willReturn($connections[(string)$name]);

            return $entityManager;
        });

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new MongoDbCommandListener(
            new ServiceLocator([
                'doctrine' => static fn (): ManagerRegistry => $registry,
                'platform_connection' => static fn (): Connection => $default,
            ]),
            new ParameterBag()
        ));

        $command = new Command($name);
        foreach (self::SWITCHES as $switch) {
            $command->addOption($switch, null, InputOption::VALUE_NONE);
        }
        $command->addOption('em', null, InputOption::VALUE_REQUIRED);
        $command->addOption('connection', null, InputOption::VALUE_REQUIRED);
        $command->setCode(static fn (): int => self::RUNS);
        $application = new Application();
        $application->setAutoExit(false);
        $application->setDispatcher($dispatcher);
        $application->addCommand($command);
        $this->output = new BufferedOutput();

        return $application->run(new ArrayInput(['command' => $name] + $input), $this->output);
    }

    private function createSqlConnection(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    }
}
