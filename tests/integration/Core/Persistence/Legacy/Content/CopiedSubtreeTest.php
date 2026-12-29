<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Persistence\Legacy\Content;

use Ibexa\Contracts\Core\Persistence\Content;
use Ibexa\Contracts\Core\Persistence\Content\MetadataUpdateStruct;
use Ibexa\Contracts\Core\Persistence\Content\UpdateStruct;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\Content as APIContent;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Handler as ContentHandler;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Handler as LocationHandler;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\Tests\Integration\Core\Repository\BaseTestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * A subtree is copied without reading each copy again to publish it. What is stored must be the same as with publish().
 */
final class CopiedSubtreeTest extends BaseTestCase
{
    private const int CONTENT_ITEMS = 9;
    private const int LOCATIONS = 11;

    private const array CONTENT_ID_COLUMNS = ['contentobject_id', 'from_contentobject_id', 'to_contentobject_id'];
    private const array NODE_ID_COLUMNS = ['node_id', 'main_node_id', 'parent_node_id', 'parent_node', 'from_node_id'];
    private const array TIME_COLUMNS = ['created', 'modified', 'published', 'modified_subnode'];
    private const array UNIQUE_COLUMNS = ['remote_id', 'parent_remote_id'];

    private int $start;

    private int $newOwnerId;

