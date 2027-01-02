<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use DateTime;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Column;
use Ibexa\Bundle\RepositoryInstaller\Adoption\DatabaseContentInspector;
use Ibexa\Contracts\Core\IO\BinaryFileCreateStruct;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\Location;
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion\FullText;
use Ibexa\Contracts\Core\Repository\Values\ContentType\FieldDefinition;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\LocationLimitation;
use Ibexa\Contracts\Core\Repository\Values\User\Limitation\SubtreeLimitation;
use Ibexa\Contracts\DoctrineSchema\Database\DefaultTableOptions;
use Ibexa\Core\FieldType\Keyword\Value as KeywordValue;
use Ibexa\Core\IO\IOMetadataHandler\LegacyDFSCluster;
use Ibexa\Core\MVC\Symfony\Templating\FieldBlockRendererInterface;
use Ibexa\DoctrineSchema\Database\Collation\SiteCollationReader;
use PHPUnit\Framework\Attributes\Depends;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The platform and an Exponential 6 kernel use one database. The tests build on each other, in this order.
 *
 * Exponential itself does not run here: its SQL files create the database, and its writes are repeated as the
 * statements its kernel sends, which do not know the columns the platform added.
 */
final class AdoptExponentialDatabaseTest extends KernelTestCase
{
    private const int ADMIN_ID = 14;
    private const string FOLDER_TYPE = 'folder';
    private const int ANONYMOUS_ID = 10;
    private const int ROOT_LOCATION_ID = 2;
    private const int USERS_ROOT_LOCATION_ID = 5;
    private const string IMAGE_FILE = __DIR__ . '/../Core/Repository/FieldType/_fixtures/image.jpg';
    private const string OTHER_IMAGE_FILE = __DIR__ . '/../Core/Repository/FieldType/_fixtures/image.png';

    private Connection $connection;

    private ExponentialDatabase $database;

    public static function setUpBeforeClass(): void
    {
        $directory = (string)getenv('EXPONENTIAL_DIR');
        if ($directory === '') {
            self::markTestSkipped('Set EXPONENTIAL_DIR to a checkout of se7enxweb/exponential.');
        }

        self::bootKernel();
        (new ExponentialDatabase(self::getConnection(), $directory))->create();
        self::ensureKernelShutdown();
    }

    public static function tearDownAfterClass(): void
    {
        self::bootKernel();
        (new ExponentialDatabase(self::getConnection(), (string)getenv('EXPONENTIAL_DIR')))->drop();
        self::ensureKernelShutdown();

        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getConnection();
        $this->database = new ExponentialDatabase($this->connection, (string)getenv('EXPONENTIAL_DIR'));
    }

