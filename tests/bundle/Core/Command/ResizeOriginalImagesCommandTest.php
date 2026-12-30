<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Command;

use Ibexa\Bundle\Core\Command\ResizeOriginalImagesCommand;
use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\ContentTypeService;
use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\SearchService;
use Ibexa\Contracts\Core\Repository\UserService;
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\SortClause;
use Ibexa\Contracts\Core\Repository\Values\Content\Search\SearchResult;
use Ibexa\Core\IO\IOServiceInterface;
use Ibexa\Core\Repository\Values\ContentType\ContentType;
use Ibexa\Core\Repository\Values\ContentType\FieldDefinition;
use Ibexa\Core\Repository\Values\ContentType\FieldDefinitionCollection;
use Imagine\Image\ImagineInterface;
use Liip\ImagineBundle\Imagine\Filter\FilterConfiguration;
use Liip\ImagineBundle\Imagine\Filter\FilterManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\MimeTypesInterface;

#[CoversClass(ResizeOriginalImagesCommand::class)]
final class ResizeOriginalImagesCommandTest extends TestCase
{
    public function testEveryPageOfImagesIsSorted(): void
    {
        $contentTypeService = $this->createMock(ContentTypeService::class);
        $contentTypeService->method('loadContentTypeByIdentifier')->willReturn(new ContentType([
            'identifier' => 'photo',
            'fieldDefinitions' => new FieldDefinitionCollection([
                new FieldDefinition(['identifier' => 'image', 'fieldTypeIdentifier' => 'ibexa_image']),
            ]),
        ]));
        $filterManager = $this->createMock(FilterManager::class);
        $filterManager->method('getFilterConfiguration')->willReturn(new FilterConfiguration(['small' => []]));

        $offsets = [];
        $searchService = $this->createMock(SearchService::class);
        $searchService->method('findContent')->willReturnCallback(
            static function (Query $query) use (&$offsets): SearchResult {
                self::assertEquals([new SortClause\ContentId()], $query->sortClauses);
                $offsets[] = $query->offset;

                return new SearchResult(['totalCount' => 3, 'searchHits' => []]);
            }
        );

        $command = new ResizeOriginalImagesCommand(
            $this->createMock(PermissionResolver::class),
            $this->createMock(UserService::class),
            $contentTypeService,
            $this->createMock(ContentService::class),
            $searchService,
            $filterManager,
            $this->createMock(IOServiceInterface::class),
            $this->createMock(MimeTypesInterface::class),
            $this->createMock(ImagineInterface::class)
        );
        $command->setHelperSet(new HelperSet([new QuestionHelper()]));
        $tester = new CommandTester($command);
        $tester->setInputs(['yes']);

        self::assertSame(0, $tester->execute([
            'imageFieldIdentifier' => 'image',
            'contentTypeIdentifier' => 'photo',
            '--filter' => 'small',
            '--iteration-count' => '2',
        ]));
        // the first one only counts
        self::assertSame([0, 0, 2], $offsets);
    }
}
