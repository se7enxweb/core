<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\Content\Language\ExtraLanguage;

use Ibexa\Contracts\Core\Persistence\Content\Language;
use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\ExtraLanguages;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\Gateway as LanguageGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\Handler;
use Ibexa\Core\Persistence\Legacy\Content\Language\Mapper;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\ExtraLanguages
 * @covers \Ibexa\Core\Persistence\Legacy\Content\Language\Handler
 * @covers \Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator
 */
final class ExtraLanguagesTest extends TestCase
{
    private const GSW = 1000000001;
    private const NDS = 1000000003;
    private const ENGLISH = ['id' => 2, 'locale' => 'eng-GB', 'name' => 'English', 'disabled' => 0];

    /**
     * @dataProvider provideDataForNothingIsAskedWithoutTheState
     */
    public function testNothingIsAskedWithoutTheState(?string $state): void
    {
        $gateway = $this->createMock(Gateway::class);
        $gateway->expects($this->never())->method(self::anything());
        $extraLanguages = new ExtraLanguages($this->createGuard($state), $gateway);

        self::assertSame([], $extraLanguages->loadLanguages());
        self::assertSame([], $extraLanguages->loadContentTranslations([7]));
        self::assertSame([], $extraLanguages->loadContentTypeNames([7]));
        self::assertSame([], $extraLanguages->loadObjectStateTranslations(Gateway::OBJECT_STATE, [7]));

        $handler = new Handler($this->createLanguageGateway(), new Mapper(), $extraLanguages);
        self::assertSame(['eng-GB'], $this->getCodes($handler->loadAll()));
        $this->expectException(NotFoundException::class);
        $handler->loadByLanguageCode('gsw-CH');
    }

    /**
     * @return iterable<int|string, array<mixed>>
     */
    public static function provideDataForNothingIsAskedWithoutTheState(): iterable
    {
        yield [null];
        yield ['disabled'];
    }

    public function testTranslationsAreGrouped(): void
    {
        $gateway = $this->createStub(Gateway::class);
        $row = ['contentobject_id' => 7, 'version' => 2, 'is_edited' => 0];
        $gateway->method('loadContentTranslations')->willReturn([
            ['language_id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Zwöi'] + $row,
            ['language_id' => self::NDS, 'locale' => 'nds-DE', 'name' => null, 'is_edited' => 1] + $row,
        ]);
        $gateway->method('loadContentTypeTranslations')->willReturn([
            ['contentclass_id' => 3, 'contentclass_version' => 1, 'language_id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Ordner'],
        ]);
        $gateway->method('loadObjectStateTranslations')->willReturn([
            ['owner_id' => 4, 'language_id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Offe', 'description' => ''],
        ]);
        $extraLanguages = new ExtraLanguages($this->createGuard('enabled'), $gateway);

        self::assertSame(
            [7 => [2 => [
                'languageCodes' => ['gsw-CH', 'nds-DE'],
                'initialLanguageCode' => 'nds-DE',
                'names' => ['gsw-CH' => 'Zwöi'],
            ]]],
            $extraLanguages->loadContentTranslations([7])
        );
        self::assertSame([3 => [1 => ['gsw-CH' => 'Ordner']]], $extraLanguages->loadContentTypeNames([3]));
        self::assertSame(
            [4 => ['gsw-CH' => ['name' => 'Offe', 'description' => '']]],
            $extraLanguages->loadObjectStateTranslations(Gateway::OBJECT_STATE, [4])
        );
    }

    public function testLanguageHandler(): void
    {
        $handler = $this->createHandler();

        self::assertSame(['eng-GB', 'gsw-CH', 'nds-DE'], $this->getCodes($handler->loadAll()));
        self::assertSame('gsw-CH', $handler->load(self::GSW)->languageCode);
        self::assertSame(self::NDS, $handler->loadByLanguageCode('nds-DE')->id);
        self::assertSame(['eng-GB', 'nds-DE'], $this->getCodes($handler->loadList([2, self::NDS])));
        self::assertSame(['eng-GB', 'gsw-CH'], $this->getCodes($handler->loadListByLanguageCodes(['gsw-CH', 'eng-GB'])));

        $this->expectException(NotFoundException::class);
        $handler->load(1000000005);
    }

    public function testNoExtraLanguageGetsIntoAMask(): void
    {
        $generator = new MaskGenerator($this->createHandler());

        self::assertSame(3, $generator->generateLanguageMaskFromLanguageIds([2, self::GSW], true));
        self::assertSame(2, $generator->generateLanguageMaskFromLanguageCodes(['eng-GB', 'gsw-CH']));
        self::assertSame(0, $generator->generateLanguageIndicator('gsw-CH', false));
        self::assertSame(1, $generator->generateLanguageIndicator('gsw-CH', true));
        self::assertSame(3, $generator->generateLanguageIndicator('eng-GB', true));
    }

    private function createGuard(?string $state): ExtraLanguagesGuard
    {
        $siteData = $this->createStub(SiteData::class);
        $siteData->method('getValue')->willReturn($state);

        return new ExtraLanguagesGuard($siteData);
    }

    private function createHandler(): Handler
    {
        $gateway = $this->createStub(Gateway::class);
        $gateway->method('loadLanguages')->willReturn([
            ['id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Schwiizerdütsch', 'disabled' => 0],
            ['id' => self::NDS, 'locale' => 'nds-DE', 'name' => 'Plattdeutsch', 'disabled' => 0],
        ]);

        return new Handler(
            $this->createLanguageGateway(),
            new Mapper(),
            new ExtraLanguages($this->createGuard('enabled'), $gateway)
        );
    }

    private function createLanguageGateway(): LanguageGateway
    {
        $gateway = $this->createStub(LanguageGateway::class);
        $gateway->method('loadAllLanguagesData')->willReturn([self::ENGLISH]);
        $gateway->method('loadLanguageListData')->willReturnCallback(
            static fn (array $ids): array => in_array(2, $ids, true) ? [self::ENGLISH] : []
        );
        $gateway->method('loadLanguageListDataByLanguageCode')->willReturnCallback(
            static fn (array $codes): array => in_array('eng-GB', $codes, true) ? [self::ENGLISH] : []
        );

        return $gateway;
    }

    /**
     * @param iterable<Language> $languages
     *
     * @return list<string>
     */
    private function getCodes(iterable $languages): array
    {
        $codes = [];
        foreach ($languages as $language) {
            $codes[] = $language->languageCode;
        }

        return $codes;
    }
}
