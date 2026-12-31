<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\EventListener;

use Doctrine\DBAL\Schema\Schema;
use Ibexa\Bundle\Core\Doctrine\PlatformTablesFilter;
use Ibexa\Bundle\Core\EventListener\PlatformTablesCommandListener;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\Contracts\DoctrineSchema\SchemaImporterInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * @covers \Ibexa\Bundle\Core\EventListener\PlatformTablesCommandListener
 */
final class PlatformTablesCommandListenerTest extends TestCase
{
    public function testOnlyTheTablesOfThePlatformAndOfTheFileAreCompared(): void
    {
        $importer = $this->createMock(SchemaImporterInterface::class);
        $importer->method('importFromFile')->with('tables.yaml')->willReturn($this->createSchema('table_of_the_file'));

        $filter = $this->runCommandWithFile(['schema_importer' => static function () use ($importer): SchemaImporterInterface {
            return $importer;
        }]);

        self::assertTrue($filter('table_of_the_platform'));
        self::assertTrue($filter('table_of_the_file'));
        self::assertFalse($filter('table_of_the_project'));
    }

    /**
     * Otherwise the command would create the tables of the file again that are there already.
     */
    public function testWithoutTheImporterNoTableIsHidden(): void
    {
        $filter = $this->runCommandWithFile([]);

        self::assertTrue($filter('table_of_the_platform'));
        self::assertTrue($filter('table_of_the_file'));
        self::assertTrue($filter('table_of_the_project'));
    }

    /**
     * @param array<string, callable> $services
     */
    private function runCommandWithFile(array $services): PlatformTablesFilter
    {
        $builder = $this->createMock(SchemaBuilderInterface::class);
        $builder->method('buildSchema')->willReturn($this->createSchema('table_of_the_platform'));
        $command = (new Command('ibexa:doctrine:schema:dump-sql'))
            ->addArgument('file', InputArgument::OPTIONAL)
            ->addOption('compare', null, InputOption::VALUE_NONE);
        $filter = new PlatformTablesFilter();
        $listener = new PlatformTablesCommandListener(
            new ServiceLocator($services + ['schema_builder' => static function () use ($builder): SchemaBuilderInterface {
                return $builder;
            }]),
            new ParameterBag(),
            $filter
        );

        $input = new ArrayInput(['file' => 'tables.yaml', '--compare' => true], $command->getDefinition());
        $listener->onConsoleCommand(new ConsoleCommandEvent($command, $input, new NullOutput()));

        return $filter;
    }

    private function createSchema(string $table): Schema
    {
        $schema = new Schema();
        $schema->createTable($table)->addColumn('id', 'integer');

        return $schema;
    }
}
