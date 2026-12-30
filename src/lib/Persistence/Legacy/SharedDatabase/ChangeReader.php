<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;

/**
 * Reads from the shared database what the Exponential kernel leaves behind when it changes something.
 *
 * @internal
 */
class ChangeReader
{
    /** More changed locations than this are not told apart. */
    public const int MAX_LOCATIONS = 900;

    /**
     * Small tables as "kind, text, number, number, number". Exponential records no time for these changes; it gives new
     * IDs to the policies and limitations of a role that is edited. {Text columns} are read as bytes, see asBytes().
     */
    private const array SMALL_TABLES = [
        'ezsection' => "SELECT 'section', {identifier}, id, 0, 0 FROM ezsection",
        'ezsection.name' => "SELECT 'section_name', {name}, id, 0, 0 FROM ezsection",
        'ezcobj_state_group' => "SELECT 'state_group', {identifier}, id, 0, 0 FROM ezcobj_state_group",
        'ezcobj_state_group_language' => "SELECT 'state_group_name', {name}, contentobject_state_group_id, 0, 0 " .
            'FROM ezcobj_state_group_language',
        'ezcobj_state' => "SELECT 'state', {identifier}, id, group_id, priority FROM ezcobj_state",
        'ezcobj_state_language' => "SELECT 'state_name', {name}, contentobject_state_id, 0, 0 FROM ezcobj_state_language",
        'ezcontent_language' => "SELECT 'language', {locale}, id, disabled, 0 FROM ezcontent_language",
        'ezcontent_language.name' => "SELECT 'language_name', {name}, id, 0, 0 FROM ezcontent_language",
        'ezrole' => "SELECT 'role', {name}, id, version, 0 FROM ezrole",
        'ezpolicy' => "SELECT 'policy', '', COUNT(*), MAX(id), SUM(id) FROM ezpolicy",
        'ezpolicy_limitation' => "SELECT 'limitation', '', COUNT(*), MAX(id), SUM(id) FROM ezpolicy_limitation",
        'ezpolicy_limitation_value' => "SELECT 'limitation_value', '', COUNT(*), MAX(id), SUM(id) " .
            'FROM ezpolicy_limitation_value',
        'ezuser_role' => "SELECT 'role_assignment', '', COUNT(*), MAX(id), SUM(id) FROM ezuser_role",
        'ezcontentclass' => "SELECT 'class', '', COUNT(*), MAX(modified), SUM(id) FROM ezcontentclass WHERE version = 0",
        'ezcontentclassgroup' => "SELECT 'class_group', '', COUNT(*), MAX(modified), SUM(id) FROM ezcontentclassgroup",
        'ezcontentclass_classgroup' => "SELECT 'class_in_group', '', COUNT(*), SUM(contentclass_id), SUM(group_id) " .
            'FROM ezcontentclass_classgroup',
        'ezurlwildcard' => "SELECT 'url_wildcard', '', COUNT(*), MAX(id), SUM(id) FROM ezurlwildcard",
        'eztags' => "SELECT 'tag', '', COUNT(*), MAX(modified), SUM(id) FROM eztags",
        'exp_language' => "SELECT 'extra_language', {locale}, id, disabled, 0 FROM exp_language",
        'exp_language.name' => "SELECT 'extra_language_name', {name}, id, 0, 0 FROM exp_language",
        'exp_state_translation' => "SELECT 'extra_state_name', {name}, owner_type, owner_id, language_id " .
            'FROM exp_state_translation',
    ];

    /** Tables that belong to an extension. */
    private const array OPTIONAL_TABLES = ['eztags'];

    /** Only asked where Exponential has more than 62 content languages. The first part of a key is the table. */
    private const array EXTRA_LANGUAGE_TABLES = ['exp_language', 'exp_language.name', 'exp_state_translation'];

    /**
     * Name of the ID and what is added up, of the values Exponential changes without leaving a trace. The remainder
     * keeps the sum small enough for an integer.
     */
    private const array SUMS = [
        'ezcontentobject' => ['id', '(%s * (section_id + 1))'],
        'ezcobj_state_link' => ['contentobject_id', '(%s * (contentobject_state_id + 1))'],
        'ezcontentobject_tree' => ['node_id', '(%s * (COALESCE(main_node_id, 0) + 3 * parent_node_id + 1))'],
    ];

    private const string SUM_DIVISOR = '1000003';

    /** @var Connection */
    private $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /**
     * Whether a query would become part of a transaction, which a failure could end.
     */
    public function isInTransaction(): bool
    {
        return $this->connection->isTransactionActive();
    }

    /**
     * Tells apart the databases one project may use, without giving anything away.
     */
    public function getDatabaseId(): string
    {
        return hash('sha256', serialize(array_intersect_key(
            $this->connection->getParams(),
            array_flip(['host', 'port', 'unix_socket', 'dbname', 'path'])
        )));
    }

