<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Ibexa\Bundle\Core\Command\ShowExponentialSettingsCommand;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ContentTableAdvice;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesSchemaManagerFactory;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(ContentTableAdvice::class)]
final class ContentTableAdviceTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/' . uniqid('advice', true) . '.db';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    /**
     * @param array<string, int> $tables number of content items by table
     */
    #[DataProvider('provideDatabases')]
    public function testAdvice(
        array $tables,
        bool $usesNamesOfExponential,
        bool $isExpected
    ): void {
        $advice = ContentTableAdvice::get($this->connect($tables, $usesNamesOfExponential));

        self::assertSame($isExpected, $advice !== []);
        if ($isExpected) {
            self::assertStringContainsString('"ibexa.shared_database.names: platform"', implode("\n", $advice));
        }
    }

    /**
     * @return iterable<string, array{array<string, int>, bool, bool}>
     */
    public static function provideDatabases(): iterable
    {
        yield 'content of the platform beside empty tables' => [['ibexa_content' => 2, 'ezcontentobject' => 0], true, true];
        yield 'only tables of the platform' => [['ibexa_content' => 2], true, true];
        yield 'content of Exponential' => [['ezcontentobject' => 2], true, false];
        yield 'content of Exponential beside empty tables' => [['ibexa_content' => 0, 'ezcontentobject' => 2], true, false];
        yield 'empty tables of Exponential only' => [['ezcontentobject' => 0], true, false];
        yield 'empty database' => [[], true, false];
        yield 'names of the platform' => [['ibexa_content' => 2, 'ezcontentobject' => 0], false, false];
    }

    public function testCommandShowsTheAdvice(): void
    {
        $report = ['root' => '/missing', 'environment' => null, 'settings' => [], 'left_out' => [], 'notes' => [], 'fingerprint' => ''];
        $connection = $this->connect(['ibexa_content' => 2, 'ezcontentobject' => 0], true);
        $tester = new CommandTester(new ShowExponentialSettingsCommand($report, [], $connection));
        $tester->execute([], ['decorated' => false]);

        self::assertStringContainsString('"ibexa.shared_database.names: platform"', (string)preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    /**
     * @param array<string, int> $tables
     */
    private function connect(
        array $tables,
        bool $usesNamesOfExponential
    ): Connection {
        $parameters = ['driver' => 'pdo_sqlite', 'path' => $this->path];
        $connection = DriverManager::getConnection($parameters);
        foreach ($tables as $table => $contentItems) {
            $connection->executeStatement("CREATE TABLE $table (id INTEGER)");
            for ($id = 1; $id <= $contentItems; ++$id) {
                $connection->executeStatement("INSERT INTO $table VALUES ($id)");
            }
        }
        $configuration = new Configuration();
        if ($usesNamesOfExponential) {
            $names = new ExponentialNames();
            $configuration->setMiddlewares([new NamesMiddleware($names)]);
            $configuration->setSchemaManagerFactory(new NamesSchemaManagerFactory(new DefaultSchemaManagerFactory(), $names));
        }

        return DriverManager::getConnection($parameters, $configuration);
    }
}
