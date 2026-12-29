<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Search\Legacy\Content\Mapper;

use Closure;
use Ibexa\Contracts\Core\FieldType\Indexable;
use Ibexa\Contracts\Core\Persistence\Content;
use Ibexa\Contracts\Core\Persistence\Content\ContentInfo;
use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\Type;
use Ibexa\Contracts\Core\Persistence\Content\Type\FieldDefinition;
use Ibexa\Contracts\Core\Persistence\Content\Type\Handler;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Contracts\Core\Search\Field as SearchField;
use Ibexa\Contracts\Core\Search\FieldType\FullTextField;
use Ibexa\Core\Base\Exceptions\NotFoundException;
use Ibexa\Core\Persistence\Cache\Identifier\CacheIdentifierGeneratorInterface;
use Ibexa\Core\Persistence\Cache\InMemory\InMemoryCache;
use Ibexa\Core\Persistence\Legacy\Content\Type\MemoryCachingHandler;
use Ibexa\Core\Persistence\UncachedFieldDefinitionLoader;
use Ibexa\Core\Search\Common\FieldRegistry;
use Ibexa\Core\Search\Legacy\Content\Mapper\FullTextMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Two processes with a cache of their own each work on the same stored type.
 */
#[CoversClass(FullTextMapper::class)]
final class FullTextMapperTest extends TestCase
{
    private const int TYPE_ID = 7;
    private const int HOUR = 3600000;

    /** @var array<int, bool> what is stored: whether the field definition with this id is searchable */
    private array $stored = [1 => true, 2 => true];

    /** @var list<string> */
    private array $reads = [];

    public function testDefinitionsOfOneItemAreReadTogether(): void
    {
        [, $mapper] = $this->startProcess();

        self::assertSame([1, 2, 1, 2], $this->getIndexedDefinitions($mapper));
        self::assertSame(['type'], $this->reads);
    }

    public function testReplacedHandlerIsAskedForEachDefinition(): void
    {
        $handler = self::createStub(Handler::class);
        $handler->method('getFieldDefinition')->willReturnCallback($this->readDefinition(...));

        $mapper = new FullTextMapper($this->createFieldRegistry(), $handler);

        self::assertSame([1, 2, 1, 2], $this->getIndexedDefinitions($mapper));
        self::assertSame(['definition', 'definition', 'definition', 'definition'], $this->reads);
    }

    public function testExtendedHandlerIsAskedForEachDefinition(): void
    {
        $handler = new class(
            $this->createStoredHandler(),
            new InMemoryCache(self::HOUR),
            self::createStub(CacheIdentifierGeneratorInterface::class)
        ) extends MemoryCachingHandler {
            public function getFieldDefinition(
                $id,
                $status
            ): FieldDefinition {
                $fieldDefinition = parent::getFieldDefinition($id, $status);
                $fieldDefinition->isSearchable = $id === 2;

                return $fieldDefinition;
            }
        };

        $mapper = new FullTextMapper($this->createFieldRegistry(), $handler);

        self::assertSame([2, 2], $this->getIndexedDefinitions($mapper));
    }

    /**
     * @param Closure(self): void $change
     * @param list<int> $expected
     */
    #[DataProvider('provideChanges')]
    public function testChangeInTheSameProcess(
        Closure $change,
        array $expected
    ): void {
        [$handler, $mapper] = $this->startProcess();
        $handler->load(self::TYPE_ID);
        $this->getIndexedDefinitions($mapper);

        $change($this);
        $handler->publish(self::TYPE_ID);

        self::assertSame($expected, $this->getIndexedDefinitions($mapper));
    }

    /**
     * @param Closure(self): void $change
     * @param list<int> $expected
     */
    #[DataProvider('provideChanges')]
    public function testChangeInAnotherProcess(
        Closure $change,
        array $expected
    ): void {
        [$handler, $mapper] = $this->startProcess();
        [$otherHandler] = $this->startProcess();
        $before = $handler->load(self::TYPE_ID);
        $this->getIndexedDefinitions($mapper);

        $change($this);
        $otherHandler->publish(self::TYPE_ID);

        self::assertSame($before, $handler->load(self::TYPE_ID), 'The cache of this process still has the old type');
        self::assertSame($expected, $this->getIndexedDefinitions($mapper));
    }

