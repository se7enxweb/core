<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Databases;

use DateTime;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Ibexa\Bundle\RepositoryInstaller\Adoption\SchemaAdopter;
use Ibexa\Bundle\RepositoryInstaller\Database\Copy\CopyRefusedException;
use Ibexa\Bundle\RepositoryInstaller\Database\Copy\OracleCopyEngine;
use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\ContentTypeService;
use Ibexa\Contracts\Core\Repository\LanguageService;
use Ibexa\Contracts\Core\Repository\LocationService;
use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\SearchService;
use Ibexa\Contracts\Core\Repository\URLAliasService;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Test\IbexaTestKernel;
use Ibexa\Core\Repository\Values\User\UserReference;
use Ibexa\Tests\Integration\SharedDatabase\ExponentialDatabase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * exponential:database:switch in every direction between the servers of the job.
 */
final class SwitchDatabaseTest extends TestCase
{
    private const string TARGET = 'TARGET_DATABASE_URL';

    /** The last table of the alphabet, so that the others are copied when it fails */
    private const string PROJECT_TABLE = 'z_of_the_project';

    private const array PROJECT_COLUMNS = [
        'name' => Types::STRING,
        'body' => Types::TEXT,
        'data' => Types::BLOB,
        'is_set' => Types::BOOLEAN,
        'price' => Types::DECIMAL,
        'width' => Types::FLOAT,
        'created' => Types::DATETIME_MUTABLE,
        'day' => Types::DATE_MUTABLE,
        'settings' => Types::JSON,
        'large' => Types::BIGINT,
    ];

