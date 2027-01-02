<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use DateTime;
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
use Ibexa\Core\FieldType\Keyword\Value as KeywordValue;
use Ibexa\Core\IO\IOMetadataHandler\ClusterFactory;
use Ibexa\Core\MVC\Symfony\Templating\FieldBlockRendererInterface;
use Ibexa\Core\Persistence\Legacy\MongoDb\ConnectionProvider;
use PHPUnit\Framework\Attributes\Depends;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The platform and an Exponential 6 kernel use the content of one database, in SQL and in MongoDB. The tests build on each
 * other, in this order.
 *
 * Exponential itself only creates the database here. Its later writes are repeated as its kernel sends them, without the
 * columns the platform added.
 */
final class ContentOfExponentialTest extends KernelTestCase
{
    use StoredRowsTrait;

    private const int ADMIN_ID = 14;
    private const string FOLDER_TYPE = 'folder';
    private const int FOLDER_TYPE_ID = 1;
    private const int ANONYMOUS_ID = 10;
    private const int ROOT_LOCATION_ID = 2;
    private const int USERS_ROOT_LOCATION_ID = 5;
    private const string IMAGE_FILE = __DIR__ . '/../Core/Repository/FieldType/_fixtures/image.jpg';
    private const string OTHER_IMAGE_FILE = __DIR__ . '/../Core/Repository/FieldType/_fixtures/image.png';
    private const string CLUSTER_TABLE = 'ezdfsfile';
    private const string NEWSLETTER_TABLE = 'cjwnl_list';

    private ExponentialDatabase $database;

    public static function setUpBeforeClass(): void
    {
        $directory = (string)getenv('EXPONENTIAL_DIR');
        if ($directory === '') {
            self::markTestSkipped('Set EXPONENTIAL_DIR to a checkout of se7enxweb/exponential.');
        }

        self::bootKernel();
        $database = new ExponentialDatabase(self::getConnection(), $directory);
        $database->create();
        self::assertNotNull(self::$kernel);
        $database->adopt(self::$kernel);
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
        $this->database = new ExponentialDatabase(self::getConnection(), (string)getenv('EXPONENTIAL_DIR'));
    }

    /**
     * PostgreSQL refuses to compare a boolean with a number, and to store the one in a column for the other.
     */
    public function testBothUseTheClusterTable(): void
    {
        $file = 'images/a.png';
        $handler = (new ClusterFactory(new ConnectionProvider()))->create(self::getConnection());
        $this->writeClusterFileOfExponential($file);
        self::assertEquals(1, $handler->load($file)->size);

        // Exponential deletes it, and keeps the row
        $this->deleteClusterFileOfExponential($file);
        self::assertFalse($handler->exists($file));

        // The platform writes it again, over the row that is left
        $handler->create($this->getClusterFile($file, 2));
        self::assertEquals(2, $handler->load($file)->size);
        self::assertSame([2], $this->getSizesOfClusterFiles());

        // The platform deletes it, and writes it as a new one
        $handler->delete($file);
        self::assertFalse($handler->exists($file));
        $handler->create($this->getClusterFile($file, 3));
        self::assertEquals(3, $handler->load($file)->size);
        self::assertSame([3], $this->getSizesOfClusterFiles());

        $handler->delete($file);
        self::assertSame([], $this->getSizesOfClusterFiles());
    }

    public function testLoadsAllContent(): void
    {
        $repository = $this->getRepository();
        $rows = self::readRows('ibexa_content', ['status' => 1]);
        self::assertNotEmpty($rows);

        foreach ($rows as $row) {
            $content = $repository->getContentService()->loadContent((int)$row['id']);
            self::assertSame((string)$row['name'], (string)$content->getName());
        }
        self::assertSame(self::ADMIN_ID, $repository->getUserService()->loadUserByLogin('admin')->id);
    }

    public function testPublishedContentIsWhereExponentialReadsIt(): int
    {
        $contentId = $this->createFolder('Platform folder');

        self::assertEquals(
            [['name' => 'Platform folder', 'current_version' => 1, 'status' => 1]],
            self::readRows('ibexa_content', ['id' => $contentId], ['name', 'current_version', 'status'])
        );
        $definitions = self::readRows(
            'ibexa_content_type_field_definition',
            ['content_type_id' => self::FOLDER_TYPE_ID, 'status' => 0, 'identifier' => 'name']
        );
        self::assertCount(1, $definitions);
        self::assertSame([['data_text' => 'Platform folder']], self::readRows(
            'ibexa_content_field',
            [
                'contentobject_id' => $contentId,
                'version' => 1,
                'content_type_field_definition_id' => (int)$definitions[0]['id'],
            ],
            ['data_text']
        ));

        return $contentId;
    }