    /**
     * @return iterable<string, array{Closure(self): void, list<int>}>
     */
    public static function provideChanges(): iterable
    {
        yield 'no longer searchable' => [static function (self $test): void {
            $test->stored[2] = false;
        }, [1, 1]];
        yield 'only the other one searchable' => [static function (self $test): void {
            $test->stored = [1 => false, 2 => true];
        }, [2, 2]];
    }

    public function testRemovedDefinitionIsReported(): void
    {
        [, $mapper] = $this->startProcess();
        $this->getIndexedDefinitions($mapper);
        unset($this->stored[2]);

        $this->expectException(NotFoundException::class);
        $this->getIndexedDefinitions($mapper);
    }

    public function testRemovedTypeIsReported(): void
    {
        [, $mapper] = $this->startProcess();
        $this->getIndexedDefinitions($mapper);
        $this->stored = [];

        $this->expectException(NotFoundException::class);
        $this->getIndexedDefinitions($mapper);
    }

    /**
     * @return array{MemoryCachingHandler, FullTextMapper}
     */
    private function startProcess(): array
    {
        $generator = self::createStub(CacheIdentifierGeneratorInterface::class);
        $generator->method('generateKey')->willReturnCallback(
            static fn (string $pattern, array $values = []): string => $pattern . '-' . implode('-', $values)
        );
        $handler = new MemoryCachingHandler($this->createStoredHandler(), new InMemoryCache(self::HOUR), $generator);

        return [$handler, new FullTextMapper($this->createFieldRegistry(), $handler)];
    }

    private function createStoredHandler(): Handler
    {
        $handler = self::createStubForIntersectionOfInterfaces([Handler::class, UncachedFieldDefinitionLoader::class]);
        $handler->method('load')->willReturnCallback(fn (int $id): Type => new Type([
            'id' => $id,
            'identifier' => 'article',
            'remoteId' => 'article',
            'status' => Type::STATUS_DEFINED,
            'fieldDefinitions' => $this->createDefinitions(),
        ]));
        $handler->method('loadFieldDefinitionsUncached')->willReturnCallback(function (): array {
            $this->reads[] = 'type';

            return $this->createDefinitions();
        });
        $handler->method('getFieldDefinition')->willReturnCallback($this->readDefinition(...));

        return $handler;
    }

    private function readDefinition(int $id): FieldDefinition
    {
        $this->reads[] = 'definition';

        return $this->createDefinitions()[$id] ?? throw new NotFoundException('definition', $id);
    }

    /**
     * @return array<int, FieldDefinition>
     */
    private function createDefinitions(): array
    {
        $definitions = [];
        foreach (array_keys($this->stored) as $id) {
            $definitions[$id] = $this->createDefinition($id);
        }

        return $definitions;
    }

    private function createDefinition(int $id): FieldDefinition
    {
        return new FieldDefinition([
            'id' => $id,
            'identifier' => 'field_' . $id,
            'isSearchable' => $this->stored[$id],
        ]);
    }

    private function createFieldRegistry(): FieldRegistry
    {
        $type = self::createStub(Indexable::class);
        $type->method('getIndexData')->willReturn([new SearchField('fulltext', 'some words', new FullTextField())]);

        return new FieldRegistry(['text' => $type]);
    }

    /**
     * Maps an item with two fields in two languages.
     *
     * @return list<int>
     */
    private function getIndexedDefinitions(FullTextMapper $mapper): array
    {
        $fields = [];
        foreach (['eng-GB', 'ger-DE'] as $languageCode) {
            foreach ([1, 2] as $definitionId) {
                $fields[] = new Field([
                    'id' => 10 + $definitionId,
                    'fieldDefinitionId' => $definitionId,
                    'type' => 'text',
                    'languageCode' => $languageCode,
                ]);
            }
        }
        $content = new Content([
            'versionInfo' => new VersionInfo([
                'contentInfo' => new ContentInfo([
                    'id' => 5,
                    'contentTypeId' => self::TYPE_ID,
                    'sectionId' => 1,
                    'publicationDate' => 0,
                    'mainLanguageCode' => 'eng-GB',
                    'alwaysAvailable' => false,
                ]),
            ]),
            'fields' => $fields,
        ]);

        return array_values(array_map(
            static fn ($value): int => $value->fieldDefinitionId,
            $mapper->mapContent($content)->values
        ));
    }
}