    protected function tearDown(): void
    {
        unset($_ENV[self::TARGET], $_ENV[TestKernel::NAMES]);
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideDirections(): iterable
    {
        foreach (TestDatabase::getEngines() as $source) {
            foreach (TestDatabase::getEngines() as $target) {
                if (
                    ($source !== $target || count(TestDatabase::getEngines()) === 1)
                    && array_intersect([$source, $target], TestDatabase::getTestedEngines()) !== []
                ) {
                    yield "$source to $target" => [$source, $target];
                }
            }
        }
    }

    #[DataProvider('provideDirections')]
    public function testTheSiteIsTheSameOnTheNewDatabase(
        string $sourceEngine,
        string $targetEngine
    ): void {
        $source = $this->createDatabase($sourceEngine, 'source');
        $target = $this->createDatabase($targetEngine, 'target');
        $this->useDatabase($source->url);
        $this->install();
        foreach (['ibexa_content_type_field_definition', 'ibexa_content_field'] as $table) {
            // The first content has a field type of another package
            $this->execute(
                $source,
                "UPDATE $table SET data_type_string = 'ibexa_text' WHERE data_type_string IN ('ezrichtext', 'ibexa_richtext')"
            );
        }
        $contentId = $this->createContent();
        $this->createProjectTable($source);
        $content = $this->describeContent($contentId);
        self::assertSame([$contentId], $this->search('Zwergelstern'));

        $_ENV[self::TARGET] = $target->url;
        $this->assertSucceeds($this->switchDatabase(['--dry-run' => true]), 'Every value fits');
        $connection = $target->connect();
        self::assertSame([], $connection->createSchemaManager()->introspectTableNames());
        $connection->close();

        $output = $this->switchDatabase();
        $this->assertSucceeds($output, 'are the same in both');
        self::assertStringNotContainsString($target->url, $output[1]);

        // The old one is as it was
        self::assertSame($content, $this->describeContent($contentId));
        $isEmptyNull = $source->isOracle() || $target->isOracle();
        $rows = $this->readProjectTable($source, $isEmptyNull);
        self::assertCount(4, $rows);
        self::assertSame($rows, $this->readProjectTable($target, $isEmptyNull));
        $this->assertStoresEmojiOnOracle($source);
        $this->assertStoresEmojiOnOracle($target);
        $nextId = $this->createFolder('Next');

        $this->useDatabase($target->url);
        $this->assertIsReady(true);
        self::assertSame($content, $this->describeContent($contentId));
        self::assertSame([$contentId], $this->search('Zwergelstern'));
        // The id of the content that was deleted is not used again
        $this->assertNextId($nextId, $this->createFolder('Next'), $source);
        $this->editContent($contentId);
    }

    #[DataProvider('provideEngines')]
    public function testGoesOnAfterAnInterruption(string $engine): void
    {
        // Only SQLite takes every value in every column
        $source = $this->createDatabase('SQLite', 'source');
        $target = $this->createDatabase($engine, 'target');
        $this->useDatabase($source->url);
        $this->install();
        $this->createProjectTable($source);
        $this->execute($source, 'UPDATE ' . self::PROJECT_TABLE . " SET body = CAST(X'736563726574FF' AS TEXT) WHERE id = 7");

        $_ENV[self::TARGET] = $target->url;
        $problem = self::PROJECT_TABLE . '.body (id 7): the value is not valid UTF-8.';
        [$status, $display] = $this->switchDatabase(['--dry-run' => true]);
        self::assertSame(1, $status);
        self::assertStringContainsString($problem, $display);
        [$status, $display] = $this->switchDatabase();
        self::assertSame(1, $status);
        self::assertStringContainsString($problem, $display);
        self::assertStringNotContainsString('secret', $display);

        [$status, $display] = $this->switchDatabase();
        self::assertSame(1, $status);
        self::assertStringContainsString('--resume', $display);

        $this->useDatabase($target->url);
        self::assertStringContainsString('did not finish', $this->executeCommand('exponential:database:check')->getDisplay());
        self::assertStringContainsString(
            'was not run',
            $this->executeCommand('doctrine:schema:update', ['--force' => true])->getDisplay()
        );

        $this->useDatabase($source->url);
        $this->execute($source, 'UPDATE ' . self::PROJECT_TABLE . " SET body = 'mended' WHERE id = 7");
        $this->execute($source, "UPDATE ibexa_section SET name = 'Changed meanwhile' WHERE id = 1");
        $output = $this->switchDatabase(['--resume' => true]);
        $this->assertSucceeds($output, 'copied before, equal');
        self::assertSame(
            $this->readProjectTable($source, $target->isOracle()),
            $this->readProjectTable($target, $target->isOracle())
        );

        $this->useDatabase($target->url);
        $this->assertIsReady();
        self::assertSame('Changed meanwhile', $this->fetchOne($target, 'SELECT name FROM ibexa_section WHERE id = 1'));
    }

    #[DataProvider('provideEngines')]
    public function testNamesWhatIsNotCopied(string $engine): void
    {
        $source = $this->createDatabase($engine, 'source');
        $target = $this->createDatabase('SQLite', 'target');
        $this->useDatabase($source->url);
        $this->install();
        $_ENV[self::TARGET] = $target->url;
        self::assertStringNotContainsString('Not copied:', $this->switchDatabase(['--dry-run' => true])[1]);

        $this->execute(
            $source,
            'CREATE TABLE of_the_project (id INTEGER NOT NULL PRIMARY KEY, amount INTEGER, CONSTRAINT positive CHECK (amount > 0))'
        );
        $expected = ['Not copied: check'];
        if ($source->isSqlServer()) {
            $this->execute($source, 'CREATE UNIQUE INDEX by_amount ON of_the_project (amount) INCLUDE (id) WHERE amount > 5');
            $expected[] = 'Not copied: order or added columns of the index of_the_project.by_amount.';
            $expected[] = 'Not copied: condition of the index of_the_project.by_amount.';
        }
        if ($source->isOracle()) {
            $this->execute($source, 'ALTER TABLE of_the_project ADD (moment TIMESTAMP(3))');
            $this->execute($source, 'CREATE INDEX by_size ON of_the_project (ABS(amount))');
            $this->execute($source, 'CREATE SEQUENCE numbers_of_the_project');
            $expected[] = 'Not copied: sequence numbers_of_the_project.';
            $expected[] = 'Not copied: fractions of a second in the column of_the_project.moment.';
            $expected[] = 'The index by_size of the table of_the_project is on a calculation, and is not copied.';
        }

        [$status, $display] = $this->switchDatabase(['--dry-run' => true]);
        self::assertSame(0, $status, $display);
        foreach ($expected as $message) {
            self::assertStringContainsString($message, $display);
        }
    }

    #[DataProvider('provideEngines')]
    public function testRefusesADatabaseThatIsNotEmpty(string $engine): void
    {
        $source = $this->createDatabase('SQLite', 'source');
        $target = $this->createDatabase($engine, 'target');
        $this->execute($target, 'CREATE TABLE of_somebody (id INTEGER)');
        $this->useDatabase($source->url);
        $this->install();
        $_ENV[self::TARGET] = $target->url;

        foreach ([[], ['--resume' => true], ['--dry-run' => true]] as $options) {
            [$status, $display] = $this->switchDatabase($options);
            self::assertSame(1, $status);
            self::assertStringContainsString('is not empty: it has 1 tables', $display);
        }
    }

    #[DataProvider('provideEngines')]
    public function testRefusesADatabaseWithExponentialWhereNoTestCopiesOne(string $engine): void
    {
        $target = $this->createDatabase($engine, 'target');
        if (!$target->isOracle()) {
            $this->expectNotToPerformAssertions();

            return;
        }

        $source = $this->createDatabase('SQLite', 'source');
        $this->useDatabase($source->url);
        $this->install();
        $this->execute($source, 'CREATE TABLE ezcontentobject (id INTEGER PRIMARY KEY)');
        $_ENV[self::TARGET] = $target->url;

        [$status, $display] = $this->switchDatabase(['--with-exponential' => true]);
        self::assertSame(1, $status);
        self::assertStringContainsString('cannot be copied to or from Oracle yet', $display);
    }

    /**
     * As Exponential numbers its tables on Oracle, and projects that are older than identity columns do too.
     */
    #[DataProvider('provideEngines')]
    public function testRefusesTablesNumberedByATriggerOnOracle(string $engine): void
    {
        $source = $this->createDatabase($engine, 'source');
        if (!$source->isOracle()) {
            $this->expectNotToPerformAssertions();

            return;
        }

        $target = $this->createDatabase('SQLite', 'target');
        $this->useDatabase($source->url);
        $this->install();
        $administrator = $source->connectAsAdministrator();
        $administrator->executeStatement("GRANT CREATE TRIGGER TO $source->name");
        $administrator->close();
        $withoutNumber = 'gets no number of its own';
        // The command itself refuses a database that has the names of the platform
        $getDifferences = static function (): string {
            $adopter = self::getContainer()->get(SchemaAdopter::class);
            self::assertInstanceOf(SchemaAdopter::class, $adopter);

            return json_encode($adopter->plan()->getDifferences(), JSON_THROW_ON_ERROR);
        };
        self::assertStringNotContainsString($withoutNumber, $getDifferences());
        $this->execute($source, 'ALTER TABLE ibexa_section MODIFY (id DROP IDENTITY)');
        self::assertStringContainsString($withoutNumber, $getDifferences());

        $this->execute($source, 'CREATE TABLE of_the_project (id INTEGER NOT NULL PRIMARY KEY, amount INTEGER)');
        foreach (['ibexa_section', 'of_the_project'] as $table) {
            $this->execute($source, "CREATE SEQUENCE s_$table START WITH 1000");
            $this->execute($source, <<<SQL
                BEGIN
                    EXECUTE IMMEDIATE 'CREATE OR REPLACE TRIGGER {$table}_tr
                        BEFORE INSERT ON $table FOR EACH ROW WHEN (new.id IS NULL)
                        BEGIN SELECT s_$table.nextval INTO :new.id FROM dual; END;';
                END;
                SQL);
        }
        $this->execute($source, 'INSERT INTO of_the_project (amount) VALUES (1)');
        self::assertSame(1000, (int)$this->fetchOne($source, 'SELECT id FROM of_the_project'));
        self::assertStringNotContainsString($withoutNumber, $getDifferences());

        $_ENV[self::TARGET] = $target->url;
        foreach ([[], ['--dry-run' => true]] as $options) {
            [$status, $display] = $this->switchDatabase($options);
            self::assertSame(1, $status, $display);
            self::assertStringContainsString('ibexa_section, of_the_project', $display);
        }
    }

    /**
     * The dry run cannot find them: only the new database knows which values are the same to it.
     */
    #[DataProvider('provideValuesThatCanBeTheSame')]
    public function testNamesTheTableWithValuesThatAreTheSameInTheNewDatabase(
        string $engine,
        string $difference,
        string $value
    ): void {
        $source = $this->createDatabase('SQLite', 'source');
        $target = $this->createDatabase($engine, 'target');
        $this->useDatabase($source->url);
        $this->install();
        $this->execute($source, 'CREATE TABLE z_codes (id INTEGER NOT NULL PRIMARY KEY, code VARCHAR(20) NOT NULL)');
        $this->execute($source, 'CREATE UNIQUE INDEX z_codes_code ON z_codes (code)');
        $this->execute($source, "INSERT INTO z_codes (id, code) VALUES (1, 'secret'), (2, '$value')");
        $_ENV[self::TARGET] = $target->url;

        $this->assertSucceeds($this->switchDatabase(['--dry-run' => true]), 'The copy then stops, and names the table');
        $output = $this->switchDatabase();
        if (!$target->ignores($difference)) {
            $this->assertSucceeds($output, 'are the same in both');

            return;
        }

        self::assertSame(1, $output[0], $output[1]);
        self::assertStringContainsString('takes two rows of the table z_codes for the same', $output[1]);
        self::assertStringNotContainsString('secret', strtolower($output[1]));

        // The new database is refused until the copy is complete
        $this->useDatabase($target->url);
        $tester = $this->executeCommand('exponential:database:check');
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('did not finish', $tester->getDisplay());

        $this->useDatabase($source->url);
        $this->execute($source, "UPDATE z_codes SET code = 'other' WHERE id = 2");
        $this->assertSucceeds($this->switchDatabase(['--resume' => true]), 'copied before, equal');
        $this->useDatabase($target->url);
        $this->assertIsReady();
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideValuesThatCanBeTheSame(): iterable
    {
        foreach (TestDatabase::getTestedEngines() as $engine) {
            foreach (['case' => 'SECRET', 'blanks' => 'secret ', 'accents' => 'sécret'] as $difference => $value) {
                yield "$engine, $difference" => [$engine, $difference, $value];
            }
        }
    }

    #[DataProvider('provideEngines')]
    public function testSaysWhatOracleTakesForNoValue(string $engine): void
    {
        $target = $this->createDatabase($engine, 'target');
        if (!$target->isOracle()) {
            $this->expectNotToPerformAssertions();

            return;
        }

        $source = $this->createDatabase('SQLite', 'source');
        $this->useDatabase($source->url);
        $this->install();
        $this->execute($source, 'CREATE TABLE z_codes (code VARCHAR(20) NOT NULL PRIMARY KEY, one INTEGER, two INTEGER)');
        $this->execute($source, 'CREATE UNIQUE INDEX z_codes_both ON z_codes (one, two)');
        $this->execute($source, "INSERT INTO z_codes (code, one, two) VALUES ('', 1, 1), ('a', 2, NULL), ('b', 2, NULL)");
        $_ENV[self::TARGET] = $target->url;

        foreach ([['--dry-run' => true], []] as $options) {
            [$status, $display] = $this->switchDatabase($options);
            self::assertSame(1, $status);
            self::assertStringContainsString('z_codes.code: the value is empty, which Oracle takes for no value', $display);
        }

        $this->execute($source, "UPDATE z_codes SET code = 'c' WHERE code = ''");
        [$status, $display] = $this->switchDatabase(['--resume' => true]);
        self::assertSame(1, $status);
        self::assertStringContainsString('takes two rows of the table z_codes for the same', $display);
        self::assertStringContainsString('or have no value in one of the columns', $display);

        $this->execute($source, "UPDATE z_codes SET two = 3 WHERE code = 'a'");
        $this->assertSucceeds($this->switchDatabase(['--resume' => true]), 'are the same in both');
    }

    /**
     * The extension only gives a warning for a long text whose old value is gone.
     */
    #[DataProvider('provideEngines')]
    public function testStopsWhenOracleNoLongerHasAnOldValue(string $engine): void
    {
        $database = $this->createDatabase($engine, 'source');
        if (!$database->isOracle()) {
            $this->expectNotToPerformAssertions();

            return;
        }

        $this->execute(
            $database,
            'CREATE TABLE z_texts (id INTEGER NOT NULL PRIMARY KEY, body CLOB) LOB (body) STORE AS SECUREFILE (RETENTION NONE)'
        );
        $writer = $database->connect();
        $writer->insert('z_texts', ['id' => 1, 'body' => str_repeat('0123456789', 50000)], ['body' => Types::TEXT]);
        $reader = $database->connect();
        $copyEngine = new OracleCopyEngine();
        $copyEngine->startSnapshot($reader);
        $message = null;
        for ($i = 0; $i < 200 && $message === null; ++$i) {
            $writer->update('z_texts', ['body' => str_repeat(sprintf('%03d 234567', $i), 50000)], ['id' => 1], ['body' => Types::TEXT]);
            try {
                foreach ($copyEngine->readRows($reader, 'SELECT id, body FROM z_texts') as $row) {
                    self::assertSame(500000, strlen((string)$row[1]));
                }
            } catch (CopyRefusedException $e) {
                $message = $e->getMessage();
            }
        }
        $reader->close();
        $writer->close();

        self::assertStringContainsString('have an administrator raise UNDO_RETENTION', (string)$message);
    }

    #[DataProvider('provideEngines')]
    public function testCopiesWithoutASnapshotAndSaysSo(string $engine): void
    {
        $source = $this->createDatabase($engine, 'source');
        if (!$source->isSqlServer()) {
            $this->expectNotToPerformAssertions();

            return;
        }

        $this->execute($source, "ALTER DATABASE $source->name SET ALLOW_SNAPSHOT_ISOLATION OFF");
        $target = $this->createDatabase('SQLite', 'target');
        $this->useDatabase($source->url);
        $this->install();
        $_ENV[self::TARGET] = $target->url;

        $output = $this->switchDatabase();
        $this->assertSucceeds($output, 'are the same in both');
        self::assertStringContainsString('does not allow snapshots', $output[1]);
    }

    public function testCopiesNothingWithoutConfirmationOrAddress(): void
    {
        $source = $this->createDatabase('SQLite', 'source');
        $target = $this->createDatabase('SQLite', 'target');
        $this->useDatabase($source->url);
        $this->install();

        self::assertSame(2, $this->executeCommand('exponential:database:switch', ['--maintenance-is-on' => true])->getStatusCode());
        $_ENV[self::TARGET] = $target->url;
        self::assertSame(2, $this->executeCommand('exponential:database:switch')->getStatusCode());
        self::assertFileDoesNotExist($target->getFile());
    }

    #[DataProvider('provideDirections')]
    public function testCopiesADatabaseWithExponential(
        string $sourceEngine,
        string $targetEngine
    ): void {
        $directory = (string)getenv('EXPONENTIAL_DIR');
        if ($directory === '') {
            self::markTestSkipped('EXPONENTIAL_DIR is the path of a checkout of Exponential.');
        }

        $source = $this->createDatabase($sourceEngine, 'source');
        $target = $this->createDatabase($targetEngine, 'target');
        if ($source->isOracle() || $target->isOracle()) {
            self::markTestSkipped('The command refuses this, see testRefusesADatabaseWithExponentialWhereNoTestCopiesOne().');
        }
        putenv('EXPECTED_DATABASE=' . str_replace('-', ' ', $sourceEngine));
        $connection = $source->connect();
        (new ExponentialDatabase($connection, $directory))->create();
        $connection->close();

        $_ENV[TestKernel::NAMES] = '1';
        $this->useDatabase($source->url);
        $tester = $this->executeCommand('exponential:database:adopt', ['--apply' => true, '--backup-exists' => true]);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $folderId = $this->createFolder('Shared');
        $draftNumber = $this->saveDraft($folderId, 'Shared, a draft');
        // Exponential has another name for the column there
        $getSizeColumn = static fn (TestDatabase $database): string => $database->isSqlServer() ? 'filesize' : 'size';
        $this->execute($source, sprintf(
            'INSERT INTO ezdfsfile (name_hash, name, name_trunk, datatype, scope, %s, mtime, expired, status) '
            . "VALUES ('0123', 'var/a.png', 'var/a.png', 'image/png', 'image', 5000000000, 1, 0, 0)",
            $getSizeColumn($source)
        ));

        $_ENV[self::TARGET] = $target->url;
        [$status, $display] = $this->switchDatabase();
        self::assertSame(1, $status);
        self::assertStringContainsString('--with-exponential', $display);
        $this->assertSucceeds($this->switchDatabase(['--with-exponential' => true]), 'settings/override/site.ini.append.php');
        self::assertSame($this->countRows($source), $this->countRows($target));
        self::assertSame(5000000000, (int)$this->fetchOne($target, sprintf('SELECT %s FROM ezdfsfile', $getSizeColumn($target))));
        $nextId = $this->createFolder('Next');

        $this->useDatabase($target->url);
        $this->assertIsReady();
        self::assertSame('Shared', $this->getService(ContentService::class)->loadContent($folderId)->getName());
        $this->setAdministratorUser();
        self::assertSame(
            'Shared, a draft',
            $this->getService(ContentService::class)->loadContent($folderId, null, $draftNumber)->getName()
        );
        self::assertSame($nextId, $this->createFolder('Next'));
        $draftNumber = $this->saveDraft($nextId, 'Next, a draft');
        self::assertSame(
            'Next, a draft',
            $this->getService(ContentService::class)->loadContent($nextId, null, $draftNumber)->getName()
        );
        self::assertSame('Next', $this->getService(ContentService::class)->loadContent($nextId)->getName());
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{int, string}
     */
    private function switchDatabase(array $options = []): array
    {
        $tester = $this->executeCommand('exponential:database:switch', $options + ['--maintenance-is-on' => true]);

        // The messages are broken into lines
        return [$tester->getStatusCode(), (string)preg_replace('/\s+/', ' ', $tester->getDisplay())];
    }

    /**
     * @param array{int, string} $output
     */
    private function assertSucceeds(
        array $output,
        string $message
    ): void {
        self::assertSame(0, $output[0], $output[1]);
        self::assertStringContainsString($message, $output[1]);
    }

    /**
     * Its character set UTF8 has other bytes for an emoji, and none of the four that the others store. Reading it with the
     * same wrong setting would not show that.
     */
    private function assertStoresEmojiOnOracle(TestDatabase $database): void
    {
        if (!$database->isOracle()) {
            return;
        }

        foreach (['name' => "\u{1F600}", 'body' => "a\r\n\u{1F600}"] as $column => $text) {
            $bytes = $this->fetchOne($database, sprintf(
                'SELECT RAWTOHEX(UTL_RAW.CAST_TO_RAW(DBMS_LOB.SUBSTR(TO_CLOB(%s), 5, 1))) FROM %s WHERE id = 7',
                $column,
                self::PROJECT_TABLE
            ));
            self::assertIsString($bytes);
            self::assertStringStartsWith(strtoupper(bin2hex($text)), $bytes);
        }
    }

    /**
     * Oracle only tells where its next portion of ids begins.
     */
    private function assertNextId(
        int $expected,
        int $id,
        TestDatabase $source
    ): void {
        if (!$source->isOracle()) {
            self::assertSame($expected, $id);

            return;
        }

        self::assertGreaterThanOrEqual($expected, $id);
        self::assertLessThanOrEqual($expected + 20, $id);
    }

    private function assertIsReady(bool $isLikeNew = false): void
    {
        $tester = $this->executeCommand('exponential:database:check', ['--format' => 'json']);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $report = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        $names = array_column(array_filter($report['checks'], static fn (array $check): bool => $check['status'] !== 'ok'), 'name');
        self::assertNotContains('indexes', $names, $tester->getDisplay());
        if ($isLikeNew) {
            // No column or index is defined in another way than after an installation. Some are test versions.
            self::assertSame([], array_values(array_diff($names, ['level'])), $tester->getDisplay());
        }
    }

    /**
     * Content in two languages with a relation, a date before 1970 and characters of four bytes.
     */
    private function createContent(): int
    {
        $this->setAdministratorUser();
        $languageService = $this->getService(LanguageService::class);
        $language = $languageService->newLanguageCreateStruct();
        $language->languageCode = 'ger-DE';
        $language->name = 'German';
        $languageService->createLanguage($language);

        $contentTypeService = $this->getService(ContentTypeService::class);
        $struct = $contentTypeService->newContentTypeCreateStruct('switched');
        $struct->mainLanguageCode = 'eng-GB';
        $struct->names = ['eng-GB' => 'Switched'];
        $fields = [
            'title' => 'ibexa_string',
            'body' => 'ibexa_text',
            'width' => 'ibexa_float',
            'born' => 'ibexa_date',
            'is_open' => 'ibexa_boolean',
            'related' => 'ibexa_object_relation_list',
            'keywords' => 'ibexa_keyword',
        ];
        $position = 0;
        foreach ($fields as $identifier => $type) {
            $field = $contentTypeService->newFieldDefinitionCreateStruct($identifier, $type);
            $field->names = ['eng-GB' => $identifier];
            $field->position = ++$position;
            $field->isTranslatable = in_array($identifier, ['title', 'body'], true);
            $field->isSearchable = $identifier === 'title';
            $struct->addFieldDefinition($field);
        }
        $draft = $contentTypeService->createContentType($struct, [$contentTypeService->loadContentTypeGroupByIdentifier('Content')]);
        $contentTypeService->publishContentTypeDraft($draft);

        $relatedId = $this->createFolder('Related');
        $contentService = $this->getService(ContentService::class);
        $content = $contentService->newContentCreateStruct(
            $contentTypeService->loadContentTypeByIdentifier('switched'),
            'eng-GB'
        );
        $content->setField('title', "Dwarf \u{1F31F} star");
        $content->setField('title', "Zwergelstern \u{20BB7}", 'ger-DE');
        $content->setField('body', str_repeat("A long text with \u{1F600}\n", 20000));
        $content->setField('body', '', 'ger-DE');
        $content->setField('width', 0.1);
        $content->setField('born', new DateTime('1912-06-23 00:00:00 UTC')->getTimestamp());
        $content->setField('is_open', true);
        $content->setField('related', [$relatedId]);
        $content->setField('keywords', ['stars', "\u{1F31F}"]);
        $draft = $contentService->createContent(
            $content,
            [$this->getService(LocationService::class)->newLocationCreateStruct(2)]
        );
        $contentId = $contentService->publishVersion($draft->getVersionInfo())->id;
        $this->editContent($contentId);

        // The counter of the old database is higher than the highest id
        $deletedId = $this->createFolder('Deleted');
        self::assertGreaterThan($contentId, $deletedId);
        $contentService->deleteContent($contentService->loadContentInfo($deletedId));

        return $contentId;
    }

    private function editContent(int $contentId): void
    {
        $this->setAdministratorUser();
        $contentService = $this->getService(ContentService::class);
        $draft = $contentService->createContentDraft($contentService->loadContentInfo($contentId));
        $update = $contentService->newContentUpdateStruct();
        $update->setField('title', "Dwarf star \u{1F31F}", 'eng-GB');
        $versionNumber = $draft->getVersionInfo()->versionNo;
        $contentService->updateContent($draft->getVersionInfo(), $update);
        $published = $contentService->publishVersion($contentService->loadVersionInfoById($contentId, $versionNumber));

        self::assertSame($versionNumber, $published->getVersionInfo()->versionNo);
    }

    private function createFolder(string $name): int
    {
        $this->setAdministratorUser();
        $contentService = $this->getService(ContentService::class);
        $folder = $contentService->newContentCreateStruct(
            $this->getService(ContentTypeService::class)->loadContentTypeByIdentifier('folder'),
            // The main language of the content that is there
            $contentService->loadContentInfo(1)->mainLanguageCode
        );
        $folder->setField('name', $name);
        $draft = $contentService->createContent($folder, [$this->getService(LocationService::class)->newLocationCreateStruct(2)]);

        return $contentService->publishVersion($draft->getVersionInfo())->id;
    }

    private function saveDraft(
        int $contentId,
        string $name
    ): int {
        $contentService = $this->getService(ContentService::class);
        $draft = $contentService->createContentDraft($contentService->loadContentInfo($contentId));
        $changes = $contentService->newContentUpdateStruct();
        $changes->setField('name', $name);

        return $contentService->updateContent($draft->getVersionInfo(), $changes)->getVersionInfo()->versionNo;
    }

    /**
     * @return array<string, mixed>
     */
    private function describeContent(int $contentId): array
    {
        $this->setAdministratorUser();
        $contentService = $this->getService(ContentService::class);
        $content = $contentService->loadContent($contentId);
        $fields = [];
        foreach ($content->getFields() as $field) {
            $fields[] = $field->fieldDefIdentifier . ' ' . $field->languageCode . ' ' . serialize($field->value);
        }
        sort($fields);
        $info = $content->getVersionInfo();
        // Databases return the languages in an order of their own
        $names = $info->getNames();
        ksort($names);
        $related = [];
        foreach ($contentService->loadRelationList($info) as $relation) {
            $related[] = $relation->getRelation()?->getDestinationContentInfo()->id;
        }

        return [
            'fields' => $fields,
            'names' => $names,
            'versions' => count([...$contentService->loadVersions($info->getContentInfo())]),
            'created' => $info->creationDate->getTimestamp(),
            'related' => $related,
            'path' => $this->getService(LocationService::class)->loadLocation((int)$info->getContentInfo()->mainLocationId)->pathString,
            'alias' => array_map(
                static fn ($alias): string => $alias->path,
                [...$this->getService(URLAliasService::class)->listLocationAliases(
                    $this->getService(LocationService::class)->loadLocation((int)$info->getContentInfo()->mainLocationId),
                    false,
                    'eng-GB'
                )]
            ),
        ];
    }

    /**
     * @return list<int>
     */
    private function search(string $text): array
    {
        $this->setAdministratorUser();
        $query = new Query(['query' => new Criterion\FullText($text)]);
        $ids = [];
        foreach ($this->getService(SearchService::class)->findContent($query, ['languages' => ['ger-DE']]) as $hit) {
            $content = $hit->valueObject;
            self::assertInstanceOf(Content::class, $content);
            $ids[] = $content->id;
        }

        return $ids;
    }

    private function createProjectTable(TestDatabase $database): void
    {
        $columns = [Column::editor()->setUnquotedName('id')->setTypeName(Types::INTEGER)->setAutoincrement(true)->create()];
        foreach (self::PROJECT_COLUMNS as $name => $type) {
            $editor = Column::editor()->setUnquotedName($name)->setTypeName($type)->setNotNull(false);
            if ($type === Types::STRING) {
                $editor->setLength(100);
            } elseif ($type === Types::DECIMAL) {
                $editor->setPrecision(14)->setScale(4);
            }
            $columns[] = $editor->create();
        }
        $connection = $database->connect();
        $table = Table::editor()
            ->setUnquotedName(self::PROJECT_TABLE)
            ->setColumns(...$columns)
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create());
        $connection->createSchemaManager()->createTable($table->create());

        $data = implode('', array_map(chr(...), range(0, 255)));
        $created = new DateTime('1901-02-03 04:05:06');
        $rows = [
            5 => ['', '', '', false, '0', 0.0, $created, $created, [], 0],
            6 => [null, null, null, null, null, null, null, null, null, null],
            7 => ["\u{1F600} ' \\ ", "a\r\n\u{1F600}b", $data, true, '-1234567.8901', -1.5e-7, $created, $created, ['b' => 1, 'a' => ["\u{1F600}", 0.1]], PHP_INT_MAX],
            8 => ['007', str_repeat("0123456\u{1F600}", 270000), str_repeat($data, 8000), true, '0.1', 1.0e100, $created, $created, ['x' => null], PHP_INT_MIN],
        ];
        foreach ($rows as $id => $values) {
            $connection->insert(
                self::PROJECT_TABLE,
                ['id' => $id] + array_combine(array_keys(self::PROJECT_COLUMNS), $values),
                ['id' => Types::INTEGER] + self::PROJECT_COLUMNS
            );
        }
        $connection->close();
    }

    /**
     * Compared as PHP sees the values, apart from what the command itself compares.
     *
     * @param bool $isEmptyNull whether one of the two databases takes an empty value for NULL
     *
     * @return list<string>
     */
    private function readProjectTable(
        TestDatabase $database,
        bool $isEmptyNull
    ): array {
        $connection = $database->connect();
        $rows = [];
        foreach ($connection->iterateAssociative('SELECT * FROM ' . self::PROJECT_TABLE . ' ORDER BY id') as $row) {
            $values = [(int)$row['id']];
            foreach (self::PROJECT_COLUMNS as $name => $type) {
                $value = $connection->convertToPHPValue($row[$name], $type);
                if (is_resource($value)) {
                    $value = (string)stream_get_contents($value);
                }
                $values[$name] = match (true) {
                    $value === '' && $isEmptyNull => null,
                    $type === Types::BLOB && $value !== null => md5((string)$value),
                    // Some drivers return the largest and the smallest one as a text
                    $type === Types::BIGINT && $value !== null => (string)$value,
                    $type === Types::DECIMAL && $value !== null => number_format((float)$value, 4, '.', ''),
                    is_string($value) && strlen($value) > 1000 => md5($value),
                    is_array($value) => $this->sort($value),
                    default => $value,
                };
            }
            $rows[] = serialize($values);
        }
        $connection->close();

        return $rows;
    }

    /**
     * MySQL and MariaDB change the order of the keys.
     *
     * @param array<mixed> $values
     *
     * @return array<mixed>
     */
    private function sort(array $values): array
    {
        ksort($values);

        return $values;
    }

    /**
     * @return array<string, int>
     */
    private function countRows(TestDatabase $database): array
    {
        $connection = $database->connect();
        $rows = [];
        foreach ($connection->createSchemaManager()->introspectTableNames() as $name) {
            $name = $name->getUnqualifiedName()->getValue();
            // The full-text index of Exponential on SQLite
            if (!str_starts_with($name, 'expaudit_event_fts')) {
                $rows[$name] = (int)$connection->fetchOne('SELECT COUNT(*) FROM ' . $connection->quoteSingleIdentifier($name));
            }
        }
        $connection->close();
        ksort($rows);

        return $rows;
    }

    private function execute(
        TestDatabase $database,
        string $sql
    ): void {
        $connection = $database->connect();
        $connection->executeStatement($sql);
        $connection->close();
    }

    private function fetchOne(
        TestDatabase $database,
        string $sql
    ): mixed {
        $connection = $database->connect();
        $value = $connection->fetchOne($sql);
        $connection->close();

        return $value;
    }

    private function setAdministratorUser(): void
    {
        $this->getService(PermissionResolver::class)->setCurrentUserReference(new UserReference(14));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function getService(string $class): object
    {
        $service = self::getContainer()->get(IbexaTestKernel::getAliasServiceId($class));
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
