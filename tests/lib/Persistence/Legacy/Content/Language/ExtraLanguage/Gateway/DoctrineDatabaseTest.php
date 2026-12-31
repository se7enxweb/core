<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway\DoctrineDatabase;
use Ibexa\Tests\Core\Persistence\Legacy\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(DoctrineDatabase::class)]
final class DoctrineDatabaseTest extends TestCase
{
    private const int GSW = 1000000001;
    private const int NDS = 1000000003;

    private Gateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gateway = new DoctrineDatabase($this->getDatabaseConnection());
    }

    public function testLoadLanguages(): void
    {
        self::assertSame([], $this->gateway->loadLanguages());

        $this->insertLanguages();

        self::assertSame(
            [
                ['id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Schwiizerdütsch', 'disabled' => 0],
                ['id' => self::NDS, 'locale' => 'nds-DE', 'name' => 'Plattdeutsch', 'disabled' => 1],
            ],
            $this->gateway->loadLanguages()
        );
    }

    public function testLoadContentTranslations(): void
    {
        $this->insertLanguages();
        $this->insert(
            ContentGateway::CONTENT_NAME_TABLE,
            ['contentobject_id', 'content_version', 'content_translation', 'real_translation', 'language_id', 'name'],
            [[7, 2, 'gsw-CH', 'gsw-CH', 0, 'Zwöi'], [7, 2, 'eng-GB', 'eng-GB', 2, 'Two'], [7, 1, 'gsw-CH', 'gsw-CH', 0, 'Eis']]
        );
        $this->insert(Gateway::CONTENT_TABLE, ['contentobject_id', 'version', 'language_id', 'is_edited'], [
            [2000, 1, self::GSW, 0],
            [7, 2, self::NDS, 1],
            [7, 2, self::GSW, 0],
            [7, 1, self::GSW, 0],
            [8, 1, self::GSW, 0],
            // not in the list of languages
            [7, 2, self::NDS + 2, 0],
        ]);

        // more ids than one statement takes, not in order, and one of them twice
        $contentIds = array_diff(range(3000, 1), [8]);
        self::assertSame(
            [
                [7, 1, self::GSW, 0, 'gsw-CH', 'Eis'],
                [7, 2, self::GSW, 0, 'gsw-CH', 'Zwöi'],
                [7, 2, self::NDS, 1, 'nds-DE', null],
                [2000, 1, self::GSW, 0, 'gsw-CH', null],
            ],
            array_map(array_values(...), $this->gateway->loadContentTranslations([...$contentIds, 7]))
        );
        self::assertSame([], $this->gateway->loadContentTranslations([9]));
        self::assertSame([], $this->gateway->loadContentTranslations([]));
    }

    /**
     * MySQL and MariaDB refuse to compare texts of tables with different collations. The other databases do not know
     * this collation.
     */
    #[DataProvider('providePlatforms')]
    public function testCollationIsOnlyNamedOnMySql(
        AbstractPlatform $platform,
        string $locale
    ): void {
        $connection = self::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('createQueryBuilder')->willReturnCallback(
            static fn (): QueryBuilder => new QueryBuilder($connection)
        );
        $statements = [];
        $connection->method('executeQuery')->willReturnCallback(
            static function (string $sql) use (&$statements): Result {
                $statements[] = $sql;

                return self::createStub(Result::class);
            }
        );

        self::assertSame([], (new DoctrineDatabase($connection))->loadContentTranslations([7]));

        self::assertCount(1, $statements);
        self::assertStringContainsString(sprintf('AND n.content_translation = %s WHERE ', $locale), $statements[0]);
    }

    /**
     * @return iterable<string, array{AbstractPlatform, string}>
     */
    public static function providePlatforms(): iterable
    {
        $withCollation = 'CONVERT(l.locale USING utf8mb4) COLLATE utf8mb4_general_ci';

        yield 'MySQL' => [new MySQLPlatform(), $withCollation];
        yield 'MariaDB' => [new MariaDBPlatform(), $withCollation];
        yield 'PostgreSQL' => [new PostgreSQLPlatform(), 'l.locale'];
        yield 'SQLite' => [new SQLitePlatform(), 'l.locale'];
        yield 'Oracle' => [new OraclePlatform(), 'l.locale'];
        yield 'SQL Server' => [new SQLServerPlatform(), 'l.locale'];
    }

    public function testLoadContentTypeTranslations(): void
    {
        $this->insertLanguages();
        $columns = ['contentclass_id', 'contentclass_version', 'language_id', 'name'];
        $this->insert(Gateway::CONTENT_TYPE_TABLE, $columns, [
            [2, 0, self::GSW, 'Artikel'],
            [1, 1, self::GSW, 'Ordner (Entwurf)'],
            [1, 0, self::GSW, 'Ordner'],
            [3, 0, self::GSW, 'Bild'],
        ]);

        self::assertSame(
            [
                [1, 0, self::GSW, 'gsw-CH', 'Ordner'],
                [1, 1, self::GSW, 'gsw-CH', 'Ordner (Entwurf)'],
                [2, 0, self::GSW, 'gsw-CH', 'Artikel'],
            ],
            array_map(array_values(...), $this->gateway->loadContentTypeTranslations([2, 1]))
        );
    }

    public function testLoadObjectStateTranslations(): void
    {
        $this->insertLanguages();
        $this->insert(Gateway::OBJECT_STATE_TABLE, ['owner_type', 'owner_id', 'language_id', 'name', 'description'], [
            [Gateway::OBJECT_STATE, 1, self::NDS, 'Apen', 'Text'],
            [Gateway::OBJECT_STATE, 1, self::GSW, 'Offe', null],
            [Gateway::OBJECT_STATE_GROUP, 1, self::GSW, 'Gruppe', ''],
        ]);

        self::assertSame(
            [
                ['owner_id' => 1, 'language_id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Offe', 'description' => ''],
                ['owner_id' => 1, 'language_id' => self::NDS, 'locale' => 'nds-DE', 'name' => 'Apen', 'description' => 'Text'],
            ],
            $this->gateway->loadObjectStateTranslations(Gateway::OBJECT_STATE, [1, 2])
        );
        self::assertSame(
            [['owner_id' => 1, 'language_id' => self::GSW, 'locale' => 'gsw-CH', 'name' => 'Gruppe', 'description' => '']],
            $this->gateway->loadObjectStateTranslations(Gateway::OBJECT_STATE_GROUP, [1])
        );
    }

    private function insertLanguages(): void
    {
        $this->insert(Gateway::LANGUAGE_TABLE, ['id', 'locale', 'name', 'disabled'], [
            [self::NDS, 'nds-DE', 'Plattdeutsch', 1],
            [self::GSW, 'gsw-CH', 'Schwiizerdütsch', 0],
        ]);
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
