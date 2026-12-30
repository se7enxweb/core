<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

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
