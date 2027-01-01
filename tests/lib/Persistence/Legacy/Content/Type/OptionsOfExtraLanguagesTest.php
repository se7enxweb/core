<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\Content\Type;

use Closure;
use Ibexa\Contracts\Core\Persistence\Content\FieldTypeConstraints;
use Ibexa\Contracts\Core\Persistence\Content\Type;
use Ibexa\Contracts\Core\Persistence\Content\Type\CreateStruct;
use Ibexa\Contracts\Core\Persistence\Content\Type\FieldDefinition;
use Ibexa\Core\Base\Exceptions\InvalidArgumentException;
use Ibexa\Core\FieldType\FieldTypeAliasResolverInterface;
use Ibexa\Core\Persistence\Legacy\Content\FieldValue\Converter\SelectionConverter;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\ExtraLanguages;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway as ExtraLanguageGateway;
use Ibexa\Core\Persistence\Legacy\Content\MultilingualStorageFieldDefinition;
use Ibexa\Core\Persistence\Legacy\Content\StorageFieldDefinition;
use Ibexa\Core\Persistence\Legacy\Content\Type\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Type\Handler;
use Ibexa\Core\Persistence\Legacy\Content\Type\Mapper;
use Ibexa\Core\Persistence\Legacy\Content\Type\StorageDispatcherInterface;
use Ibexa\Core\Persistence\Legacy\Content\Type\Update\Handler as UpdateHandler;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Options of a selection in a language without a bit are refused before anything is written.
 *
 * @covers \Ibexa\Core\Persistence\Legacy\Content\Type\Handler
 */
