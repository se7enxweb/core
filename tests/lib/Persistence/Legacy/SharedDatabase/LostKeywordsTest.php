<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\LostKeywords;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(LostKeywords::class)]
final class LostKeywordsTest extends TestCase
{
    private const int CONTENT_ID = 5;
    private const int FIELD_ID = 50;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([
            'ibexa_keyword (id INTEGER PRIMARY KEY, keyword VARCHAR(255), class_id INTEGER)',
            'ibexa_keyword_field_link (id INTEGER PRIMARY KEY, keyword_id INTEGER, objectattribute_id INTEGER, version INTEGER)',
            'ibexa_content_field (id INTEGER, version INTEGER, contentobject_id INTEGER, language_code VARCHAR(20))',
            'ibexa_node_assignment (contentobject_id INTEGER, contentobject_version INTEGER, from_node_id INTEGER)',
        ] as $table) {
            $this->connection->executeStatement('CREATE TABLE ' . $table);
        }
        $this->connection->insert('ibexa_keyword', ['id' => 1, 'keyword' => 'alpha', 'class_id' => 1]);
        $this->connection->insert('ibexa_keyword', ['id' => 2, 'keyword' => 'beta', 'class_id' => 1]);
    }

    /**
     * Each version as "P" (made in the platform) or "E" (made in Exponential) with the ids of its keywords.
     *
     * @return iterable<string, array{list<string>, array<int, array{string, bool}>, 2?: list<int>}>
     */
    public static function provideVersions(): iterable
    {
        yield 'lost with the new version' => [['P1,2', 'E'], [2 => ['alpha, beta', true]]];
        yield 'lost, and edited in Exponential again' => [['P1,2', 'E', 'E'], [2 => ['alpha, beta', true], 3 => ['alpha, beta', true]]];
        yield 'the nearest version counts' => [['P1,2', 'P2', 'E'], [3 => ['beta', true]]];
        yield 'saved in the platform afterwards' => [['P1,2', 'E', 'P'], [2 => ['alpha, beta', true], 3 => ['alpha, beta', false]]];
        yield 'and then in Exponential' => [
            ['P1', 'E', 'P', 'E'],
            [2 => ['alpha', true], 3 => ['alpha', false], 4 => ['alpha', false]],
        ];
        yield 'entered again in the platform' => [['P1', 'E', 'P2'], [2 => ['alpha', true]]];
        yield 'emptied in the platform' => [['P1,2', 'P'], []];
        yield 'emptied in the platform, then edited in Exponential' => [['P1,2', 'P', 'E'], []];
        yield 'kept by Exponential' => [['P1,2', 'E1,2'], []];
        yield 'links for all versions' => [['P1,2', 'E'], [], [1]];
    }

    /**
     * @param list<string> $versions
     * @param array<int, array{string, bool}> $expected keywords and certainty by version
     * @param list<int> $shared keywords linked to all versions
     */
    #[DataProvider('provideVersions')]
    public function testFindsVersionsThatLostTheirKeywords(
        array $versions,
        array $expected,
        array $shared = []
    ): void {
        $this->addVersions($versions, $shared);

        self::assertSame($expected, $this->find());
    }

    public function testRestoredVersionsAreNotFoundAgain(): void
    {
        $this->addVersions(['P1,2', 'E', 'E'], []);
        $lostKeywords = new LostKeywords($this->connection);
        foreach (iterator_to_array($lostKeywords->find(), false) as $version) {
            $lostKeywords->restore($version['fieldId'], $version['versionNo'], $version['keywords']);
        }

        self::assertSame([], $this->find());
        self::assertSame(
            [[1, 1], [2, 1], [1, 2], [2, 2], [1, 3], [2, 3]],
            $this->connection->fetchAllNumeric('SELECT keyword_id, version FROM ibexa_keyword_field_link ORDER BY version, keyword_id')
        );
    }

    /**
     * @return array<int, array{string, bool}>
     */
    private function find(): array
    {
        $found = [];
        foreach ((new LostKeywords($this->connection))->find() as $version) {
            self::assertSame([self::CONTENT_ID, self::FIELD_ID, 'eng-GB'], [$version['contentId'], $version['fieldId'], $version['language']]);
            $found[$version['versionNo']] = [implode(', ', $version['keywords']), $version['isCertain']];
        }

        return $found;
    }

    /**
     * @param list<string> $versions
     * @param list<int> $shared
     */
    private function addVersions(
        array $versions,
        array $shared
    ): void {
        $links = [$shared];
        foreach ($versions as $index => $version) {
            $versionNo = $index + 1;
            $this->connection->insert('ibexa_content_field', [
                'id' => self::FIELD_ID,
                'version' => $versionNo,
                'contentobject_id' => self::CONTENT_ID,
                'language_code' => 'eng-GB',
            ]);
            if ($version[0] === 'E') {
                $this->connection->insert('ibexa_node_assignment', [
                    'contentobject_id' => self::CONTENT_ID,
                    'contentobject_version' => $versionNo,
                    'from_node_id' => -1,
                ]);
            }
            $links[$versionNo] = array_map('intval', array_filter(explode(',', substr($version, 1))));
        }
        foreach ($links as $versionNo => $keywordIds) {
            foreach ($keywordIds as $keywordId) {
                $this->connection->insert('ibexa_keyword_field_link', [
                    'keyword_id' => $keywordId,
                    'objectattribute_id' => self::FIELD_ID,
                    'version' => $versionNo,
                ]);
            }
        }
    }
}
