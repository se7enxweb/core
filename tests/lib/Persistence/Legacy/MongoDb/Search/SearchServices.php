<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb\Search;

use Ibexa\Contracts\Core\Persistence\Content\Language\Handler as LanguageHandler;
use Ibexa\Contracts\Core\Persistence\Content\Type\Handler as ContentTypeHandler;
use Ibexa\Contracts\Core\Repository\FieldTypeService;
use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\ConverterRegistry;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriteriaConverter;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriterionHandler;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\FieldLanguages;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Finder;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseConverter;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\SortClauseHandler;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\TransformationProcessor;

/**
 * Everything that a search on MongoDB needs.
 */
final readonly class SearchServices
{
    /**
     * @param array{stopWordThresholdFactor: float|int, enableWildcards: bool, commands: string[]} $fullTextConfiguration
     */
    public function __construct(
        public Storage $storage,
        public LanguageHandler $languageHandler,
        public MaskGenerator $languageMaskGenerator,
        public ContentTypeHandler $contentTypeHandler,
        public ConverterRegistry $converterRegistry,
        public TransformationProcessor $transformationProcessor,
        public FieldTypeService $fieldTypeService,
        public PermissionResolver $permissionResolver,
        public array $fullTextConfiguration
    ) {}

    public function createFinder(int $few = 2000): Finder
    {
        $languages = new FieldLanguages($this->languageHandler);

        return new Finder(
            $this->storage,
            new CriteriaConverter([
                new CriterionHandler\ContentHandler($this->languageMaskGenerator),
                new CriterionHandler\LocationHandler($this->permissionResolver),
                new CriterionHandler\UserHandler($this->transformationProcessor),
                new CriterionHandler\FullTextHandler(
                    $this->transformationProcessor,
                    $this->languageMaskGenerator,
                    $this->fullTextConfiguration
                ),
                new CriterionHandler\FieldHandler(
                    $this->contentTypeHandler,
                    $this->converterRegistry,
                    $this->fieldTypeService,
                    $this->transformationProcessor,
                    $languages
                ),
            ]),
            new SortClauseConverter([
                new SortClauseHandler\CommonHandler($this->permissionResolver),
                new SortClauseHandler\FieldHandler($this->contentTypeHandler, $languages),
            ]),
            $few
        );
    }
}
