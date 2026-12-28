<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Persistence\MongoDb;

use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\Tests\Core\Repository\Parallel\ParallelProcessList;
use Ibexa\Tests\Integration\Core\Repository\Parallel\BaseParallelTestCase;

/**
 * SQL lets the second of two programs wait. MongoDB refuses it at once, and still nobody may notice.
 */
final class ParallelChangesTest extends BaseParallelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (MongoDbDriver::getUrl($this->getRawDatabaseConnection()) === null) {
            self::markTestSkipped('The database is an SQL one');
        }
    }

    public function testDraftsCreatedAtTheSameTimeGetTheirOwnVersion(): void
    {
        $contentService = $this->getRepository()->getContentService();
        $contentInfo = $this->createFolder(['eng-GB' => 'Content'], 2)->contentInfo;

        $processList = new ParallelProcessList();
        for ($i = 0; $i < 4; ++$i) {
            $this->addParallelProcess($processList, static function () use ($contentInfo, $contentService): void {
                $contentService->createContentDraft($contentInfo);
            });
        }
        $this->runParallelProcesses($processList);

        $versions = [];
        foreach ($contentService->loadVersions($contentInfo) as $version) {
            $versions[] = $version->versionNo;
        }
        sort($versions);
        self::assertSame([1, 2, 3, 4, 5], $versions);
    }

    public function testContentsWithTheSameNameGetTheirOwnAddress(): void
    {
        $contentService = $this->getRepository()->getContentService();
        $locationService = $this->getRepository()->getLocationService();
        $folderType = $this->getRepository()->getContentTypeService()->loadContentTypeByIdentifier('folder');
        $parentId = (int)$this->createFolder(['eng-GB' => 'Parent'], 2)->contentInfo->getMainLocationId();
        $drafts = [];
        for ($i = 0; $i < 4; ++$i) {
            $folder = $contentService->newContentCreateStruct($folderType, 'eng-GB');
            $folder->setField('name', 'Same name');
            $drafts[] = $contentService->createContent(
                $folder,
                [$locationService->newLocationCreateStruct($parentId)]
            );
        }

        $processList = new ParallelProcessList();
        foreach ($drafts as $draft) {
            $this->addParallelProcess($processList, static function () use ($draft, $contentService): void {
                $contentService->publishVersion($draft->versionInfo);
            });
        }
        $this->runParallelProcesses($processList);

        $locations = $this->getStoredRows()->find('ibexa_content_tree', ['parent_node_id' => $parentId]);
        self::assertCount(4, $locations);
        $names = [];
        foreach ($locations as $location) {
            $addresses = $this->getStoredRows()->find(
                'ibexa_url_alias_ml',
                ['action' => 'eznode:' . $location['node_id']]
            );
            self::assertCount(1, $addresses);
            $names[] = $addresses[0]['text'];
        }
        sort($names);
        self::assertSame(['Same-name', 'Same-name2', 'Same-name3', 'Same-name4'], $names);
    }
}
