<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository;

use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\VersionInfo;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway\DoctrineDatabase as LocationGateway;
use Ibexa\Core\Repository\ContentService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Publishes drafts as Exponential leaves them: with one language and with an assignment of its own.
 */
#[CoversClass(ContentService::class)]
#[Group('integration')]
final class ExponentialDraftPublishingTest extends BaseContentServiceTestCase
{
    private const LANGUAGE = 'eng-US';

    /**
     * What Exponential writes into the column from_node_id of the assignments of its drafts.
     */
    private const MADE_IN_EXPONENTIAL = -1;

    public function testLanguagesOfThePublishedVersionAreKept(): void
    {
        $published = $this->createMultipleLanguageContentVersion2();
        $draft = $this->createDraftWithoutLanguage($published);
        $this->addAssignment($draft->getVersionInfo(), self::MADE_IN_EXPONENTIAL);

        $content = $this->publish($draft);

        self::assertEqualsCanonicalizing(['eng-GB', self::LANGUAGE], $content->getVersionInfo()->languageCodes);
        self::assertEquals(
            $published->getFieldValue('name', self::LANGUAGE),
            $content->getFieldValue('name', self::LANGUAGE)
        );
        self::assertSame(
            $published->getVersionInfo()->getName(self::LANGUAGE),
            $content->getVersionInfo()->getName(self::LANGUAGE)
        );
        self::assertSame('Changed in the draft', (string)$content->getFieldValue('name', 'eng-GB'));
    }

    public function testLanguageRemovedFromAnotherDraftStaysRemoved(): void
    {
        $published = $this->createMultipleLanguageContentVersion2();
        $this->addAssignment(
            $published->getVersionInfo(),
            self::MADE_IN_EXPONENTIAL
        );
        $draft = $this->createDraftWithoutLanguage($published);
        $this->addAssignment($draft->getVersionInfo(), 0);

        $content = $this->publish($draft);

        self::assertSame(['eng-GB'], array_values([...$content->getVersionInfo()->languageCodes]));
    }

    private function createDraftWithoutLanguage(Content $published): Content
    {
        $contentService = $this->getRepository()->getContentService();
        $draft = $contentService->createContentDraft($published->getVersionInfo()->getContentInfo());
        $draft = $contentService->deleteTranslationFromDraft($draft->getVersionInfo(), self::LANGUAGE);

        $contentUpdate = $contentService->newContentUpdateStruct();
        $contentUpdate->setField('name', 'Changed in the draft', 'eng-GB');

        return $contentService->updateContent($draft->getVersionInfo(), $contentUpdate);
    }

    private function addAssignment(
        VersionInfo $versionInfo,
        int $fromNodeId
    ): void {
        $this->getRawDatabaseConnection()->insert(
            LocationGateway::NODE_ASSIGNMENT_TABLE,
            [
                'contentobject_id' => $versionInfo->contentInfo->id,
                'contentobject_version' => $versionInfo->versionNo,
                'from_node_id' => $fromNodeId,
                'op_code' => LocationGateway::NODE_ASSIGNMENT_OP_CODE_NOP,
                'parent_node' => 2,
            ]
        );
    }

    private function publish(Content $draft): Content
    {
        $contentService = $this->getRepository()->getContentService();
        $contentService->publishVersion($draft->getVersionInfo());

        return $contentService->loadContent($draft->getVersionInfo()->getContentInfo()->getId());
    }
}