    public function testPlanChangesNothing(): void
    {
        $rows = $this->database->countRows();
        self::assertGreaterThan(0, $rows['ibexa_content']);

        $tester = $this->executeCommand('exponential:database:adopt', ['--dump-sql' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('ezuser.password_updated_at', $tester->getDisplay());
        self::assertStringContainsString('ALTER TABLE', $tester->getDisplay());
        self::assertStringNotContainsString('DROP ', $tester->getDisplay());
        // Exponential does not know the names of the platform
        self::assertStringNotContainsString('ibexa_user.', $tester->getDisplay());
        self::assertDoesNotMatchRegularExpression('/ALTER TABLE \W?ibexa_user\W/', $tester->getDisplay());
        self::assertStringContainsString('"ibexa.shared_database.exponential_root"', $tester->getDisplay());
        self::assertSame($rows, $this->database->countRows());
        self::assertFalse($this->hasColumn('ibexa_user', 'password_updated_at'));
    }

    public function testApplyAsksForABackup(): void
    {
        $rows = $this->database->countRows();

        $tester = $this->executeCommand('exponential:database:adopt', ['--apply' => true]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('--backup-exists', $tester->getDisplay());
        self::assertSame($rows, $this->database->countRows());
        self::assertFalse($this->hasColumn('ibexa_user', 'password_updated_at'));
    }

    public function testApplyAddsWhatIsMissingAndKeepsEveryRow(): void
    {
        $rows = $this->database->countRows();

        $tester = $this->executeCommand('exponential:database:adopt', ['--apply' => true, '--backup-exists' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertTrue($this->hasColumn('ibexa_user', 'password_updated_at'));
        // The note for Exponential that the platform can save in more than 62 languages
        ++$rows['ibexa_site_data'];
        self::assertSame($rows, array_intersect_key($this->database->countRows(), $rows));
    }

    /**
     * MySQL and MariaDB refuse to compare texts of two collations.
     */
    #[Depends('testApplyAddsWhatIsMissingAndKeepsEveryRow')]
    public function testNewTablesHaveTheCollationOfTheContent(): void
    {
        $siteCollation = (new SiteCollationReader())->read($this->connection);
        if (!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::assertNull($siteCollation);

            return;
        }

        $collation = $siteCollation->collation ?? DefaultTableOptions::COLLATION;
        self::assertSame($collation, $this->connection->fetchOne(
            'SELECT table_collation FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            ['ibexa_token']
        ));
    }

    #[Depends('testApplyAddsWhatIsMissingAndKeepsEveryRow')]
    public function testSecondRunHasNothingToDo(): void
    {
        self::assertTrue((new DatabaseContentInspector($this->connection))->hasExponentialContent());

        $rows = $this->database->countRows();

        $tester = $this->executeCommand('exponential:database:adopt', ['--apply' => true, '--backup-exists' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Nothing to do', $tester->getDisplay());
        self::assertSame($rows, $this->database->countRows());
    }

    /**
     * A column that is too short is only widened on request, and keeps its values.
     */
    #[Depends('testSecondRunHasNothingToDo')]
    public function testShortColumnIsWidenedOnRequest(): void
    {
        $isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;
        $column = 'ezcontentclass_attribute.data_text1';
        $set = 'UPDATE ezcontentclass_attribute SET data_text1 = ? WHERE identifier = ? AND contentclass_id = 1';
        $this->connection->executeStatement($set, ['kept', 'name']);
        $before = $this->getTextColumn();

        $display = $this->executeCommand('exponential:database:adopt', [])->getDisplay();
        if ($isSqlite || $before->getLength() === 255) {
            self::assertStringNotContainsString($column, $display);
            self::assertStringNotContainsString(
                'ALTER TABLE',
                $this->executeCommand('exponential:database:adopt', ['--widen-columns' => true])->getDisplay()
            );

            return;
        }
        self::assertStringContainsString($column, $display);
        self::assertStringContainsString('--widen-columns', $display);

        $display = $this->executeCommand('exponential:database:adopt', ['--widen-columns' => true])->getDisplay();
        self::assertSame(1, substr_count($display, 'ALTER TABLE'), $display);
        self::assertSame(50, $this->getTextColumn()->getLength());

        $arguments = ['--widen-columns' => true, '--apply' => true];
        self::assertSame(
            Command::INVALID,
            $this->executeCommand('exponential:database:adopt', $arguments)->getStatusCode()
        );
        $tester = $this->executeCommand('exponential:database:adopt', $arguments + ['--backup-exists' => true]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        $after = $this->getTextColumn();
        self::assertSame(255, $after->getLength());
        self::assertSame(
            [$before->getNotnull(), $before->getDefault(), $before->getCollation()],
            [$after->getNotnull(), $after->getDefault(), $after->getCollation()]
        );
        self::assertSame('kept', $this->connection->fetchOne(
            'SELECT data_text1 FROM ezcontentclass_attribute WHERE identifier = ? AND contentclass_id = 1 AND version = 0',
            ['name']
        ));
        $this->connection->executeStatement($set, [str_repeat('x', 255), 'name']);
        $this->connection->executeStatement($set, ['', 'name']);

        $display = $this->executeCommand('exponential:database:adopt', $arguments + ['--backup-exists' => true])->getDisplay();
        self::assertStringContainsString('Nothing to do', $display);
        self::assertStringNotContainsString($column, $display);
    }

    /**
     * PostgreSQL refuses to compare a boolean with a number, and to store the one in a column for the other.
     */
    #[Depends('testApplyAddsWhatIsMissingAndKeepsEveryRow')]
    public function testBothUseTheClusterTable(): void
    {
        $file = 'images/a.png';
        $hash = md5($file);
        $handler = new LegacyDFSCluster($this->connection);

        // Exponential writes a file, and does not name every column
        $this->connection->executeStatement(
            'INSERT INTO ezdfsfile (name_hash, name, name_trunk, datatype, scope, size, mtime)'
            . " VALUES (?, ?, ?, 'image/png', 'image', 1, 1)",
            [$hash, $file, $file]
        );
        self::assertEquals(
            0,
            $this->connection->fetchOne('SELECT expired + status FROM ezdfsfile WHERE name_hash = ?', [$hash]),
            'The defaults should be numbers'
        );
        self::assertEquals(1, $handler->load($file)->size);

        // Exponential deletes it, and keeps the row
        $this->connection->executeStatement(
            'UPDATE ezdfsfile SET expired = 1, mtime = -mtime WHERE name_hash = ? AND expired = 0',
            [$hash]
        );
        self::assertFalse($handler->exists($file));

        // The platform writes it again, over the row that is left
        $handler->create($this->getClusterFile($file, 2));
        self::assertEquals(2, $handler->load($file)->size);
        self::assertEquals(2, $this->connection->fetchOne(
            'SELECT size FROM ezdfsfile WHERE name_hash = ? AND expired = 0',
            [$hash]
        ));

        // The platform deletes it, and writes it as a new one
        $handler->delete($file);
        self::assertFalse($handler->exists($file));
        $handler->create($this->getClusterFile($file, 3));
        self::assertEquals(3, $handler->load($file)->size);
        self::assertEquals(3, $this->connection->fetchOne(
            'SELECT size FROM ezdfsfile WHERE name_hash = ? AND expired = 0',
            [$hash]
        ));

        $handler->delete($file);
        self::assertEquals(0, $this->connection->fetchOne('SELECT COUNT(*) FROM ezdfsfile'));
    }

    #[Depends('testApplyAddsWhatIsMissingAndKeepsEveryRow')]
    public function testTheClusterTableHasNumbersForDefaults(): void
    {
        $table = $this->connection->createSchemaManager()->introspectTableByUnquotedName('ibexa_dfs_file');

        self::assertSame('0', $table->getColumn('expired')->getDefault());
        self::assertSame('0', $table->getColumn('status')->getDefault());
    }

    #[Depends('testApplyAddsWhatIsMissingAndKeepsEveryRow')]
    public function testMigrationsRunAfterwards(): void
    {
        $tester = $this->executeCommand('ibexa:doctrine:migrations:migrate', []);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());

        $tester = $this->executeCommand('exponential:database:adopt', []);
        self::assertStringContainsString('Nothing to do', $tester->getDisplay());
    }

    #[Depends('testApplyAddsWhatIsMissingAndKeepsEveryRow')]
    public function testLoadsAllContent(): void
    {
        $repository = $this->getRepository();
        $contentIds = $this->connection->fetchFirstColumn('SELECT id FROM ezcontentobject WHERE status = 1');
        self::assertNotEmpty($contentIds);

        foreach ($contentIds as $contentId) {
            $content = $repository->getContentService()->loadContent((int)$contentId);
            self::assertSame(
                (string)$this->connection->fetchOne('SELECT name FROM ezcontentobject WHERE id = ?', [$contentId]),
                (string)$content->getName()
            );
        }
        self::assertSame(self::ADMIN_ID, $repository->getUserService()->loadUserByLogin('admin')->id);
    }

    #[Depends('testApplyAddsWhatIsMissingAndKeepsEveryRow')]
    public function testPublishedContentIsWhereExponentialReadsIt(): int
    {
        $contentId = $this->createFolder('Platform folder');

        self::assertSame(
            ['name' => 'Platform folder', 'current_version' => 1, 'status' => 1],
            $this->normalize($this->connection->fetchAssociative(
                'SELECT name, current_version, status FROM ezcontentobject WHERE id = ?',
                [$contentId]
            ))
        );
        self::assertSame('Platform folder', $this->connection->fetchOne(
            'SELECT a.data_text FROM ezcontentobject_attribute a'
            . ' INNER JOIN ezcontentclass_attribute c ON c.id = a.contentclassattribute_id AND c.version = 0'
            . " WHERE a.contentobject_id = ? AND a.version = 1 AND c.identifier = 'name'",
            [$contentId]
        ));

        return $contentId;
    }

    #[Depends('testPublishedContentIsWhereExponentialReadsIt')]
    public function testEditInExponentialIsVisible(int $contentId): void
    {
        self::assertSame('Platform folder', $this->loadName($contentId));

        $this->connection->executeStatement(
            "UPDATE ezcontentobject SET name = 'Exponential folder' WHERE id = ?",
            [$contentId]
        );
        $this->connection->executeStatement(
            "UPDATE ezcontentobject_name SET name = 'Exponential folder' WHERE contentobject_id = ?",
            [$contentId]
        );
        $this->connection->executeStatement(
            "UPDATE ezcontentobject_attribute SET data_text = 'Exponential folder'"
            . " WHERE contentobject_id = ? AND data_text = 'Platform folder'",
            [$contentId]
        );

        self::assertSame('Exponential folder', $this->loadName($contentId));
    }

    #[Depends('testPublishedContentIsWhereExponentialReadsIt')]
    public function testEditKeepsTheDataOfUnknownFieldTypes(): void
    {
        $query = 'SELECT a.contentclassattribute_id, a.data_text, a.data_int, a.sort_key_string'
            . ' FROM ezcontentobject_attribute a INNER JOIN ezcontentobject c ON c.id = a.contentobject_id'
            . " WHERE a.version = c.current_version AND a.data_type_string = 'ezinisetting' AND c.id = ?"
            . ' ORDER BY a.contentclassattribute_id';
        $contentId = (int)$this->connection->fetchOne(
            'SELECT a.contentobject_id FROM ezcontentobject_attribute a'
            . ' INNER JOIN ezcontentobject c ON c.id = a.contentobject_id AND c.current_version = a.version'
            . " WHERE a.data_type_string = 'ezinisetting' ORDER BY a.contentobject_id"
        );
        $stored = $this->connection->fetchAllAssociative($query, [$contentId]);
        self::assertNotEmpty($stored);

        $contentService = $this->getRepository()->getContentService();
        $versionNo = $contentService->loadContentInfo($contentId)->currentVersionNo;
        $draft = $contentService->createContentDraft($contentService->loadContentInfo($contentId));
        // An edit form sends every field, changed or not
        $update = $contentService->newContentUpdateStruct();
        foreach ($draft->getFields() as $field) {
            $update->setField($field->fieldDefIdentifier, $field->value, $field->languageCode);
        }
        $contentService->updateContent($draft->getVersionInfo(), $update);
        $contentService->publishVersion($draft->getVersionInfo());

        self::assertGreaterThan($versionNo, $contentService->loadContentInfo($contentId)->currentVersionNo);
        self::assertSame($stored, $this->connection->fetchAllAssociative($query, [$contentId]));

        // The stored data can be confidential
        $content = $contentService->loadContent($contentId);
        $renderer = self::getContainer()->get('ibexa.templating.field_block_renderer');
        self::assertInstanceOf(FieldBlockRendererInterface::class, $renderer);
        $rendered = 0;
        foreach ($content->getFields() as $field) {
            if ($field->fieldTypeIdentifier === 'ezinisetting') {
                self::assertSame('', $renderer->renderContentFieldView($field, 'ezinisetting'));
                ++$rendered;
            }
        }
        self::assertGreaterThan(0, $rendered);
    }

    #[Depends('testApplyAddsWhatIsMissingAndKeepsEveryRow')]
    public function testNewVersionKeepsTheOriginalNameOfAnImage(): void
    {
        $repository = $this->getRepository();
        $contentTypeService = $repository->getContentTypeService();
        $typeCreate = $contentTypeService->newContentTypeCreateStruct('uploaded_image');
        $typeCreate->mainLanguageCode = 'eng-US';
        $typeCreate->names = ['eng-US' => 'Uploaded image'];
        $typeCreate->addFieldDefinition($contentTypeService->newFieldDefinitionCreateStruct('image', 'ibexa_image'));
        $contentTypeService->publishContentTypeDraft($contentTypeService->createContentType(
            $typeCreate,
            [$contentTypeService->loadContentTypeGroupByIdentifier('Content')]
        ));

        $contentService = $repository->getContentService();
        $create = $contentService->newContentCreateStruct(
            $contentTypeService->loadContentTypeByIdentifier('uploaded_image'),
            'eng-US'
        );
        $create->setField('image', self::IMAGE_FILE);
        $content = $contentService->publishVersion($contentService->createContent(
            $create,
            [$repository->getLocationService()->newLocationCreateStruct(self::USERS_ROOT_LOCATION_ID)]
        )->getVersionInfo());

        // Exponential names the file after the content item and keeps the name of the upload
        $xml = $this->fetchImageXml($content->id, 1);
        $this->connection->update(
            'ezcontentobject_attribute',
            ['data_text' => preg_replace('/original_filename="[^"]*"/', 'original_filename="Holiday &amp; sun.jpg"', $xml)],
            ['contentobject_id' => $content->id, 'version' => 1]
        );

        $contentInfo = $contentService->loadContentInfo($content->id);
        $contentService->publishVersion($contentService->createContentDraft($contentInfo)->getVersionInfo());
        self::assertStringContainsString(
            'original_filename="Holiday &amp; sun.jpg"',
            $this->fetchImageXml($content->id, 2)
        );

        $draft = $contentService->createContentDraft($contentInfo);
        $update = $contentService->newContentUpdateStruct();
        $update->setField('image', $draft->getFieldValue('image'));
        $contentService->publishVersion(
            $contentService->updateContent($draft->getVersionInfo(), $update)->getVersionInfo()
        );
        self::assertStringContainsString(
            'original_filename="Holiday &amp; sun.jpg"',
            $this->fetchImageXml($content->id, 3)
        );

        // Another file has its own name
        $draft = $contentService->createContentDraft($contentInfo);
        $update = $contentService->newContentUpdateStruct();
        $update->setField('image', self::OTHER_IMAGE_FILE);
        $contentService->publishVersion(
            $contentService->updateContent($draft->getVersionInfo(), $update)->getVersionInfo()
        );
        self::assertStringNotContainsString('Holiday', $this->fetchImageXml($content->id, 4));
    }

    /**
     * The newsletter list of Exponential has a row per field and version in its own table.
     */
    #[Depends('testApplyAddsWhatIsMissingAndKeepsEveryRow')]
    public function testNewVersionKeepsTheRowsOfDataTypesWithTheirOwnTable(): void
    {
        $repository = $this->getRepository();
        $contentTypeService = $repository->getContentTypeService();
        $typeCreate = $contentTypeService->newContentTypeCreateStruct('newsletter_list');
        $typeCreate->mainLanguageCode = 'eng-US';
        $typeCreate->names = ['eng-US' => 'Newsletter list'];
        $typeCreate->addFieldDefinition($contentTypeService->newFieldDefinitionCreateStruct('list', 'cjwnewsletterlist'));
        $contentTypeService->publishContentTypeDraft($contentTypeService->createContentType(
            $typeCreate,
            [$contentTypeService->loadContentTypeGroupByIdentifier('Content')]
        ));

        $contentService = $repository->getContentService();
        $create = $contentService->newContentCreateStruct(
            $contentTypeService->loadContentTypeByIdentifier('newsletter_list'),
            'eng-US'
        );
        $content = $contentService->publishVersion($contentService->createContent(
            $create,
            [$repository->getLocationService()->newLocationCreateStruct(self::USERS_ROOT_LOCATION_ID)]
        )->getVersionInfo());
        $field = $content->getField('list');
        self::assertNotNull($field);

        // Without the table, the extension is not installed
        $contentService->publishVersion($contentService->createContentDraft($content->contentInfo)->getVersionInfo());

        $this->connection->executeStatement(
            'CREATE TABLE cjwnl_list (contentobject_attribute_id INTEGER NOT NULL,'
            . ' contentobject_attribute_version INTEGER NOT NULL, contentobject_id INTEGER NOT NULL,'
            . ' email_sender_name VARCHAR(255) NOT NULL, user_data_fields TEXT,'
            . ' PRIMARY KEY (contentobject_attribute_id, contentobject_attribute_version))'
        );
        foreach ([1 => 'First', 2 => 'Second'] as $version => $sender) {
            $this->connection->insert('cjwnl_list', [
                'contentobject_attribute_id' => $field->id,
                'contentobject_attribute_version' => $version,
                'contentobject_id' => $content->id,
                'email_sender_name' => $sender,
                'user_data_fields' => $version === 1 ? null : "it's",
            ]);
        }

        $first = [1, 'First', null];
        $second = [2, 'Second', "it's"];
        $contentInfo = $contentService->loadContentInfo($content->id);
        $draft = $contentService->createContentDraft($contentInfo);
        $update = $contentService->newContentUpdateStruct();
        $update->setField('list', $draft->getFieldValue('list'));
        $contentService->publishVersion(
            $contentService->updateContent($draft->getVersionInfo(), $update)->getVersionInfo()
        );
        self::assertSame([$first, $second, [3, 'Second', "it's"]], $this->fetchNewsletterLists($content->id));

        // From an older version
        $draft = $contentService->createContentDraft(
            $contentInfo,
            $contentService->loadVersionInfo($contentInfo, 1)
        );
        self::assertSame(
            [$first, $second, [3, 'Second', "it's"], [4, 'First', null]],
            $this->fetchNewsletterLists($content->id)
        );
        $contentService->deleteVersion($draft->getVersionInfo());
        self::assertSame([$first, $second, [3, 'Second', "it's"]], $this->fetchNewsletterLists($content->id));

        $copy = $contentService->copyContent(
            $contentInfo,
            $repository->getLocationService()->newLocationCreateStruct(self::USERS_ROOT_LOCATION_ID),
            $contentService->loadVersionInfo($contentInfo, 2)
        );
        self::assertSame([[2, 'Second', "it's"]], $this->fetchNewsletterLists($copy->id));
        self::assertCount(3, $this->fetchNewsletterLists($content->id));
    }

    #[Depends('testApplyAddsWhatIsMissingAndKeepsEveryRow')]
    public function testContentTypeEditKeepsTheDefinitionOfUnknownFieldTypes(): void
    {
        $query = 'SELECT a.* FROM ezcontentclass_attribute a INNER JOIN ezcontentclass c ON c.id = a.contentclass_id'
            . " WHERE a.version = 0 AND c.version = 0 AND a.data_type_string = 'ezinisetting' ORDER BY a.id";
        $stored = $this->connection->fetchAllAssociative($query);
        self::assertNotEmpty($stored);

        $contentTypeService = $this->getRepository()->getContentTypeService();
        $contentType = $contentTypeService->loadContentType((int)$stored[0]['contentclass_id']);
        $draft = $contentTypeService->createContentTypeDraft($contentType);
        $fieldDefinition = $draft->getFieldDefinitions()->filter(
            static function (FieldDefinition $fieldDefinition): bool {
                return $fieldDefinition->fieldTypeIdentifier === 'ezinisetting';
            }
        )->first();
        $contentTypeService->updateFieldDefinition(
            $draft,
            $fieldDefinition,
            $contentTypeService->newFieldDefinitionUpdateStruct()
        );
        $contentTypeService->publishContentTypeDraft($draft);

        $columns = array_flip(['id', 'data_text1', 'data_text2', 'data_text3', 'data_text4', 'data_int1', 'data_int2']);
        $select = static function (array $rows) use ($columns): array {
            return array_map(static function (array $row) use ($columns): array {
                return array_intersect_key($row, $columns);
            }, $rows);
        };
        self::assertEquals($select($stored), $select($this->connection->fetchAllAssociative($query)));
    }

    /**
     * Exponential's statements name their columns, so the new ones get their defaults.
     */
    #[Depends('testApplyAddsWhatIsMissingAndKeepsEveryRow')]
    public function testWordsIndexedByExponentialAreFound(): void
    {
        $contentId = $this->createFolder('Plain');
        $this->connection->insert('ezsearch_word', ['word' => 'zymurgy', 'object_count' => 1]);
        $wordId = (int)$this->connection->fetchOne("SELECT id FROM ezsearch_word WHERE word = 'zymurgy'");
        $folder = $this->getRepository()->getContentService()->loadContentInfo($contentId);
        $this->connection->insert('ezsearch_object_word_link', [
            'contentobject_id' => $contentId,
            'word_id' => $wordId,
            'contentclass_id' => $folder->contentTypeId,
            'section_id' => $folder->sectionId,
            'published' => time(),
        ]);

        $query = new Query(['query' => new FullText('zymurgy')]);
        $result = $this->getRepository()->getSearchService()->findContent($query, ['languages' => ['eng-US']]);

        self::assertCount(1, $result->searchHits);
        $found = $result->searchHits[0]->valueObject;
        self::assertInstanceOf(Content::class, $found);
        self::assertSame($contentId, $found->id);
    }

    #[Depends('testApplyAddsWhatIsMissingAndKeepsEveryRow')]
    public function testKeywordsLinkedByExponentialAreRead(): void
    {
        $repository = $this->getRepository();
        $contentTypeService = $repository->getContentTypeService();
        $typeCreate = $contentTypeService->newContentTypeCreateStruct('tagged');
        $typeCreate->mainLanguageCode = 'eng-US';
        $typeCreate->names = ['eng-US' => 'Tagged'];
        $typeCreate->addFieldDefinition($contentTypeService->newFieldDefinitionCreateStruct('tags', 'ibexa_keyword'));
        $contentTypeService->publishContentTypeDraft($contentTypeService->createContentType(
            $typeCreate,
            [$contentTypeService->loadContentTypeGroupByIdentifier('Content')]
        ));

        $contentService = $repository->getContentService();
        $create = $contentService->newContentCreateStruct($contentTypeService->loadContentTypeByIdentifier('tagged'), 'eng-US');
        $create->setField('tags', new KeywordValue(['platform']));
        $content = $contentService->publishVersion($contentService->createContent(
            $create,
            [$repository->getLocationService()->newLocationCreateStruct(self::USERS_ROOT_LOCATION_ID)]
        )->getVersionInfo());
        $field = $content->getField('tags');
        self::assertNotNull($field);
        $fieldId = $field->id;

        // Exponential replaces all links of the field and writes no version
        $this->connection->delete('ezkeyword_attribute_link', ['objectattribute_id' => $fieldId]);
        $this->connection->insert('ezkeyword', ['keyword' => 'exponential', 'class_id' => $content->contentInfo->contentTypeId]);
        $this->connection->insert('ezkeyword_attribute_link', [
            'keyword_id' => (int)$this->connection->fetchOne("SELECT id FROM ezkeyword WHERE keyword = 'exponential'"),
            'objectattribute_id' => $fieldId,
        ]);

        $value = $contentService->loadContent($content->id)->getFieldValue('tags');
        self::assertInstanceOf(KeywordValue::class, $value);
        self::assertSame(['exponential'], $value->values);
    }

    /**
     * In Exponential the start page can be another location than the content tree root.
     */
    #[Depends('testApplyAddsWhatIsMissingAndKeepsEveryRow')]
    public function testStartPageOfExponentialKeepsItsUrls(): void
    {
        $startPageId = $this->createFolder('Start page', self::ROOT_LOCATION_ID);
        $repository = $this->getRepository();
        $contentService = $repository->getContentService();
        $startPageLocation = $contentService->loadContentInfo($startPageId)->mainLocationId;
        self::assertNotNull($startPageLocation);
        $childId = $this->createFolder('Child', $startPageLocation);
        $this->connection->executeStatement(
            "UPDATE ezurlalias_ml SET action = ? WHERE action = 'eznode:2' AND text = ''",
            ['eznode:' . $startPageLocation]
        );

        // Publishing writes the URL aliases again
        foreach ([$startPageId, $contentService->loadContentInfo(1)->id] as $contentId) {
            $draft = $contentService->createContentDraft($contentService->loadContentInfo($contentId));
            $contentService->publishVersion($draft->getVersionInfo());
        }

        $locationService = $repository->getLocationService();
        $urlAliasService = $repository->getURLAliasService();
        $childLocationId = $contentService->loadContentInfo($childId)->mainLocationId;
        self::assertNotNull($childLocationId);
        self::assertSame(
            '/Start-page/Child',
            $urlAliasService->reverseLookup($locationService->loadLocation($childLocationId))->path
        );
        self::assertSame($childLocationId, $urlAliasService->lookup('/Start-page/Child')->destination);
        self::assertSame($startPageLocation, $urlAliasService->lookup('/')->destination);
    }

    #[Depends('testApplyAddsWhatIsMissingAndKeepsEveryRow')]
    public function testNodeAndSubtreeLimitationsGiveAccessToEither(): void
    {
        $contentIds = [
            'node' => $this->createFolder('Node'),
            'subtree' => $this->createFolder('Subtree'),
            'neither' => $this->createFolder('Neither'),
        ];
        $repository = $this->getRepository();
        $locations = [];
        foreach ($contentIds as $name => $contentId) {
            $locations[$name] = $repository->getLocationService()->loadLocation(
                (int)$repository->getContentService()->loadContentInfo($contentId)->mainLocationId
            );
        }

        $roleService = $repository->getRoleService();
        $policy = $roleService->newPolicyCreateStruct('content', 'read');
        $policy->addLimitation(new LocationLimitation(['limitationValues' => [$locations['node']->id]]));
        $policy->addLimitation(new SubtreeLimitation(['limitationValues' => [$locations['subtree']->pathString]]));
        $roleCreate = $roleService->newRoleCreateStruct('either');
        $roleCreate->addPolicy($policy);
        $roleDraft = $roleService->createRole($roleCreate);
        $roleService->publishRoleDraft($roleDraft);
        $anonymous = $repository->getUserService()->loadUser(self::ANONYMOUS_ID);
        $roleService->assignRoleToUser($roleService->loadRoleByIdentifier('either'), $anonymous);

        $permissionResolver = $repository->getPermissionResolver();
        $contentInfo = array_map(static function (Location $location): ContentInfo {
            return $location->getContentInfo();
        }, $locations);
        $permissionResolver->setCurrentUserReference($anonymous);
        // The Users section keeps the other policies of the anonymous user out
        self::assertSame(
            ['node' => true, 'subtree' => true, 'neither' => false],
            array_map(static function (ContentInfo $info) use ($permissionResolver): bool {
                return $permissionResolver->canUser('content', 'read', $info);
            }, $contentInfo)
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    private function executeCommand(
        string $name,
        array $input
    ): CommandTester {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find($name));
        $tester->execute($input, ['interactive' => false]);

        return $tester;
    }

    private function getRepository(): Repository
    {
        $repository = self::getContainer()->get('ibexa.api.repository');
        self::assertInstanceOf(Repository::class, $repository);
        $repository->getPermissionResolver()->setCurrentUserReference(
            $repository->getUserService()->loadUser(self::ADMIN_ID)
        );

        return $repository;
    }

    private static function getConnection(): Connection
    {
        $connection = self::getContainer()->get('ibexa.persistence.connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private function createFolder(
        string $name,
        int $parentLocationId = self::USERS_ROOT_LOCATION_ID
    ): int {
        $repository = $this->getRepository();
        $contentService = $repository->getContentService();
        $create = $contentService->newContentCreateStruct(
            $repository->getContentTypeService()->loadContentTypeByIdentifier(self::FOLDER_TYPE),
            'eng-US'
        );
        $create->setField('name', $name);
        $draft = $contentService->createContent(
            $create,
            [$repository->getLocationService()->newLocationCreateStruct($parentLocationId)]
        );

        return $contentService->publishVersion($draft->getVersionInfo())->id;
    }

    private function loadName(int $contentId): string
    {
        // A new kernel, as a new request has
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->connection = self::getConnection();

        return (string)$this->getRepository()->getContentService()->loadContent($contentId)->getFieldValue('name');
    }

    private function getClusterFile(
        string $id,
        int $size
    ): BinaryFileCreateStruct {
        $file = new BinaryFileCreateStruct();
        $file->id = $id;
        $file->mimeType = 'image/png';
        $file->size = $size;
        $file->mtime = new DateTime('@1307155200');

        return $file;
    }

    /**
     * @param non-empty-string $table
     */
    private function hasColumn(
        string $table,
        string $column
    ): bool {
        return $this->connection->createSchemaManager()->introspectTableByUnquotedName($table)->hasColumn($column);
    }

    private function fetchImageXml(
        int $contentId,
        int $versionNo
    ): string {
        return (string)$this->connection->fetchOne(
            'SELECT data_text FROM ezcontentobject_attribute WHERE contentobject_id = ? AND version = ?',
            [$contentId, $versionNo]
        );
    }

    /**
     * @return array<int, array{int, string, string|null}> version, sender and data fields
     */
    private function fetchNewsletterLists(int $contentId): array
    {
        $rows = $this->connection->fetchAllNumeric(
            'SELECT contentobject_attribute_version, email_sender_name, user_data_fields FROM cjwnl_list'
            . ' WHERE contentobject_id = ? ORDER BY contentobject_attribute_version',
            [$contentId]
        );

        return array_map(static function (array $row): array {
            return [(int)$row[0], (string)$row[1], $row[2] === null ? null : (string)$row[2]];
        }, $rows);
    }

    private function getTextColumn(): Column
    {
        foreach ($this->connection->createSchemaManager()->introspectTable('ezcontentclass_attribute')->getColumns() as $column) {
            if (strtolower($column->getObjectName()->getIdentifier()->getValue()) === 'data_text1') {
                return $column;
            }
        }
        self::fail('The column is missing');
    }

    /**
     * @param array<string, mixed>|false $row
     *
     * @return array<string, mixed>
     */
    private function normalize($row): array
    {
        self::assertIsArray($row);
        $row['current_version'] = (int)$row['current_version'];
        $row['status'] = (int)$row['status'];

        return $row;
    }
}
