<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Contracts\Core\Persistence\Content\Language;
use Ibexa\Core\Persistence\Legacy\Content\Language\Gateway\ExceptionConversion;
use Ibexa\Core\Persistence\Legacy\Content\Language\Gateway\MongoDb as LanguageGateway;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData\MongoDb;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

#[CoversClass(MongoDb::class)]
final class ExtraLanguagesGuardTest extends BaseGatewayComparisonTestCase
{
    /** By its own name: Exponential writes the state there */
    private const string COLLECTION = 'ezsite_data';

    #[DataProvider('provideRefusedStates')]
    public function testNothingIsSavedWithExtraLanguages(string $state): void
    {
        $this->setState($state);
        $before = $this->storage->getConnection()->find(self::COLLECTION);

        $gateway = $this->createGateway();
        $languages = $gateway->loadAllLanguagesData();
        self::assertNotEmpty($languages);

        try {
            $gateway->insertLanguage($this->createLanguage());
            self::fail('The language was saved');
        } catch (RuntimeException $e) {
            self::assertSame(ExtraLanguagesGuard::MESSAGE, $e->getMessage());
        }
        self::assertSame($languages, $gateway->loadAllLanguagesData());
        self::assertEquals($before, $this->storage->getConnection()->find(self::COLLECTION));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRefusedStates(): iterable
    {
        yield 'enabled' => [ExtraLanguagesGuard::STATE_ENABLED];
        yield 'being switched on' => [ExtraLanguagesGuard::STATE_PENDING];
    }

    public function testSavingWithoutTheState(): void
    {
        self::assertNull($this->createSiteData()->getValue(ExtraLanguagesGuard::STATE_NAME));

        $gateway = $this->createGateway();
        $count = count($gateway->loadAllLanguagesData());
        $gateway->insertLanguage($this->createLanguage());

        self::assertCount($count + 1, $gateway->loadAllLanguagesData());
        self::assertSame(
            [],
            $this->storage->getConnection()->find(self::COLLECTION, ['name' => ExtraLanguagesGuard::PLATFORM_NAME]),
            'This version does not know the languages from the 63rd on and must not say so'
        );
    }

    #[DataProvider('provideAddresses')]
    public function testTheAnswerInTheCacheBelongsToOneDatabase(
        string $first,
        string $second,
        bool $isSame
    ): void {
        $isEqual = $this->createSiteData($first)->getDatabaseId() === $this->createSiteData($second)->getDatabaseId();

        self::assertSame($isSame, $isEqual);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function provideAddresses(): iterable
    {
        yield 'another password' => ['mongodb://user:one@db/site', 'mongodb://user:two@db/site', true];
        yield 'without a user' => ['mongodb://user:one@db1,db2:27018/site', 'mongodb://db1,db2:27018/site', true];
        yield 'other options' => ['mongodb://db/site?replicaSet=rs0', 'mongodb://db/site?tls=true', true];
        yield 'another server' => ['mongodb://user:one@db/site', 'mongodb://user:one@other/site', false];
        yield 'another port' => ['mongodb://db:27017/site', 'mongodb://db:27018/site', false];
        yield 'another database' => ['mongodb://db/site', 'mongodb://db/shop', false];
    }

    private function createGateway(): ExceptionConversion
    {
        return new ExceptionConversion(
            new LanguageGateway($this->storage),
            new ExtraLanguagesGuard($this->createSiteData())
        );
    }

    private function createSiteData(string $url = 'mongodb://db/site'): MongoDb
    {
        return new MongoDb($this->storage, ConnectionSettings::fromUrl($url));
    }

    private function createLanguage(): Language
    {
        $language = new Language();
        $language->languageCode = 'gsw-CH';
        $language->name = 'Swiss German';
        $language->isEnabled = true;

        return $language;
    }

    /**
     * Written as Exponential does it: into the collection, not through the reader that is tested here.
     */
    private function setState(string $state): void
    {
        $this->storage->getConnection()->insert(
            self::COLLECTION,
            ['name' => ExtraLanguagesGuard::STATE_NAME, 'value' => $state]
        );
    }
}