    private int $sourceLocationId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->start = time();
        $this->newOwnerId = $this->createUser('new_owner', 'New', 'Owner')->id;
        $this->sourceLocationId = $this->createSubtree();
    }

    public function testStoredRowsAreTheSameAsWithPublish(): void
    {
        $contentHandler = $this->getContentHandler();
        $oldWay = new class(...$this->getConstructorArguments($contentHandler)) extends ContentHandler {
            public int $published = 0;

            public function readAhead(array $versionNumbers): void
            {
                // reads each original when it is copied
            }

            public function publish(
                $contentId,
                $versionNo,
                MetadataUpdateStruct $metaDataUpdateStruct
            ): Content {
                ++$this->published;

                return parent::publish($contentId, $versionNo, $metaDataUpdateStruct);
            }
        };

        $expected = $this->copySubtree($oldWay);
        self::assertSame(self::CONTENT_ITEMS, $oldWay->published, 'An extending class publishes each copy itself');

        $actual = $this->copySubtree(new ContentHandler(...$this->getConstructorArguments($contentHandler)));

        self::assertCount(self::LOCATIONS, $expected[LocationGateway::CONTENT_TREE_TABLE]);
        self::assertCount(self::CONTENT_ITEMS, $expected[ContentGateway::CONTENT_ITEM_TABLE]);
        self::assertCount(2, $expected[ContentGateway::CONTENT_RELATION_TABLE]);
        self::assertSame($expected, $actual);
    }

    public function testVersionInfoOfACopyIsTheStoredOne(): void
    {
        $contentHandler = $this->getContentHandler();
        $versions = [];
        foreach ($this->getStoredRows()->find(LocationGateway::CONTENT_TREE_TABLE) as $row) {
            if (str_contains($row['path_string'], "/{$this->sourceLocationId}/")) {
                $versions[$row['contentobject_id']] = $row;
            }
        }
        self::assertCount(self::CONTENT_ITEMS, $versions);

        $gateway = $this->getContentGateway();
        $withoutFieldInInitialLanguage = 0;
        foreach ($versions as $version) {
            $contentId = (int)$version['contentobject_id'];
            $versionNo = (int)$version['contentobject_version'];
            $copied = $contentHandler->copy($contentId, $versionNo, $this->newOwnerId)->versionInfo;
            $stored = $contentHandler->loadVersionInfo(
                $copied->contentInfo->id,
                $copied->contentInfo->currentVersionNo
            );
            self::assertSame($this->getValuesForPublishing($stored), $this->getValuesForPublishing($copied));

            $languageCodes = array_column($gateway->load($contentId, $versionNo), 'content_field_language_code');
            if (!in_array($stored->initialLanguageCode, $languageCodes, true)) {
                ++$withoutFieldInInitialLanguage;
            }
        }
        self::assertSame(1, $withoutFieldInInitialLanguage);
    }

    public function testHandlerOfTheContainerPublishesWithoutReadingAgain(): void
    {
        $contentHandler = $this->getContentHandler();
        $contentHandler->loadContentInfo($this->newOwnerId);

        self::assertSame(ContentHandler::class, $contentHandler::class);
    }

    /**
     * What publish() and updateContent() take from the version.
     *
     * @return array<string, mixed>
     */
    private function getValuesForPublishing(VersionInfo $versionInfo): array
    {
        $names = $versionInfo->names;
        ksort($names);
        $languageCodes = $versionInfo->languageCodes;
        sort($languageCodes);

        return [
            'id' => $versionInfo->contentInfo->id,
            'version' => $versionInfo->versionNo,
            'current version' => $versionInfo->contentInfo->currentVersionNo,
            'names' => $names,
            'initial language' => $versionInfo->initialLanguageCode,
            'main language' => $versionInfo->contentInfo->mainLanguageCode,
            'languages' => $languageCodes,
            'always available' => $versionInfo->contentInfo->alwaysAvailable,
        ];
    }

    /**
     * Folders in several languages, with two locations (the main one is the upper or the lower), hidden in both ways,
     * with relations, with version 2 published while version 3 is a draft, and with no field in the initial language.
     */
    private function createSubtree(): int
    {
        $contentService = $this->getRepository()->getContentService();
        $locationService = $this->getRepository()->getLocationService();

        $outside = $this->createFolder(['eng-GB' => 'Outside'], 2);
        $root = $this->createFolder(['eng-GB' => 'Source', 'ger-DE' => 'Quelle'], 2);
        $rootId = $this->getMainLocationId($root);

        $draft = $contentService->createContentDraft(
            $this->createFolder(['eng-US' => 'First', 'ger-DE' => 'Erste'], $rootId)->contentInfo
        );
        $update = $contentService->newContentUpdateStruct();
        $update->setField('name', 'Second', 'eng-US');
        $second = $contentService->publishVersion(
            $contentService->updateContent($draft->versionInfo, $update)->versionInfo
        );
        $contentService->createContentDraft($second->contentInfo);
        $secondId = $this->getMainLocationId($second);

        $upperMain = $this->createFolder(['eng-GB' => 'Upper main'], $rootId);
        $locationService->createLocation(
            $upperMain->contentInfo,
            $locationService->newLocationCreateStruct($secondId)
        );
        $lowerMain = $this->createFolder(['ger-DE' => 'Lower main'], $secondId, null, false);
        $locationService->createLocation(
            $lowerMain->contentInfo,
            $locationService->newLocationCreateStruct($rootId)
        );

        $hiddenLocation = $this->createFolder(['eng-GB' => 'Hidden location'], $rootId);
        $hiddenLocationId = $this->getMainLocationId($hiddenLocation);
        $this->createFolder(['eng-GB' => 'Below the hidden location'], $hiddenLocationId, null, false);
        $locationService->hideLocation($locationService->loadLocation($hiddenLocationId));
        $contentService->hideContent($this->createFolder(['eng-GB' => 'Hidden content'], $rootId)->contentInfo);

        $draft = $contentService->createContentDraft(
            $this->createFolder(['eng-GB' => 'With relations'], $secondId)->contentInfo
        );
        $contentService->addRelation($draft->versionInfo, $outside->contentInfo);
        $contentService->addRelation($draft->versionInfo, $upperMain->contentInfo);
        $contentService->publishVersion($draft->versionInfo);

        $this->setInitialLanguageWithoutField($this->createContentWithOnlyText($rootId));

        return $rootId;
    }

    /**
     * A folder has keywords, and the first load of an item stores a missing field with external data. This item stays
     * without a field in its initial language.
     */
    private function createContentWithOnlyText(int $parentLocationId): APIContent
    {
        $contentService = $this->getRepository()->getContentService();
        $struct = $contentService->newContentCreateStruct(
            $this->createSimpleContentType('only_text', 'ger-DE', ['title' => 'ibexa_string']),
            'ger-DE'
        );
        $struct->setField('title', 'Only German');

        return $contentService->publishVersion($contentService->createContent(
            $struct,
            [$this->getRepository()->getLocationService()->newLocationCreateStruct($parentLocationId)]
        )->versionInfo);
    }

    /**
     * Only the version is changed: the content handler would write empty fields with it.
     */
    private function setInitialLanguageWithoutField(APIContent $content): void
    {
        $this->getContentGateway()->updateVersion($content->id, $content->versionInfo->versionNo, new UpdateStruct([
            'creatorId' => $content->contentInfo->ownerId,
            'modificationDate' => time(),
            'initialLanguageId' => $this->getRepository()
                ->getContentLanguageService()
                ->loadLanguage('eng-US')
                ->id,
        ]));
    }

    private function getMainLocationId(APIContent $content): int
    {
        return (int)$this->getRepository()
            ->getContentService()
            ->loadContentInfo($content->id)
            ->getMainLocationId();
    }

    /**
     * Copies the subtree to a new folder.
     *
     * @return array<string, list<string>> the rows this has added or changed, by table and without ids and times
     */
    private function copySubtree(ContentHandler $contentHandler): array
    {
        $service = $this->getSetupFactory()->getServiceContainer()->get(LocationHandler::class);
        self::assertInstanceOf(LocationHandler::class, $service);
        $arguments = $this->getConstructorArguments($service);
        $arguments['contentHandler'] = $contentHandler;
        $locationHandler = new LocationHandler(...$arguments);

        $targetId = $this->getMainLocationId($this->createFolder(['eng-GB' => 'Target'], 2));
        $before = $this->readTables();
        $locationHandler->copySubtree($this->sourceLocationId, $targetId, $this->newOwnerId);

        $after = $this->readTables();
        $changed = [];
        foreach ($after as $table => $rows) {
            $known = array_flip(array_map('serialize', $before[$table]));
            $rows = array_filter($rows, static fn (array $row): bool => !isset($known[serialize($row)]));
            if ($rows !== []) {
                $changed[$table] = array_values($rows);
            }
        }

        $targetPath = array_column(
            $after[LocationGateway::CONTENT_TREE_TABLE],
            'path_identification_string',
            'node_id'
        )[$targetId];

        return $this->withoutIds($changed, $targetId, (string)$targetPath);
    }

    /**
     * @return array<string, list<array<string, string|null>>> with "now" for each time since the test began
     */
    private function readTables(): array
    {
        $connection = $this->getRawDatabaseConnection();
        $names = MongoDbDriver::getUrl($connection) === null
            ? $connection->createSchemaManager()->listTableNames()
            : array_keys((new ExponentialNames())->getTables());
        $tables = [];
        foreach ($names as $table) {
            $tables[$table] = [];
            foreach ($this->getStoredRows()->find($table) as $row) {
                foreach ($row as $column => $value) {
                    $row[$column] = match (true) {
                        $value === null => null,
                        is_resource($value) => (string)stream_get_contents($value),
                        is_bool($value) => $value ? '1' : '0',
                        in_array($column, self::TIME_COLUMNS, true) && (int)$value >= $this->start => 'now',
                        default => (string)$value,
                    };
                }
                $tables[$table][] = $row;
            }
        }

        return $tables;
    }

    /**
     * Replaces each new id by its place among the new ones of its kind. Ids of what was there before stay.
     *
     * @param array<string, list<array<string, string|null>>> $tables
     *
     * @return array<string, list<string>>
     */
    private function withoutIds(
        array $tables,
        int $targetId,
        string $targetPath
    ): array {
        $contentIds = $this->getPlaces($tables[ContentGateway::CONTENT_ITEM_TABLE], 'id', 'content');
        $nodeIds = $this->getPlaces($tables[LocationGateway::CONTENT_TREE_TABLE], 'node_id', 'location');
        $nodeIds[$targetId] = 'target';

        $result = [];
        foreach ($tables as $table => $rows) {
            $ids = $table === ContentGateway::CONTENT_ITEM_TABLE
                ? $contentIds
                : $this->getPlaces($rows, 'id', 'row');
            foreach ($rows as $row) {
                foreach ($row as $column => $value) {
                    if ($value === null) {
                        continue;
                    }
                    $row[$column] = match (true) {
                        $column === 'id' => $ids[$value],
                        in_array($column, self::CONTENT_ID_COLUMNS, true) => $contentIds[$value] ?? $value,
                        in_array($column, self::NODE_ID_COLUMNS, true) => $nodeIds[$value] ?? $value,
                        in_array($column, self::UNIQUE_COLUMNS, true) => $value === '' ? '' : 'unique',
                        $column === 'path_string' => implode('/', array_map(
                            static fn (string $id): string => $nodeIds[$id] ?? $id,
                            explode('/', $value)
                        )),
                        $column === 'path_identification_string' && $targetPath !== '' => str_replace(
                            $targetPath,
                            'target',
                            $value
                        ),
                        default => $value,
                    };
                }
                ksort($row);
                $result[$table][] = json_encode($row, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            }
            sort($result[$table]);
        }
        ksort($result);

        return $result;
    }

    /**
     * @param list<array<string, string|null>> $rows
     *
     * @return array<int|string, string>
     */
    private function getPlaces(
        array $rows,
        string $column,
        string $name
    ): array {
        $ids = array_unique(array_filter(array_column($rows, $column), 'is_string'));
        sort($ids, SORT_NUMERIC);
        $places = [];
        foreach ($ids as $place => $id) {
            $places[$id] = $name . ' ' . $place;
        }

        return $places;
    }

    private function getContentGateway(): ContentGateway
    {
        $gateway = $this->getConstructorArguments($this->getContentHandler())['contentGateway'];
        self::assertInstanceOf(ContentGateway::class, $gateway);

        return $gateway;
    }

    private function getContentHandler(): ContentHandler
    {
        $contentHandler = $this->getSetupFactory()->getServiceContainer()->get(ContentHandler::class);
        self::assertInstanceOf(ContentHandler::class, $contentHandler);

        return $contentHandler;
    }

    /**
     * @return array<string, mixed> what the handler was created with, by the name of the argument
     */
    private function getConstructorArguments(ContentHandler | LocationHandler $handler): array
    {
        $class = $handler instanceof ContentHandler ? ContentHandler::class : LocationHandler::class;
        $arguments = [];
        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $arguments[$parameter->getName()] = (new ReflectionProperty($class, $parameter->getName()))
                ->getValue($handler);
        }

        return $arguments;
    }
}
