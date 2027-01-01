<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Ibexa\Bundle\RepositoryInstaller\Adoption\DatabaseContentInspector;
use Ibexa\Bundle\RepositoryInstaller\Adoption\FieldTypeInspector;
use Ibexa\Bundle\RepositoryInstaller\Adoption\SchemaAdopter;
use Ibexa\Bundle\RepositoryInstaller\Command\AdoptDatabaseCommand;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\Core\FieldType\FieldTypeRegistry;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\ConverterRegistry;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesSupport;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData\DoctrineDatabase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @covers \Ibexa\Bundle\RepositoryInstaller\Command\AdoptDatabaseCommand
 */
final class AdoptDatabaseCommandTest extends TestCase
{
    private const TABLES = [
        'ezcontentobject (id INTEGER)',
        'ezcontentclass (id INTEGER, version INTEGER, identifier TEXT)',
        'ezcontentclass_attribute (contentclass_id INTEGER, version INTEGER, data_type_string TEXT)',
        'ezrole (id INTEGER, version INTEGER, name TEXT)',
        'ezpolicy (id INTEGER, role_id INTEGER)',
        'ezpolicy_limitation (policy_id INTEGER, identifier TEXT)',
        'ezsite_data (name TEXT, value TEXT)',
    ];

    /** @var Connection */
    private $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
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

    public function testNoHintWhenTheProjectLeavesOutNoLanguage(): void
    {
        self::assertStringNotContainsString('leaves out', $this->execute(['missing_languages' => []], []));
        self::assertStringNotContainsString('leaves out', $this->execute(null, []));
    }

    /**
     * @runInSeparateProcess
     *
     * @preserveGlobalState disabled
     */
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
     * @param array<string, mixed>|null $settings
     * @param array<string, bool> $options
     */
    private function execute(
        ?array $settings,
        array $options
    ): string {
        $schemaBuilder = $this->createStub(SchemaBuilderInterface::class);
        $schemaBuilder->method('buildSchema')->willReturn(new Schema());
        $tester = new CommandTester(new AdoptDatabaseCommand(
            new DatabaseContentInspector($this->connection),
            new SchemaAdopter($this->connection, $schemaBuilder),
            new FieldTypeInspector(
                $this->connection,
                new ConverterRegistry(),
                new FieldTypeRegistry()
            ),
            new NullAdapter(),
            null,
            $settings,
            new ExtraLanguagesSupport(new DoctrineDatabase($this->connection))
        ));

        self::assertSame(Command::SUCCESS, $tester->execute($options, ['interactive' => false]));

        return (string)preg_replace('/[\s!]+/', ' ', $tester->getDisplay());
    }
}
