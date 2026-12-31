<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Contracts\Core\Persistence\Content\Language;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\ExtraLanguages;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway\MongoDb;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData\MongoDb as SiteData;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MongoDb::class)]
final class ExtraLanguageGatewayTest extends BaseGatewayComparisonTestCase
{
    private const int GSW = 1000000001;
    private const int NDS = 1000000003;
    private const int UNKNOWN = 1000000005;

    private const string SITE_DATA_TABLE = 'ibexa_site_data';

    protected function insertFixtures(): void
    {
        parent::insertFixtures();
        $this->insert(Gateway::LANGUAGE_TABLE, ['id', 'locale', 'name', 'disabled'], [
            [self::NDS, 'nds-DE', 'Plattdeutsch', 1],
            [self::GSW, 'gsw-CH', 'Schwiizerdütsch', 0],
        ]);
        $this->insert(Gateway::CONTENT_TABLE, ['contentobject_id', 'version', 'language_id', 'is_edited'], [
            [4712, 1, self::GSW, 0],
            [4711, 2, self::NDS, 1],
            [4711, 2, self::GSW, 0],
            [4711, 1, self::GSW, 0],
            [4711, 2, self::UNKNOWN, 0],
            [4713, 1, self::UNKNOWN, 0],
        ]);
        $this->insert(
            ContentGateway::CONTENT_NAME_TABLE,
            ['contentobject_id', 'content_version', 'content_translation', 'real_translation', 'language_id', 'name'],
            [
                [4711, 2, 'gsw-CH', 'gsw-CH', 0, 'Zwöi'],
                [4711, 2, 'eng-GB', 'eng-GB', 4, 'Two'],
                [4711, 1, 'gsw-CH', 'gsw-CH', 0, 'Eis'],
            ]
        );
        $columns = ['contentclass_id', 'contentclass_version', 'language_id', 'name'];
        $this->insert(Gateway::CONTENT_TYPE_TABLE, $columns, [
            [2, 0, self::GSW, 'Artikel'],
            [1, 1, self::GSW, 'Ordner (Entwurf)'],
            [1, 0, self::NDS, 'Orner'],
            [1, 0, self::GSW, 'Ordner'],
            [1, 0, self::UNKNOWN, 'Folder'],
        ]);
        $this->insert(Gateway::OBJECT_STATE_TABLE, ['owner_type', 'owner_id', 'language_id', 'name', 'description'], [
            [Gateway::OBJECT_STATE, 1, self::NDS, 'Apen', 'Text'],
            [Gateway::OBJECT_STATE, 1, self::GSW, 'Offe', null],
            [Gateway::OBJECT_STATE, 2, self::UNKNOWN, 'Closed', ''],
            [Gateway::OBJECT_STATE_GROUP, 1, self::GSW, 'Gruppe', ''],
        ]);
    }

    /**
     * The order counts as well: the lists are sorted.
     *
     * @param callable(Gateway): list<array<string, mixed>> $read
     */
    #[DataProvider('provideReads')]
    public function testSameAsSql(
        callable $read,
        int $number
    ): void {
        $rows = $read(new DoctrineDatabase($this->getDatabaseConnection()));

        self::assertCount($number, $rows);
        self::assertSame($rows, $read(new MongoDb($this->storage)));
    }

    /**
     * @return iterable<string, array{callable(Gateway): list<array<string, mixed>>, int}>
     */
    public static function provideReads(): iterable
    {
        yield 'languages' => [static fn (Gateway $g): array => $g->loadLanguages(), 2];
        yield 'content' => [static fn (Gateway $g): array => $g->loadContentTranslations([4712, 4711, 4711, 4713]), 4];
        yield 'content in an unknown language' => [
            static fn (Gateway $g): array => $g->loadContentTranslations([4713]),
            0,
        ];
        yield 'content without them' => [static fn (Gateway $g): array => $g->loadContentTranslations([10, 14]), 0];
        yield 'no content' => [static fn (Gateway $g): array => $g->loadContentTranslations([]), 0];
        yield 'content types' => [static fn (Gateway $g): array => $g->loadContentTypeTranslations([2, 1, 3]), 4];
        yield 'no content types' => [static fn (Gateway $g): array => $g->loadContentTypeTranslations([]), 0];
        yield 'states' => [
            static fn (Gateway $g): array => $g->loadObjectStateTranslations(Gateway::OBJECT_STATE, [2, 1]),
            2,
        ];
        yield 'groups of states' => [
            static fn (Gateway $g): array => $g->loadObjectStateTranslations(Gateway::OBJECT_STATE_GROUP, [1, 2]),
            1,
        ];
        yield 'no states' => [
            static fn (Gateway $g): array => $g->loadObjectStateTranslations(Gateway::OBJECT_STATE, []),
            0,
        ];
    }

    /**
     * @param callable(Gateway): mixed $write
     */
    #[DataProvider('provideWrites')]
    public function testWritesTheSameAsSql(
        callable $write,
        ?string $state = ExtraLanguagesGuard::STATE_ENABLED
    ): void {
        if ($state !== null) {
            $row = ['name' => ExtraLanguagesGuard::STATE_NAME, 'value' => $state];
            $this->getDatabaseConnection()->insert(self::SITE_DATA_TABLE, $row);
            $this->storage->insert(self::SITE_DATA_TABLE, $row);
        }

        $this->assertSameBehavior(
            fn (): mixed => $write(new DoctrineDatabase($this->getDatabaseConnection())),
            fn (): mixed => $write(new MongoDb($this->storage)),
            [
                self::SITE_DATA_TABLE,
                Gateway::LANGUAGE_TABLE,
                Gateway::CONTENT_TABLE,
                Gateway::CONTENT_TYPE_TABLE,
                Gateway::OBJECT_STATE_TABLE,
            ]
        );
    }