final class OptionsOfExtraLanguagesTest extends TestCase
{
    /**
     * @param Closure(Handler, FieldDefinition): mixed $save
     *
     * @dataProvider provideWaysToSave
     */
    public function testOtherOptionsAreRefusedBeforeAnythingIsWritten(Closure $save): void
    {
        $field = $this->createField(['eng-GB' => ['Red', 'Blue'], 'gsw-CH' => ['Rot', 'Blau']]);
        $gateway = $this->createMock(Gateway::class);
        foreach (get_class_methods(Gateway::class) as $method) {
            if (preg_match('/^(load|count)/', $method) !== 1) {
                $gateway->expects($this->never())->method($method);
            }
        }
        $updateHandler = $this->createMock(UpdateHandler::class);
        $updateHandler->expects($this->never())->method(self::anything());
        $dispatcher = $this->createMock(StorageDispatcherInterface::class);
        $dispatcher->expects($this->never())->method(self::anything());
        $extraGateway = $this->createExtraGateway();
        foreach (['replaceContentTypeTranslations', 'moveContentTypeTranslations'] as $method) {
            $extraGateway->expects($this->never())->method($method);
        }

        try {
            $save($this->createHandler($gateway, $updateHandler, $dispatcher, $extraGateway, $field), $field);
            self::fail('Not refused');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('the field "color" has options of its own in the language gsw-CH', $e->getMessage());
            self::assertStringContainsString('Use the options of the main language (eng-GB) there', $e->getMessage());
            self::assertStringContainsString('or give gsw-CH one of the 62 places', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{Closure(Handler, FieldDefinition): mixed}>
     */
    public static function provideWaysToSave(): iterable
    {
        yield 'create' => [static fn (Handler $handler, FieldDefinition $field): Type => $handler->create(
            new CreateStruct(['fieldDefinitions' => [$field]])
        )];
        yield 'create a draft' => [static fn (Handler $handler): Type => $handler->createDraft(14, 7)];
        yield 'copy' => [static fn (Handler $handler): Type => $handler->copy(14, 7, Type::STATUS_DEFINED)];
        yield 'publish a draft' => [static function (Handler $handler): void {
            $handler->publish(7);
        }];
        yield 'add a field' => [static function (
            Handler $handler,
            FieldDefinition $field
        ): void {
            $handler->addFieldDefinition(7, Type::STATUS_DRAFT, $field);
        }];
        yield 'update a field' => [static function (
            Handler $handler,
            FieldDefinition $field
        ): void {
            $handler->updateFieldDefinition(7, Type::STATUS_DRAFT, $field);
        }];
    }

    /**
     * @param array<string, list<string>> $options
     *
     * @dataProvider provideDataForOtherLanguagesAndTheSameOptionsAreSaved
     */
    public function testOtherLanguagesAndTheSameOptionsAreSaved(array $options): void
    {
        $field = $this->createField($options);
        $gateway = $this->createMock(Gateway::class);
        $gateway->expects($this->once())->method('updateFieldDefinition');

        $this->createHandler(
            $gateway,
            $this->createStub(UpdateHandler::class),
            $this->createStub(StorageDispatcherInterface::class),
            $this->createExtraGateway(),
            $field
        )->updateFieldDefinition(7, Type::STATUS_DRAFT, $field);
    }

    /**
     * @return iterable<int|string, array<mixed>>
     */
    public static function provideDataForOtherLanguagesAndTheSameOptionsAreSaved(): iterable
    {
        yield [['eng-GB' => ['Red', 'Blue'], 'gsw-CH' => ['Red', 'Blue']]];
        yield [['eng-GB' => ['Red', 'Blue'], 'ger-DE' => ['Rot', 'Blau']]];
    }

    /**
     * @param array<string, list<string>> $options
     */
    private function createField(array $options): FieldDefinition
    {
        $constraints = new FieldTypeConstraints();
        $constraints->fieldSettings = ['isMultiple' => false, 'options' => $options['eng-GB'], 'multilingualOptions' => $options];

        return new FieldDefinition([
            'id' => 9,
            'identifier' => 'color',
            'fieldType' => 'ibexa_selection',
            'mainLanguageCode' => 'eng-GB',
            'position' => 1,
            'name' => array_fill_keys(array_keys($options), 'Color'),
            'fieldTypeConstraints' => $constraints,
        ]);
    }

    private function createExtraGateway(): ExtraLanguageGateway & MockObject
    {
        $gateway = $this->createMock(ExtraLanguageGateway::class);
        $gateway->method('loadLanguages')->willReturn([
            ['id' => 1000000001, 'locale' => 'gsw-CH', 'name' => 'Schwiizerdütsch', 'disabled' => 0],
        ]);

        return $gateway;
    }

    private function createHandler(
        Gateway $gateway,
        UpdateHandler $updateHandler,
        StorageDispatcherInterface $dispatcher,
        ExtraLanguageGateway $extraGateway,
        FieldDefinition $field
    ): Handler {
        $type = new Type([
            'id' => 7,
            'status' => Type::STATUS_DRAFT,
            'identifier' => 'car',
            'initialLanguageId' => 2,
            'groupIds' => [],
            'fieldDefinitions' => [$field],
        ]);
        $mapper = $this->createStub(Mapper::class);
        $mapper->method('extractTypesFromRows')->willReturn([$type]);
        $mapper->method('createCreateStructFromType')->willReturnCallback(
            static fn (): CreateStruct => new CreateStruct(['identifier' => 'car', 'fieldDefinitions' => [$field]])
        );
        $mapper->method('createTypeFromCreateStruct')->willReturn($type);
        $mapper->method('toStorageFieldDefinition')->willReturnCallback(
            static function (
                FieldDefinition $field,
                StorageFieldDefinition $storage
            ): void {
                foreach (array_keys($field->name) as $languageCode) {
                    $storage->multilingualData[$languageCode] = new MultilingualStorageFieldDefinition();
                }
                (new SelectionConverter())->toStorageFieldDefinition($field, $storage);
            }
        );
        $siteData = $this->createStub(SiteData::class);
        $siteData->method('getValue')->willReturn('enabled');

        return new Handler(
            $gateway,
            $mapper,
            $updateHandler,
            $dispatcher,
            $this->createStub(FieldTypeAliasResolverInterface::class),
            new ExtraLanguages(new ExtraLanguagesGuard($siteData, null, null, true), $extraGateway)
        );
    }
}