    /**
     * @return string[] the optional tables this database has
     */
    public function findOptionalTables(bool $hasExtraLanguages = false): array
    {
        $tables = array_merge(self::OPTIONAL_TABLES, $hasExtraLanguages ? self::EXTRA_LANGUAGE_TABLES : []);

        return array_values(array_filter($tables, function (string $table): bool {
            return ExponentialDatabase::hasTables($this->connection, [explode('.', $table)[0]]);
        }));
    }

    /**
     * Time of the latest change of a location, not counting the ones after the given time.
     */
    public function findLatestTime(int $notAfter): int
    {
        return (int)$this->connection->fetchOne(
            'SELECT MAX(modified_subnode) FROM ezcontentobject_tree WHERE modified_subnode <= ?',
            [$notAfter]
        );
    }

    /**
     * One statement: the locations changed after a time, the newest first, and the state of the small tables.
     *
     * @param string[] $optionalTables
     *
     * @return array{locations: array<int, array{content: int, path: string, time: int}>, small: string, alias: int}
     */
    public function readChanges(
        int $after,
        array $optionalTables
    ): array {
        $tables = array_diff_key(self::SMALL_TABLES, array_flip(array_diff(
            array_merge(self::OPTIONAL_TABLES, self::EXTRA_LANGUAGE_TABLES),
            $optionalTables
        )));
        $locationsQuery = $this->connection->getDatabasePlatform()->modifyLimitQuery(
            'SELECT \'location\' AS kind, {path_string} AS t, node_id AS a, contentobject_id AS b, ' .
            'modified_subnode AS c FROM ezcontentobject_tree WHERE modified_subnode > ' . $after .
            ' ORDER BY modified_subnode DESC',
            self::MAX_LOCATIONS + 1
        );
        $rows = $this->connection->fetchAllNumeric($this->asBytes(
            'SELECT * FROM (' . $locationsQuery . ') changed' .
            ' UNION ALL SELECT \'alias\', \'\', MAX(id), 0, 0 FROM ezurlalias_ml_incr UNION ALL ' .
            implode(' UNION ALL ', $tables)
        ));

        $locations = [];
        $small = [];
        $alias = 0;
        foreach ($rows as [$kind, $text, $a, $b, $c]) {
            if ($kind === 'location') {
                $locations[(int)$a] = ['content' => (int)$b, 'path' => (string)$text, 'time' => (int)$c];
            } elseif ($kind === 'alias') {
                $alias = (int)$a;
            } else {
                $small[] = implode("\t", [$kind, $text, $a, $b, $c]);
            }
        }
        sort($small);

        return ['locations' => $locations, 'small' => hash('sha256', implode("\n", $small)), 'alias' => $alias];
    }

    /**
     * Databases that were upgraded over the years have tables with different character sets and collations. MySQL and
     * MariaDB refuse a UNION of their texts, but not of their bytes.
     */
    private function asBytes(string $sql): string
    {
        $isMySql = $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;

        return (string)preg_replace('/\{(\w+)\}/', $isMySql ? 'CAST($1 AS BINARY)' : '$1', $sql);
    }

    /**
     * Content the given content is related to, also in earlier versions.
     *
     * @param int[] $contentIds
     *
     * @return int[]
     */
    public function findRelatedContent(array $contentIds): array
    {
        return array_map('intval', $this->connection->fetchFirstColumn(
            'SELECT DISTINCT to_contentobject_id FROM ezcontentobject_link WHERE from_contentobject_id IN (?)',
            [$contentIds],
            [ArrayParameterType::INTEGER]
        ));
    }

    /**
     * Adds up sections, states and main locations. What was created since the last time is left out of the first sum, to
     * compare it with the second one of the last time.
     *
     * @param array<string, int> $lastIds highest IDs of the last time by table
     *
     * @return array<string, array{last: int, known: string, all: string}>
     */
    public function readSums(array $lastIds): array
    {
        $platform = $this->connection->getDatabasePlatform();
        // These two calculate with 64 bits, the others in the type of the columns
        $isWide = $platform instanceof AbstractMySQLPlatform || $platform instanceof SQLitePlatform;
        $wideType = $platform->getBigIntTypeDeclarationSQL([]);
        $sums = [];
        foreach (self::SUMS as $table => [$id, $value]) {
            $value = $platform->getModExpression(
                sprintf($value, $isWide ? $id : "CAST($id AS $wideType)"),
                self::SUM_DIVISOR
            );
            $lastId = $lastIds[$table] ?? 0;
            $row = $this->connection->fetchNumeric(
                "SELECT MAX($id), SUM(CASE WHEN $id <= $lastId THEN 1 ELSE 0 END), " .
                "SUM(CASE WHEN $id <= $lastId THEN $value ELSE 0 END), COUNT(*), SUM($value) FROM $table"
            ) ?: [0, 0, 0, 0, 0];
            $sums[$table] = [
                'last' => (int)$row[0],
                'known' => (int)$row[1] . '/' . (int)$row[2],
                'all' => (int)$row[3] . '/' . (int)$row[4],
            ];
        }

        return $sums;
    }
}
