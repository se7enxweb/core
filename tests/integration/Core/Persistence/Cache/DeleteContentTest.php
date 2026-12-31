<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Persistence\Cache;

use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Core\Persistence\Cache\ContentHandler;
use Ibexa\Tests\Integration\Core\RepositoryTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Deleting a content also deletes what is below its locations, and none of it is read from the cache afterwards.
 */
#[CoversClass(ContentHandler::class)]
final class DeleteContentTest extends RepositoryTestCase
{
    public function testContentBelowADeletedOneIsNotReadFromTheCache(): void
    {
        $contentService = $this->getIbexaTestCore()->getContentService();
        $parent = $this->createFolder(['eng-GB' => 'Parent']);
        $child = $this->createFolder(['eng-GB' => 'Child'], (int)$parent->contentInfo->getMainLocationId());
        // Now it is in the cache
        self::assertSame($child->id, $contentService->loadContentInfo($child->id)->id);

        $contentService->deleteContent($parent->contentInfo);

        $this->expectException(NotFoundException::class);
        $contentService->loadContentInfo($child->id);
    }
}
