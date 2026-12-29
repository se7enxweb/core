<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Performance;

use Ibexa\Contracts\Core\Persistence\Content;
use Ibexa\Contracts\Core\Persistence\Content\Type;
use Ibexa\Contracts\Core\Persistence\Content\Type\Handler;
use Ibexa\Contracts\Core\Persistence\Handler as PersistenceHandler;
use Ibexa\Core\Persistence\UncachedFieldDefinitionLoader;
use Ibexa\Core\Search\Common\FieldRegistry;
use Ibexa\Core\Search\Legacy\Content\Mapper\FullTextMapper;
use Ibexa\Tests\Integration\Core\Repository\BaseTestCase;

require_once __DIR__ . '/PassingTypeHandler.php';
require_once __DIR__ . '/PassingTypeHandlerWithLoader.php';

/**
 * How long the search index needs for the fields of one item, with each definition read alone and with all at once.
 *
 * Both ways take turns in the same process, so that a slow moment of the machine meets both. The order changes every
 * round, as the first one meets colder caches, and both pay for the same class between them and the handler.
 */
final class FieldDefinitionsTest extends BaseTestCase
{
    private const int ROUNDS = 20;
    private const int ITEMS_PER_ROUND = 25;

    public function testFieldsOfOneItem(): void
    {
        $container = $this->getSetupFactory()->getServiceContainer();
        $persistenceHandler = $container->get('ibexa.test.persistence_handler');
        $registry = $container->get('ibexa.test.search_field_registry');
        self::assertInstanceOf(PersistenceHandler::class, $persistenceHandler);
        self::assertInstanceOf(FieldRegistry::class, $registry);
        // The one the search index of a site is given, with every cache around it
        $handler = $container->get('ibexa.test.content_type_handler');
        self::assertInstanceOf(Handler::class, $handler);
        self::assertInstanceOf(UncachedFieldDefinitionLoader::class, $handler);

        $mappers = [
            'one by one' => new FullTextMapper($registry, new PassingTypeHandler($handler)),
            'together' => new FullTextMapper($registry, new PassingTypeHandlerWithLoader($handler)),
        ];

        foreach ([1, 2, 3, 5, 10, 30] as $number) {
            $content = $this->createItem($persistenceHandler, $number);
            // Null would mean that both ways read one by one
            self::assertNotNull($handler->loadFieldDefinitionsUncached(
                $content->versionInfo->contentInfo->contentTypeId,
                Type::STATUS_DEFINED
            ));
            self::assertEquals(
                $mappers['one by one']->mapContent($content),
                $mappers['together']->mapContent($content)
            );

            $times = array_fill_keys(array_keys($mappers), []);
            for ($round = 0; $round < self::ROUNDS; ++$round) {
                foreach ($round % 2 ? array_reverse($mappers) : $mappers as $name => $mapper) {
                    $start = hrtime(true);
                    for ($i = 0; $i < self::ITEMS_PER_ROUND; ++$i) {
                        $mapper->mapContent($content);
                    }
                    $times[$name][] = (hrtime(true) - $start) / 1000000 / self::ITEMS_PER_ROUND;
                }
            }
            array_walk($times, static function (array &$values): void {
                sort($values);
            });
            fwrite(STDOUT, sprintf(
                "MEASURED %2d fields: one by one %.3f ms, together %.3f ms per item (median of %d rounds)\n",
                $number,
                $times['one by one'][intdiv(self::ROUNDS, 2)],
                $times['together'][intdiv(self::ROUNDS, 2)],
                self::ROUNDS
            ));
        }
    }

    private function createItem(
        PersistenceHandler $handler,
        int $numberOfFields
    ): Content {
        $contentTypeService = $this->getRepository()->getContentTypeService();
        $typeIdentifier = "measured_$numberOfFields";
        $typeStruct = $contentTypeService->newContentTypeCreateStruct($typeIdentifier);
        $typeStruct->mainLanguageCode = 'eng-GB';
        $typeStruct->names = ['eng-GB' => $typeIdentifier];
        for ($i = 1; $i <= $numberOfFields; ++$i) {
            $definition = $contentTypeService->newFieldDefinitionCreateStruct("field_$i", 'ibexa_string');
            // Two fields of a content type cannot have the same position
            $definition->position = $i;
            $typeStruct->addFieldDefinition($definition);
        }
        $contentTypeService->publishContentTypeDraft($contentTypeService->createContentType(
            $typeStruct,
            [$contentTypeService->loadContentTypeGroupByIdentifier('Content')]
        ));

        $contentService = $this->getRepository()->getContentService();
        $struct = $contentService->newContentCreateStruct(
            $contentTypeService->loadContentTypeByIdentifier($typeIdentifier),
            'eng-GB'
        );
        for ($i = 1; $i <= $numberOfFields; ++$i) {
            $struct->setField("field_$i", "Text of field_$i");
        }
        $content = $contentService->publishVersion($contentService->createContent($struct)->versionInfo);

        return $handler->contentHandler()->load($content->id, $content->versionInfo->versionNo);
    }
}
