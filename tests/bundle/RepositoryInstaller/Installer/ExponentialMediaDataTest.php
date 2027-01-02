<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Installer;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The demo data the exponential-media install type loads (data/<platform>/media_data.sql) must
 * carry the Exponential Layouts root rule group. Layouts creates it in its Doctrine migration
 * Version010300, which the installer does not run. The layouts-core MySQL and PostgreSQL schema
 * files insert it too, its SQLite schema does not. The layouts resolver loads it by its UUID
 * before it matches a single rule: without it every page fails with "Could not find rule group
 * with identifier 00000000-0000-0000-0000-000000000000".
 *
 * The rows live in the data file (not in the installer) so the installer empties
 * nglayouts_rule_group and nglayouts_rule_group_data together with the other tables the file
 * fills, and a second install gives the state of a fresh one.
 */
#[CoversNothing]
final class ExponentialMediaDataTest extends TestCase
{
    private const string ROOT_UUID = '00000000-0000-0000-0000-000000000000';

    /**
     * The values Version010300 inserts, per platform (PostgreSQL stores enabled as a boolean).
     */
    private const string ROOT_RULE_GROUP_VALUES = "(1,1,'00000000-0000-0000-0000-000000000000',0,'/1/',NULL,'Root','')";

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providePlatforms(): iterable
    {
        yield 'mysql' => ['mysql', '(1,1,0)'];
        yield 'postgresql' => ['postgresql', '(1,true,0)'];
        yield 'sqlite' => ['sqlite', '(1,1,0)'];
    }

    #[DataProvider('providePlatforms')]
    public function testRootRuleGroupIsInsertedBeforeTheRules(
        string $platform,
        string $dataValues
    ): void {
        $lines = $this->getLines($platform);

        $groupLine = $this->findFirstInsert($lines, 'nglayouts_rule_group');
        $dataLine = $this->findFirstInsert($lines, 'nglayouts_rule_group_data');
        $firstRuleLine = $this->findFirstInsert($lines, 'nglayouts_rule');

        self::assertNotNull($groupLine, 'no nglayouts_rule_group row');
        self::assertNotNull($dataLine, 'no nglayouts_rule_group_data row');
        self::assertNotNull($firstRuleLine, 'no nglayouts_rule row');
        self::assertLessThan($firstRuleLine, $groupLine, 'the root rule group comes after the rules');
        self::assertLessThan($firstRuleLine, $dataLine, 'the root rule group data comes after the rules');

        self::assertStringEndsWith(' VALUES ' . self::ROOT_RULE_GROUP_VALUES . ';', $lines[$groupLine]);
        self::assertStringEndsWith(' VALUES ' . $dataValues . ';', $lines[$dataLine]);
        self::assertStringContainsString('"rule_group_id"', str_replace('`', '"', $lines[$dataLine]));

        self::assertCount(1, $this->findInserts($lines, 'nglayouts_rule_group'));
        self::assertCount(1, $this->findInserts($lines, 'nglayouts_rule_group_data'));
    }

    #[DataProvider('providePlatforms')]
    public function testEveryRuleBelongsToTheRootRuleGroup(string $platform): void
    {
        $rules = $this->findInserts($this->getLines($platform), 'nglayouts_rule');

        self::assertCount(18, $rules);
        foreach ($rules as $rule) {
            // (id, status, uuid, rule_group_id, ...)
            self::assertMatchesRegularExpression("/ VALUES \\(\\d+,\\d+,'[0-9a-f-]{36}',1,/", $rule);
        }
    }

    /**
     * Loads the Layouts rows of the SQLite data file into an in-memory database with the
     * columns of the layouts-core SQLite schema, and reads them with the queries of the layouts
     * resolver (LayoutResolverQueryHandler::loadRuleGroupData() and matchRules()).
     */
    #[RequiresPhpExtension('pdo_sqlite')]
    public function testLayoutsResolverFindsTheRootRuleGroupAndTheFrontPageRules(): void
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec(<<<'SQL'
            CREATE TABLE nglayouts_rule_group (id integer NOT NULL, status integer NOT NULL, uuid text(36) NOT NULL, depth integer NOT NULL, path text(255) NOT NULL, parent_id integer DEFAULT NULL, name text(255) NOT NULL, description longtext NOT NULL, PRIMARY KEY (id, status), UNIQUE (uuid, status));
            CREATE TABLE nglayouts_rule_group_data (rule_group_id integer NOT NULL, enabled integer NOT NULL, priority integer NOT NULL, PRIMARY KEY (rule_group_id));
            CREATE TABLE nglayouts_rule (id integer NOT NULL, status integer NOT NULL, uuid text(36) NOT NULL, rule_group_id integer NOT NULL, layout_uuid text(36) DEFAULT NULL, description longtext NOT NULL, PRIMARY KEY (id, status), UNIQUE (uuid, status));
            CREATE TABLE nglayouts_rule_data (rule_id integer NOT NULL, enabled integer NOT NULL, priority integer NOT NULL, PRIMARY KEY (rule_id));
            CREATE TABLE nglayouts_rule_target (id integer NOT NULL, status integer NOT NULL, uuid text(36) NOT NULL, rule_id integer NOT NULL, type text(255) NOT NULL, value text, PRIMARY KEY (id, status), UNIQUE (uuid, status));
            CREATE TABLE nglayouts_layout (id integer NOT NULL, status integer NOT NULL, uuid text(36) NOT NULL, type text(255) NOT NULL, name text(255) NOT NULL, description longtext NOT NULL, created integer NOT NULL, modified integer NOT NULL, shared integer NOT NULL, main_locale text(255) NOT NULL, PRIMARY KEY (id, status), UNIQUE (uuid, status));
            SQL);