    #[Depends('testPublishedContentIsWhereExponentialReadsIt')]
    public function testEditInExponentialIsVisible(int $contentId): void
    {
        self::assertSame('Platform folder', $this->loadName($contentId));

        $rows = self::getStoredRows();
        $rows->update('ibexa_content', ['id' => $contentId], ['name' => 'Exponential folder']);
        $rows->update('ibexa_content_name', ['contentobject_id' => $contentId], ['name' => 'Exponential folder']);
        $rows->update(
            'ibexa_content_field',
            ['contentobject_id' => $contentId, 'data_text' => 'Platform folder'],
            ['data_text' => 'Exponential folder']
        );

        self::assertSame('Exponential folder', $this->loadName($contentId));
    }

    #[Depends('testPublishedContentIsWhereExponentialReadsIt')]
    public function testEditKeepsTheDataOfUnknownFieldTypes(): void
    {
        $contentIds = array_map(
            intval(...),
            array_column(self::readRows('ibexa_content_field', ['data_type_string' => 'ezinisetting']), 'contentobject_id')
        );
        self::assertNotEmpty($contentIds);
        $contentId = min($contentIds);
        $stored = $this->getStoredSettings($contentId);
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
        self::assertSame($stored, $this->getStoredSettings($contentId));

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
        self::assertSame(1, self::getStoredRows()->update(
            'ibexa_content_field',
            ['contentobject_id' => $content->id, 'version' => 1],
            ['data_text' => preg_replace('/original_filename="[^"]*"/', 'original_filename="Holiday &amp; sun.jpg"', $xml)]
        ));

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

        $lists = [];
        foreach ([1 => 'First', 2 => 'Second'] as $version => $sender) {
            $lists[] = [
                'contentobject_attribute_id' => $field->id,
                'contentobject_attribute_version' => $version,
                'contentobject_id' => $content->id,
                'email_sender_name' => $sender,
                'user_data_fields' => $version === 1 ? null : "it's",
            ];
        }
        $this->createNewsletterLists($lists);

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

    public function testContentTypeEditKeepsTheDefinitionOfUnknownFieldTypes(): void
    {
        $criteria = ['status' => 0, 'data_type_string' => 'ezinisetting'];
        $stored = self::readRows('ibexa_content_type_field_definition', $criteria);
        self::assertNotEmpty($stored);

        $contentTypeService = $this->getRepository()->getContentTypeService();
        $contentType = $contentTypeService->loadContentType((int)$stored[0]['content_type_id']);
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

        $columns = ['id', 'data_text1', 'data_text2', 'data_text3', 'data_text4', 'data_int1', 'data_int2'];
        $select = static fn (array $row): array => array_intersect_key($row, array_flip($columns));
        $changed = array_column(self::readRows('ibexa_content_type_field_definition', $criteria), null, 'id');
        self::assertEquals(
            array_map($select, array_column($stored, null, 'id')),
            array_map($select, $changed)
        );
    }

    /**
     * Exponential's statements name their columns, so the new ones get their defaults.
     */
    public function testWordsIndexedByExponentialAreFound(): void
    {
        $contentId = $this->createFolder('Plain');
        self::getStoredRows()->insert('ibexa_search_word', ['word' => 'zymurgy', 'object_count' => 1]);
        $wordId = (int)self::readRows('ibexa_search_word', ['word' => 'zymurgy'])[0]['id'];
        $folder = $this->getRepository()->getContentService()->loadContentInfo($contentId);
        self::getStoredRows()->insert('ibexa_search_object_word_link', [
            'contentobject_id' => $contentId,
            'word_id' => $wordId,
            'content_type_id' => $folder->contentTypeId,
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
        $rows = self::getStoredRows();
        self::assertSame(1, $rows->delete('ibexa_keyword_field_link', ['objectattribute_id' => $fieldId]));
        $rows->insert('ibexa_keyword', ['keyword' => 'exponential', 'class_id' => $content->contentInfo->contentTypeId]);
        $rows->insert('ibexa_keyword_field_link', [
            'keyword_id' => (int)self::readRows('ibexa_keyword', ['keyword' => 'exponential'])[0]['id'],
            'objectattribute_id' => $fieldId,
        ]);

        $value = $contentService->loadContent($content->id)->getFieldValue('tags');
        self::assertInstanceOf(KeywordValue::class, $value);
        self::assertSame(['exponential'], $value->values);
    }

    /**
     * In Exponential the start page can be another location than the content tree root.
     */
    public function testStartPageOfExponentialKeepsItsUrls(): void
    {
        $startPageId = $this->createFolder('Start page', self::ROOT_LOCATION_ID);
        $repository = $this->getRepository();
        $contentService = $repository->getContentService();
        $startPageLocation = $contentService->loadContentInfo($startPageId)->mainLocationId;
        self::assertNotNull($startPageLocation);
        $childId = $this->createFolder('Child', $startPageLocation);
        self::assertSame(1, self::getStoredRows()->update(
            'ibexa_url_alias_ml',
            ['action' => 'eznode:' . self::ROOT_LOCATION_ID, 'text' => ''],
            ['action' => 'eznode:' . $startPageLocation]
        ));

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

    private function getRepository(): Repository
    {
        $repository = self::getContainer()->get('test.' . Repository::class);
        self::assertInstanceOf(Repository::class, $repository);
        $repository->getPermissionResolver()->setCurrentUserReference(
            $repository->getUserService()->loadUser(self::ADMIN_ID)
        );

        return $repository;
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

    private function fetchImageXml(
        int $contentId,
        int $versionNo
    ): string {
        $rows = self::readRows('ibexa_content_field', ['contentobject_id' => $contentId, 'version' => $versionNo]);
        self::assertCount(1, $rows);

        return (string)$rows[0]['data_text'];
    }

    /**
     * @param list<array<string, int|string|null>> $lists
     */
    private function createNewsletterLists(array $lists): void
    {
        $mongoDb = $this->database->getMongoDb();
        if ($mongoDb !== null) {
            $mongoDb->insertMany(self::NEWSLETTER_TABLE, $lists);

            return;
        }

        self::getConnection()->executeStatement(
            'CREATE TABLE ' . self::NEWSLETTER_TABLE . ' (contentobject_attribute_id INTEGER NOT NULL,'
            . ' contentobject_attribute_version INTEGER NOT NULL, contentobject_id INTEGER NOT NULL,'
            . ' email_sender_name VARCHAR(255) NOT NULL, user_data_fields TEXT,'
            . ' PRIMARY KEY (contentobject_attribute_id, contentobject_attribute_version))'
        );
        foreach ($lists as $list) {
            self::getConnection()->insert(self::NEWSLETTER_TABLE, $list);
        }
    }

    /**
     * @return list<array{int, string, string|null}> version, sender and data fields
     */
    private function fetchNewsletterLists(int $contentId): array
    {
        $mongoDb = $this->database->getMongoDb();
        $rows = $mongoDb !== null
            ? $mongoDb->find(self::NEWSLETTER_TABLE, ['contentobject_id' => $contentId])
            : self::getConnection()->fetchAllAssociative(
                'SELECT * FROM ' . self::NEWSLETTER_TABLE . ' WHERE contentobject_id = ?',
                [$contentId]
            );
        $lists = array_map(static fn (array $row): array => [
            (int)$row['contentobject_attribute_version'],
            (string)$row['email_sender_name'],
            $row['user_data_fields'] === null ? null : (string)$row['user_data_fields'],
        ], array_values($rows));
        sort($lists);

        return $lists;
    }

    /**
     * @return list<array<string, mixed>> what the fields of a type the platform does not know have in the current version
     */
    private function getStoredSettings(int $contentId): array
    {
        return self::readRows(
            'ibexa_content_field',
            [
                'contentobject_id' => $contentId,
                'version' => (int)self::readRows('ibexa_content', ['id' => $contentId])[0]['current_version'],
                'data_type_string' => 'ezinisetting',
            ],
            ['content_type_field_definition_id', 'data_text', 'data_int', 'sort_key_string']
        );
    }

    /**
     * An SQL statement of Exponential does not name every column. A document on MongoDB has no defaults.
     */
    private function writeClusterFileOfExponential(string $file): void
    {
        $row = [
            'name_hash' => md5($file),
            'name' => $file,
            'name_trunk' => $file,
            'datatype' => 'image/png',
            'scope' => 'image',
            'size' => 1,
            'mtime' => 1,
        ];
        $mongoDb = $this->database->getMongoDb();
        if ($mongoDb !== null) {
            $mongoDb->insert(self::CLUSTER_TABLE, ['_id' => md5($file), 'expired' => 0] + $row);

            return;
        }

        self::getConnection()->insert(self::CLUSTER_TABLE, $row);
        self::assertEquals(
            0,
            self::getConnection()->fetchOne('SELECT expired + status FROM ezdfsfile WHERE name_hash = ?', [md5($file)]),
            'The defaults should be numbers'
        );
    }

    /**
     * The file is marked and the row stays.
     */
    private function deleteClusterFileOfExponential(string $file): void
    {
        $mongoDb = $this->database->getMongoDb();
        if ($mongoDb !== null) {
            $mongoDb->update(self::CLUSTER_TABLE, ['_id' => md5($file)], ['$set' => ['expired' => 1, 'mtime' => -1]]);

            return;
        }

        self::getConnection()->executeStatement(
            'UPDATE ezdfsfile SET expired = 1, mtime = -mtime WHERE name_hash = ? AND expired = 0',
            [md5($file)]
        );
    }

    /**
     * @return list<int>
     */
    private function getSizesOfClusterFiles(): array
    {
        $mongoDb = $this->database->getMongoDb();
        $rows = $mongoDb !== null
            ? $mongoDb->find(self::CLUSTER_TABLE, [])
            : self::getConnection()->fetchAllAssociative('SELECT size, expired FROM ezdfsfile');
        self::assertSame([], array_filter($rows, static fn (array $row): bool => (int)$row['expired'] !== 0));

        return array_map(static fn (array $row): int => (int)$row['size'], array_values($rows));
    }
}
