<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\Gateway\DoctrineDatabase as SqlLanguageGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase as SqlMainLanguageGateway;
use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\ExtraLanguage\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\ExtraLanguage\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\ExtraLanguage\Gateway\MongoDb;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\Gateway as UrlAliasGateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\Gateway\DoctrineDatabase as SqlUrlAliasGateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\Gateway\MongoDb as MongoDbUrlAliasGateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\Handler;
use Ibexa\Tests\Core\Persistence\Legacy\Content\UrlAlias\ExtraLanguage\ExponentialSteps;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MongoDb::class)]
final class ExtraLanguageUrlAliasGatewayTest extends BaseGatewayComparisonTestCase
{
    use ExponentialSteps;

    private const int GSW = 1000000001;
    private const int ITA = 1000000003;

    protected function insertFixtures(): void
    {
        $connection = $this->getDatabaseConnection();
        foreach (self::getLanguageRows() as $table => $rows) {
            foreach ($rows as $row) {
                $connection->insert($table, $row);
            }
        }
        foreach (self::getSteps() as $name => $step) {
            if ($name !== 'aliases') {
                continue;
            }
            foreach ($step['rows'] as $table => $rows) {
                $language = $table === Gateway::TABLE ? 'language_id' : 'lang_mask';
                foreach ($rows as $row) {
                    $connection->insert(
                        $table === Gateway::TABLE ? Gateway::TABLE : UrlAliasGateway::TABLE,
                        self::createRow($language, ...$row)
                    );
                }
            }
        }
        // Rows that lead nowhere, and a place with something below it only in the other table
        foreach ([
            [801, 899, 0, 'broken', 'eznode:61', self::GSW, 0, 0, 1],
            [802, 802, 899, 'lost', 'eznode:61', self::GSW, 0, 0, 1],
            [803, 803, 802, 'lost', 'eznode:61', self::ITA, 0, 0, 1],
            [804, 804, 805, 'below', 'eznode:62', self::ITA, 1, 1, 1],
        ] as $row) {
            $connection->insert(Gateway::TABLE, self::createRow('language_id', ...$row));
        }
        foreach ([[805, 'place'], [806, 'empty']] as [$id, $text]) {
            $connection->insert(
                UrlAliasGateway::TABLE,
                self::createRow('lang_mask', $id, $id, 0, $text, UrlAliasGateway::NOP_ACTION, 1, 1, 1, 0)
            );
        }
        $connection->insert(UrlAliasGateway::INCR_TABLE, ['id' => 1000]);
        foreach ([60, 61, 62, 70] as $id) {
            $connection->insert(LocationGateway::CONTENT_TREE_TABLE, [
                'node_id' => $id,
                'main_node_id' => $id,
                'parent_node_id' => 1,
                'contentobject_id' => $id,
                'path_string' => "/1/$id/",
                'depth' => 1,
            ]);
        }
    }

    /**
     * @param callable(Gateway): mixed $call
     */
    #[DataProvider('provideCalls')]
    public function testSameAsSql(callable $call): void
    {
        $this->assertSameBehavior(
            fn (): mixed => $call(new DoctrineDatabase($this->getDatabaseConnection())),
            fn (): mixed => $call(new MongoDb($this->storage)),
            [Gateway::TABLE, UrlAliasGateway::TABLE]
        );
    }