        $tables = [
            'nglayouts_rule_group', 'nglayouts_rule_group_data', 'nglayouts_rule',
            'nglayouts_rule_data', 'nglayouts_rule_target', 'nglayouts_layout',
        ];
        $lines = $this->getLines('sqlite');
        foreach ($tables as $table) {
            foreach ($this->findInserts($lines, $table) as $insert) {
                $db->exec($insert);
            }
        }

        $ruleGroups = $this->fetchAll(
            $db,
            "SELECT DISTINCT rg.*, rgd.* FROM nglayouts_rule_group rg
               INNER JOIN nglayouts_rule_group_data rgd ON rgd.rule_group_id = rg.id
              WHERE rg.uuid = '" . self::ROOT_UUID . "' AND rg.status = 1",
            PDO::FETCH_ASSOC
        );

        self::assertCount(1, $ruleGroups);
        self::assertSame(1, (int) $ruleGroups[0]['id']);
        self::assertSame(0, (int) $ruleGroups[0]['depth']);
        self::assertSame('/1/', $ruleGroups[0]['path']);
        self::assertNull($ruleGroups[0]['parent_id']);
        self::assertSame('Root', $ruleGroups[0]['name']);
        self::assertSame(1, (int) $ruleGroups[0]['enabled']);

        $matchRules = fn (string $type, string $value): array => $this->fetchAll(
            $db,
            "SELECT r.id, l.name FROM nglayouts_rule r
               INNER JOIN nglayouts_rule_data rd ON rd.rule_id = r.id
               INNER JOIN nglayouts_rule_target rt ON r.id = rt.rule_id AND r.status = rt.status
               INNER JOIN nglayouts_layout l ON l.uuid = r.layout_uuid AND l.status = 1
              WHERE r.rule_group_id = 1 AND rd.enabled = 1 AND r.status = 1
                AND rt.type = '" . $type . "' AND rt.value = '" . $value . "'
              ORDER BY rd.priority DESC",
            PDO::FETCH_KEY_PAIR
        );

        // The catch-all rule of the site ("/") and the rule of the home page (location 385).
        self::assertSame([27 => 'Default Layout'], $matchRules('path_info_prefix', '/'));
        self::assertSame([16 => 'Landing Page / Home'], $matchRules('ibexa_location', '385'));
    }

    /**
     * A new site must not send the messages of its forms, or the mails to its accounts, to somebody else.
     */
    #[DataProvider('providePlatforms')]
    public function testFormsAndAccountsUseExampleAddresses(string $platform): void
    {
        $lines = $this->getLines($platform);
        $rows = $this->findInserts($lines, '(?:ibexa_user|ezuser)');
        self::assertCount(2, $rows);

        $emailFields = array_filter(
            $this->findInserts($lines, '(?:ibexa_content_field|ezcontentobject_attribute)'),
            static fn (string $line): bool => (bool) preg_match("/'(?:ibexa_email|ezemail)'/", $line)
        );
        self::assertNotEmpty($emailFields);

        $domains = [];
        foreach ([...$rows, ...$emailFields] as $row) {
            preg_match_all('/[\w.+-]+@([\w.-]+)/', $row, $matches);
            $domains = [...$domains, ...$matches[1]];
        }

        self::assertSame(['example.com'], array_values(array_unique($domains)));
    }

    /**
     * @return array<mixed>
     */
    private function fetchAll(
        PDO $db,
        string $query,
        int $mode
    ): array {
        $statement = $db->query($query);
        self::assertNotFalse($statement);

        return $statement->fetchAll($mode);
    }

    /**
     * @return list<string>
     */
    private function getLines(string $platform): array
    {
        $file = dirname(__DIR__, 4) . '/data/' . $platform . '/media_data.sql';
        self::assertFileIsReadable($file);

        return explode("\n", (string) file_get_contents($file));
    }

    /**
     * @param list<string> $lines
     *
     * @return array<int, string> the INSERT statements into $table, keyed by line index
     */
    private function findInserts(
        array $lines,
        string $table
    ): array {
        return array_filter(
            $lines,
            static fn (string $line): bool => (bool) preg_match('/^INSERT INTO [`"]' . $table . '[`"] /', $line)
        );
    }

    /**
     * @param list<string> $lines
     */
    private function findFirstInsert(
        array $lines,
        string $table
    ): ?int {
        return array_key_first($this->findInserts($lines, $table));
    }
}
