<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Persistence\MongoDb;

use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Contracts\Core\Repository\Exceptions\BadStateException;
use Ibexa\DoctrineSchema\Database\MongoDb\MongoDbDriver;
use Ibexa\DoctrineSchema\MongoDb\Connection;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\Tests\Core\Repository\Parallel\ParallelProcessList;
use Ibexa\Tests\Integration\Core\Repository\Parallel\BaseParallelTestCase;
use Throwable;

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

    /**
     * Another program holds the published version for a moment, so both publications start while it is still the current
     * one. As on SQL, the first one is stored and the second one is refused.
     */
    public function testOneOfTwoPublicationsAtTheSameTimeIsRefusedAndItsDraftStays(): void
    {
        $contentService = $this->getRepository()->getContentService();
        $contentInfo = $this->createFolder(['eng-GB' => 'Content'], 2)->contentInfo;
        $drafts = [
            $contentService->createContentDraft($contentInfo),
            $contentService->createContentDraft($contentInfo),
        ];

        $gates = [];
        $processList = new ParallelProcessList();
        foreach ($drafts as $draft) {
            $gates[] = $gate = [$this->createGate(), $this->createGate()];
            $this->addParallelProcess($processList, static function () use ($draft, $contentService, $gate): void {
                fread($gate[0][1], 1);
                $answer = 'published';
                try {
                    $contentService->publishVersion($draft->versionInfo);
                } catch (BadStateException) {
                    $answer = 'refused';
                } finally {
                    fwrite($gate[1][0], $answer);
                }
            });
        }

        $answers = [];
        $url = (string)MongoDbDriver::getUrl($this->getRawDatabaseConnection());
        $this->runParallelProcesses(
            $processList,
            static function () use ($url, $contentInfo, $gates, &$answers): void {
                $other = new Connection(ConnectionSettings::fromUrl($url));
                $other->beginTransaction();
                try {
                    $changed = $other->update(
                        'ezcontentobject_version',
                        ['contentobject_id' => $contentInfo->id, 'version' => 1],
                        ['$inc' => ['modified' => 1]]
                    );
                    self::assertSame(1, $changed);
                } finally {
                    foreach ($gates as $gate) {
                        fwrite($gate[0][0], '1');
                    }
                    usleep(500000);
                    $other->rollBack();
                }
                foreach ($gates as $gate) {
                    stream_set_timeout($gate[1][1], 30);
                    $answers[] = fread($gate[1][1], 20);
                }
            }
        );
        $published = array_search('published', $answers, true);
        sort($answers);
        self::assertSame(['published', 'refused'], $answers);

        $statuses = array_column(
            $this->getStoredRows()->find('ibexa_content_version', ['contentobject_id' => $contentInfo->id]),
            'status',
            'version'
        );
        self::assertSame(VersionInfo::STATUS_ARCHIVED, (int)$statuses[1]);
        self::assertSame(VersionInfo::STATUS_PUBLISHED, (int)$statuses[2 + (int)$published]);
        self::assertSame(VersionInfo::STATUS_DRAFT, (int)$statuses[3 - (int)$published]);
    }

    public function testUsersCreatedAtTheSameTimeAreAllStored(): void
    {
        $userService = $this->getRepository()->getUserService();
        $group = $userService->loadUserGroup($this->generateId('group', 4));

        $processList = new ParallelProcessList();
        for ($i = 1; $i <= 6; ++$i) {
            $struct = $userService->newUserCreateStruct(
                'parallel' . $i,
                'parallel' . $i . '@example.com',
                'Parallel-Password-' . $i,
                'eng-GB'
            );
            $struct->setField('first_name', 'Same');
            $struct->setField('last_name', 'Name');
            $this->addParallelProcess($processList, static function () use ($group, $struct, $userService): void {
                $userService->createUser($struct, [$group]);
            });
        }
        $this->runParallelProcesses($processList);

        for ($i = 1; $i <= 6; ++$i) {
            $user = $userService->loadUserByLogin('parallel' . $i);
            self::assertTrue($user->getVersionInfo()->isPublished());
        }
    }

    /**
     * The last check of a login happens within the transaction, so one of the two is stored and the other is refused.
     */
    public function testTheSameLoginAtTheSameTimeIsStoredOnce(): void
    {
        $userService = $this->getRepository()->getUserService();
        $group = $userService->loadUserGroup($this->generateId('group', 4));

        $answers = [];
        $processList = new ParallelProcessList();
        for ($i = 1; $i <= 2; ++$i) {
            $struct = $userService->newUserCreateStruct(
                'samelogin',
                'samelogin' . $i . '@example.com',
                'Parallel-Password-1',
                'eng-GB'
            );
            $struct->setField('first_name', 'Same');
            $struct->setField('last_name', 'Login');
            $answers[] = $gate = $this->createGate();
            $this->addParallelProcess(
                $processList,
                static function () use ($group, $struct, $userService, $gate): void {
                    try {
                        $userService->createUser($struct, [$group]);
                        fwrite($gate[0], 'stored');
                    } catch (Throwable) {
                        fwrite($gate[0], 'refused');
                    }
                }
            );
        }
        $this->runParallelProcesses($processList);

        $results = [];
        foreach ($answers as $gate) {
            stream_set_timeout($gate[1], 30);
            $results[] = fread($gate[1], 20);
        }
        sort($results);
        self::assertSame(['refused', 'stored'], $results);
        self::assertSame('samelogin', $userService->loadUserByLogin('samelogin')->login);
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