    /**
     * @return iterable<string, array{callable(Gateway): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'find' => [static fn (Gateway $g): array => array_map(
            // The order counts
            static fn (array $rows): string => var_export($rows, true),
            [
                $g->find(Gateway::TABLE, ['action' => 'eznode:61']),
                $g->find(Gateway::MAIN_TABLE, ['action' => ['eznode:61', 'eznode:60'], 'is_original' => 1]),
                $g->find(Gateway::TABLE, ['language_id' => [self::ITA, self::GSW], 'is_alias' => 0]),
                $g->find(Gateway::TABLE, ['parent' => range(0, 2000)]),
                $g->find(Gateway::TABLE, ['parent' => []]),
                $g->find(Gateway::TABLE, ['text_md5' => md5('nobody')]),
            ]
        )];
        yield 'insert' => [static function (Gateway $g): void {
            $g->insert(self::createRow('language_id', 900, 900, 0, 'Züri', 'eznode:62', self::GSW, 1, 1, 0));
        }];
        yield 'insert the same place again' => [static function (Gateway $g): void {
            $g->insert(self::createRow('language_id', 900, 900, 0, 'luut', 'eznode:62', self::GSW, 1, 1, 0));
        }];
        yield 'update' => [static function (Gateway $g): void {
            $g->update(0, md5('luut'), self::GSW, ['text' => 'LUUT', 'link' => 5, 'parent' => 7]);
            $g->update(0, md5('luut'), self::GSW, ['text' => 'nobody']);
        }];
        yield 'delete' => [static fn (Gateway $g): array => [
            $g->delete(['action' => ['eznode:61', 'eznode:63'], 'is_alias' => 0]),
            $g->delete(['action' => 'eznode:4711']),
            $g->delete(['parent' => []]),
        ]];
        yield 'without a location' => [static fn (Gateway $g): int => $g->deleteWithoutLocation()];
        yield 'without a parent' => [static fn (Gateway $g): int => $g->deleteWithoutParent()];
        yield 'with a broken link' => [static fn (Gateway $g): int => $g->deleteWithBrokenLink()];
        yield 'places' => [static fn (Gateway $g): int => $g->deletePlacesWithoutChildren()];
    }

    public function testAllStepsAsSql(): void
    {
        // The numbers go on from the same one in both databases
        foreach ([Gateway::TABLE, UrlAliasGateway::TABLE] as $table) {
            $this->getDatabaseConnection()->executeStatement('DELETE FROM ' . $table);
        }
        $this->storage = MongoDbDatabase::fill($this->getDatabaseConnection());
        $connection = $this->getDatabaseConnection();
        $maskGenerator = $this->getLanguageMaskGenerator();
        $sql = $this->createHandler(
            new SqlUrlAliasGateway($connection, $maskGenerator),
            new DoctrineDatabase($connection),
            new SqlMainLanguageGateway($connection),
            new SqlLanguageGateway($connection),
            $this->getDefinitionBasedTransformationProcessor()
        );
        $mongoDb = $this->createHandler(
            new MongoDbUrlAliasGateway($this->storage, $maskGenerator),
            new MongoDb($this->storage),
            new SqlMainLanguageGateway($connection),
            new SqlLanguageGateway($connection),
            $this->getDefinitionBasedTransformationProcessor()
        );
        $read = static fn (Handler $handler): array => [
            $handler->lookup('About'),
            $handler->listURLAliasesForLocation(61),
            $handler->listURLAliasesForLocation(61, true),
            $handler->listGlobalURLAliases(),
            $handler->listGlobalURLAliases(null, 1, 1),
        ];
        foreach (self::getSteps() as $name => $step) {
            $this->runCalls($sql, $step['calls']);
            $this->runCalls($mongoDb, $step['calls']);
            $rows = array_map(self::describeRows(...), [
                $this->convertRows(
                    $connection->fetchAllAssociative('SELECT * FROM ' . UrlAliasGateway::TABLE),
                    $connection->fetchAllAssociative('SELECT * FROM ' . Gateway::TABLE)
                ),
                $this->convertRows(
                    $this->storage->find(UrlAliasGateway::TABLE),
                    $this->storage->find(Gateway::TABLE)
                ),
            ]);
            self::assertSame($rows[0], $rows[1], 'After the step "' . $name . '"');
            self::assertEquals($read($sql), $read($mongoDb), 'After the step "' . $name . '"');
        }
    }

    /**
     * @param array<array<string, mixed>> $mainRows
     * @param array<array<string, mixed>> $rows
     *
     * @return array<string, list<array{int, int, int, string, string, int, int, int, int}>>
     */
    private function convertRows(
        array $mainRows,
        array $rows
    ): array {
        $convert = static fn (string $language): callable => static fn (array $row): array => [
            (int)$row['id'], (int)$row['link'], (int)$row['parent'], (string)$row['text'], (string)$row['action'],
            (int)$row[$language], (int)$row['is_alias'], (int)$row['is_original'], (int)$row['alias_redirects'],
        ];

        return [
            UrlAliasGateway::TABLE => array_map($convert('lang_mask'), array_values($mainRows)),
            Gateway::TABLE => array_map($convert('language_id'), array_values($rows)),
        ];
    }

    /**
     * @return array<string, int|string>
     */
    private static function createRow(
        string $languageColumn,
        int $id,
        int $link,
        int $parent,
        string $text,
        string $action,
        int $language,
        int $isAlias,
        int $isOriginal,
        int $aliasRedirects
    ): array {
        return [
            'id' => $id,
            'link' => $link,
            'parent' => $parent,
            'text' => $text,
            'text_md5' => md5(mb_strtolower($text)),
            'action' => $action,
            'action_type' => explode(':', $action)[0],
            $languageColumn => $language,
            'is_alias' => $isAlias,
            'is_original' => $isOriginal,
            'alias_redirects' => $aliasRedirects,
        ];
    }
}