    /**
     * @return iterable<string, array{0: callable(Gateway): mixed, 1?: string|null}>
     */
    public static function provideWrites(): iterable
    {
        $language = static fn (string $code, int $id = 0): Language => new Language(
            ['id' => $id, 'languageCode' => $code, 'name' => 'Name of ' . $code, 'isEnabled' => false]
        );
        $add = static fn (Gateway $g): int => $g->insertLanguage($language('bar-AT'));

        yield 'a new language' => [$add];
        yield 'a new language after a removed one' => [static function (Gateway $g) use ($add): array {
            $first = $add($g);
            $g->deleteLanguage($first);

            return [[$first, $add($g)]];
        }];
        yield 'a language that exists' => [static fn (Gateway $g): int => $g->insertLanguage($language('gsw-CH'))];
        yield 'a new language while they are switched on' => [$add, ExtraLanguagesGuard::STATE_PENDING];
        yield 'a new language without the others' => [$add, null];
        yield 'another name' => [static fn (Gateway $g) => $g->updateLanguage($language('gsw-CH', self::GSW))];
        yield 'languages of a version' => [
            static fn (Gateway $g) => $g->replaceContentTranslations(4711, 2, [self::GSW => true]),
        ];
        yield 'no languages of a version' => [static fn (Gateway $g) => $g->deleteContentTranslations(4711, 2)];
        yield 'no languages of a content item' => [static fn (Gateway $g) => $g->deleteContentTranslations(4711)];
        yield 'a content item without one language' => [
            static fn (Gateway $g) => $g->deleteContentTranslations(4711, null, self::GSW),
        ];
        yield 'names of a content type' => [
            static fn (Gateway $g) => $g->replaceContentTypeTranslations(1, 0, [self::NDS => 'Anners']),
        ];
        yield 'no names of a content type' => [
            static fn (Gateway $g) => $g->replaceContentTypeTranslations(1, 0, []),
        ];
        yield 'names of a published draft' => [static fn (Gateway $g) => $g->moveContentTypeTranslations(1, 1, 0)];
        yield 'names without a content type' => [
            static fn (Gateway $g) => $g->deleteTranslationsWithoutContentType(),
        ];
        yield 'names of a state' => [
            static fn (Gateway $g) => $g->replaceObjectStateTranslations(Gateway::OBJECT_STATE, 1, [
                self::GSW => ['name' => 'Zue', 'description' => 'Text'],
            ]),
        ];
        yield 'no names of a group' => [
            static fn (Gateway $g) => $g->replaceObjectStateTranslations(Gateway::OBJECT_STATE_GROUP, 1, []),
        ];
    }

    public function testIsLanguageUsed(): void
    {
        $sql = new DoctrineDatabase($this->getDatabaseConnection());
        $mongoDb = new MongoDb($this->storage);
        foreach ([self::GSW, self::NDS, self::UNKNOWN] as $id) {
            self::assertTrue($sql->isLanguageUsed($id));
            self::assertTrue($mongoDb->isLanguageUsed($id));
        }
        self::assertFalse($sql->isLanguageUsed(self::UNKNOWN + 2));
        self::assertFalse($mongoDb->isLanguageUsed(self::UNKNOWN + 2));
    }

    /**
     * Tags have the code of the language and the id 0.
     */
    public function testALanguageOfATagIsUsed(): void
    {
        $gateway = new MongoDb($this->storage);
        $this->storage->insert(
            Gateway::LANGUAGE_TABLE,
            ['id' => self::UNKNOWN + 2, 'locale' => 'bar-AT', 'name' => 'Boarisch', 'disabled' => 0]
        );
        $connection = $this->storage->getConnection();
        $connection->insert('eztags_keyword', ['keyword_id' => 1, 'locale' => 'eng-GB', 'language_id' => 2]);
        self::assertFalse($gateway->isLanguageUsed(self::UNKNOWN + 2));

        $connection->insert('eztags_keyword', ['keyword_id' => 1, 'locale' => 'bar-AT', 'language_id' => 0]);
        try {
            self::assertTrue($gateway->isLanguageUsed(self::UNKNOWN + 2));
        } finally {
            $connection->delete('eztags_keyword', []);
        }
    }

    /**
     * What Exponential writes about its languages decides whether they are read.
     */
    #[DataProvider('provideStates')]
    public function testTheStateInTheDatabaseDecides(
        ?string $state,
        int $number
    ): void {
        if ($state !== null) {
            $this->storage->getConnection()->insert(
                'ezsite_data',
                ['name' => ExtraLanguagesGuard::STATE_NAME, 'value' => $state]
            );
        }
        $languages = new ExtraLanguages(
            new ExtraLanguagesGuard(new SiteData($this->storage, ConnectionSettings::fromUrl('mongodb://db/site'))),
            new MongoDb($this->storage)
        );

        self::assertCount($number, $languages->loadLanguages());
        self::assertCount($number, $languages->loadContentTranslations([4711, 4712]));
    }

    /**
     * @return iterable<string, array{string|null, int}>
     */
    public static function provideStates(): iterable
    {
        yield 'enabled' => [ExtraLanguagesGuard::STATE_ENABLED, 2];
        yield 'being switched on' => [ExtraLanguagesGuard::STATE_PENDING, 2];
        yield 'no state' => [null, 0];
    }

    /**
     * @param list<string> $columns
     * @param list<list<int|string|null>> $rows
     */
    private function insert(
        string $table,
        array $columns,
        array $rows
    ): void {
        foreach ($rows as $row) {
            $this->getDatabaseConnection()->insert($table, array_combine($columns, $row));
        }
    }
}
