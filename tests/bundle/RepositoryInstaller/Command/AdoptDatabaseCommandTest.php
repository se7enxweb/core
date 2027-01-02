<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Command;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\DefaultSchemaManagerFactory;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Bundle\RepositoryInstaller\Adoption\DatabaseContentInspector;
use Ibexa\Bundle\RepositoryInstaller\Adoption\FieldTypeInspector;
use Ibexa\Bundle\RepositoryInstaller\Adoption\SchemaAdopter;
use Ibexa\Bundle\RepositoryInstaller\Command\AdoptDatabaseCommand;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\Core\FieldType\FieldTypeAliasResolverInterface;
use Ibexa\Core\FieldType\FieldTypeRegistry;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\ConverterRegistry;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesSchemaManagerFactory;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesSupport;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData\DoctrineDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(AdoptDatabaseCommand::class)]
final class AdoptDatabaseCommandTest extends TestCase
{
    private const array TABLES = [
        'ezcontentobject (id INTEGER)',
        'ezcontentclass (id INTEGER, version INTEGER, identifier TEXT)',
        'ezcontentclass_attribute (contentclass_id INTEGER, version INTEGER, data_type_string TEXT)',
        'ezrole (id INTEGER, version INTEGER, name TEXT)',
        'ezpolicy (id INTEGER, role_id INTEGER, module_name TEXT, function_name TEXT)',
        'ezpolicy_limitation (policy_id INTEGER, identifier TEXT)',
        'ezsite_data (name TEXT, value TEXT)',
    ];

    private Connection $connection;

    protected function setUp(): void
    {
        $names = new ExponentialNames();
        $configuration = (new Configuration())->setMiddlewares([new NamesMiddleware($names)]);
        $configuration->setSchemaManagerFactory(new NamesSchemaManagerFactory(new DefaultSchemaManagerFactory(), $names));
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        foreach (self::TABLES as $table) {
            $this->connection->executeStatement("CREATE TABLE $table");
        }
        $this->connection->executeStatement('INSERT INTO ezcontentobject VALUES (1)');
    }

    public function testLanguagesTheProjectLeavesOutArePointedOut(): void
    {
        $settings = ['missing_languages' => [
            'site' => ['languages' => ['eng-US'], 'settings' => ['ibexa.system.site.languages']],
        ]];

        foreach ([[], ['--apply' => true]] as $options) {
            $display = $this->execute($settings, $options);

            self::assertStringContainsString('that the project leaves out: site: eng-US', $display);
            self::assertStringContainsString('add the languages to them: ibexa.system.site.languages', $display);
        }
    }

    public function testProjectWithTheKernelOfExponentialHasNothingToAdopt(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE ezcontentobject (id INTEGER)');
        $this->connection->executeStatement('CREATE TABLE ibexa_content (id INTEGER)');
        $this->connection->executeStatement('INSERT INTO ibexa_content VALUES (1)');

        $display = $this->execute(null, [], Command::FAILURE);

        self::assertStringContainsString('there is nothing to adopt. Do not set', $display);
    }

    public function testEmptyTablesOfExponentialAreNoReasonForAnInstallation(): void
    {
        $this->connection->executeStatement('DELETE FROM ezcontentobject');
        self::assertStringContainsString('use exponential:install', $this->execute(null, [], Command::FAILURE));

        $this->executeWithoutNames('CREATE TABLE ibexa_content (id INTEGER)');
        $display = $this->execute(null, ['--apply' => true], Command::FAILURE);

        self::assertStringContainsString('set "ibexa.shared_database.names: platform"', $display);
        self::assertStringContainsString('Do not run exponential:install', $display);
    }

    public function testRolesWithALimitationThePlatformDoesNotSupportAreNamed(): void
    {
        self::assertStringNotContainsString('state/assign', $this->execute(null, []));

        $this->connection->executeStatement("INSERT INTO ezrole VALUES (1, 0, 'State editor')");
        $this->connection->executeStatement("INSERT INTO ezpolicy VALUES (1, 1, 'state', 'assign')");
        $this->connection->executeStatement("INSERT INTO ezpolicy_limitation VALUES (1, 'Subtree')");

        foreach ([[], ['--apply' => true]] as $options) {
            self::assertStringContainsString('Subtree limitation: State editor.', $this->execute(null, $options));
        }
    }

    public function testNoHintWhenTheProjectLeavesOutNoLanguage(): void
    {
        self::assertStringNotContainsString('leaves out', $this->execute(['missing_languages' => []], []));
        self::assertStringNotContainsString('leaves out', $this->execute(null, []));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAnOlderTagsBundleIsPointedOut(): void
    {
        self::assertStringNotContainsString('TagsBundle', $this->execute(null, []));
        $this->connection->executeStatement('DELETE FROM ezsite_data');

        // Without the class for these languages, as in a version that does not know them
        class_alias(self::class, 'Netgen\TagsBundle\NetgenTagsBundle');

        foreach ([[], ['--apply' => true]] as $options) {
            $display = $this->execute(null, $options);

            self::assertStringContainsString('Update TagsBundle. Then run this command again.', $display);
            self::assertStringContainsString('Nothing to do', $display);
        }
        self::assertSame(0, (int)$this->connection->fetchOne('SELECT COUNT(*) FROM ezsite_data'));
    }

    /**
     * The platform cannot name a table of its own on this connection.
     */
    private function executeWithoutNames(string $sql): void
    {
        $connection = $this->connection->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $connection);
        $connection->exec($sql);
    }

    /**
     * @param array<string, mixed>|null $settings
     * @param array<string, bool> $options
     */
    private function execute(
        ?array $settings,
        array $options,
        int $expectedStatus = Command::SUCCESS
    ): string {
        $schemaBuilder = self::createStub(SchemaBuilderInterface::class);
        $schemaBuilder->method('buildSchema')->willReturn(new Schema());
        $tester = new CommandTester(new AdoptDatabaseCommand(
            new DatabaseContentInspector($this->connection),
            new SchemaAdopter($this->connection, $schemaBuilder),
            new FieldTypeInspector(
                $this->connection,
                new ConverterRegistry(),
                new FieldTypeRegistry(),
                self::createStub(FieldTypeAliasResolverInterface::class)
            ),
            new NullAdapter(),
            exponentialSettings: $settings,
            extraLanguagesSupport: new ExtraLanguagesSupport(new DoctrineDatabase($this->connection))
        ));

        self::assertSame($expectedStatus, $tester->execute($options, ['interactive' => false]));

        return (string)preg_replace('/[\s!]+/', ' ', $tester->getDisplay());
    }
}
