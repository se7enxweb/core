<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\SharedDatabase\Doctrine;

use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\SqlLexicalRules;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\SqlTranslator;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SqlTranslator::class)]
final class SqlTranslatorTest extends TestCase
{
    /**
     * @param array<string, string> $resultNames
     */
    #[DataProvider('provideStatements')]
    public function testTranslate(
        string $database,
        string $sql,
        string $expectedSql,
        array $resultNames = []
    ): void {
        $translator = new SqlTranslator(new ExponentialNames(), self::getRules($database));

        $translated = $translator->translate($sql);

        self::assertSame($expectedSql, $translated->sql);
        self::assertSame($resultNames, $translated->resultNames);
        self::assertSame($translated, $translator->translate($sql), 'A statement is translated once');
    }

    private static function getRules(string $database): SqlLexicalRules
    {
        return match ($database) {
            'PostgreSQL' => new SqlLexicalRules(escapeStrings: true, dollarQuotes: true, nestedComments: true),
            'MySQL' => new SqlLexicalRules(["'", '"'], ['`' => '`'], backslashEscapes: true, hashComments: true),
            'Oracle' => new SqlLexicalRules(alternativeQuotes: true),
            default => self::fail('No rules for ' . $database),
        };
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3?: array<string, string>}>
     */
    public static function provideStatements(): iterable
    {
        yield 'columns with an alias of the table' => [
            'PostgreSQL',
            'SELECT t.status, t.id FROM ibexa_content_type t WHERE t.status = :status AND content_type_id = 3',
            'SELECT t.version AS status, t.id FROM ezcontentclass t WHERE t.version = :status AND content_type_id = 3',
        ];
        yield 'next value of a sequence' => [
            'PostgreSQL',
            "INSERT INTO ibexa_url_alias_ml_incr (id) VALUES (NEXTVAL('ibexa_url_alias_ml_incr_id_seq'))",
            "INSERT INTO ezurlalias_ml_incr (id) VALUES (NEXTVAL('ezurlalias_ml_incr_id_seq'))",
        ];
        yield 'value of a sequence, whose table begins like another one' => [
            'PostgreSQL',
            "SELECT setval( 'ibexa_content_type_id_seq', MAX(\"id\")) FROM \"ibexa_content_type\"",
            "SELECT setval( 'ezcontentclass_id_seq', MAX(\"id\")) FROM \"ezcontentclass\"",
        ];
        yield 'sequence of a table without another name' => [
            'PostgreSQL',
            "SELECT currval('ibexa_unknown_id_seq'), 'ibexa_content_id_seq' FROM ibexa_content",
            "SELECT currval('ibexa_unknown_id_seq'), 'ibexa_content_id_seq' FROM ezcontentobject",
        ];
        yield 'sequence that is written as a name' => [
            'Oracle',
            'SELECT ibexa_content_id_seq.NEXTVAL FROM dual',
            'SELECT ezcontentobject_id_seq.NEXTVAL FROM dual',
        ];
        yield 'star of a table with a renamed column' => [
            'PostgreSQL',
            'SELECT * FROM ibexa_content_type WHERE status = ?',
            'SELECT * FROM ezcontentclass WHERE version = ?',
            ['version' => 'status'],
        ];
        yield 'star of one of two tables' => [
            'PostgreSQL',
            'SELECT c.*, t.main_node_id AS x FROM ibexa_content c, ibexa_content_type t WHERE c.status = 1 AND t.status = 0 AND c.content_type_id = t.id',
            'SELECT c.*, t.main_node_id AS x FROM ezcontentobject c, ezcontentclass t WHERE c.status = 1 AND t.version = 0 AND c.contentclass_id = t.id',
            ['contentclass_id' => 'content_type_id'],
        ];
        yield 'column of the same name in another table, quoted names, schema' => [
            'PostgreSQL',
            'SELECT c.status AS status, t.status AS t_status FROM "ibexa_content" c INNER JOIN "public"."ibexa_content_type" t ON t.id = c.content_type_id ORDER BY status',
            'SELECT c.status AS status, t.version AS t_status FROM "ezcontentobject" c INNER JOIN "public"."ezcontentclass" t ON t.id = c.contentclass_id ORDER BY status',
        ];
        yield 'derived table with a named column' => [
            'PostgreSQL',
            'SELECT x.content_type_id FROM (SELECT c.content_type_id, COUNT(*) status FROM ibexa_content c GROUP BY c.content_type_id) x',
            'SELECT x.content_type_id FROM (SELECT c.contentclass_id AS content_type_id, COUNT(*) status FROM ezcontentobject c GROUP BY c.contentclass_id) x',
        ];
        yield 'derived tables with stars' => [
            'PostgreSQL',
            'SELECT x.content_type_id, y.status FROM (SELECT * FROM ibexa_content) x JOIN (SELECT t.* FROM ibexa_content_type t) AS y ON y.id = x.content_type_id',
            'SELECT x.contentclass_id AS content_type_id, y.version AS status FROM (SELECT * FROM ezcontentobject) x JOIN (SELECT t.* FROM ezcontentclass t) AS y ON y.id = x.contentclass_id',
        ];
        yield 'subquery with a table of its own, unqualified column of the outer one' => [
            'PostgreSQL',
            'SELECT id FROM ibexa_content WHERE content_type_id IN (SELECT content_type_id FROM ibexa_content_type_group_assignment WHERE content_type_status = 0) AND status = 1',
            'SELECT id FROM ezcontentobject WHERE contentclass_id IN (SELECT contentclass_id AS content_type_id FROM ezcontentclass_classgroup WHERE contentclass_version = 0) AND status = 1',
        ];
        yield 'correlated subquery' => [
            'PostgreSQL',
            'SELECT id FROM ibexa_content c WHERE EXISTS (SELECT 1 FROM ibexa_content_type t WHERE t.id = c.content_type_id AND status = 0)',
            'SELECT id FROM ezcontentobject c WHERE EXISTS (SELECT 1 FROM ezcontentclass t WHERE t.id = c.contentclass_id AND version = 0)',
        ];
        yield 'names as text and in comments' => [
            'PostgreSQL',
            'SELECT \'ibexa_content status\', \'it\'\'s ibexa_user\', E\'a\\\'ibexa_url\', $$ibexa_url$$, "status" FROM ibexa_content_type -- ibexa_user status',
            'SELECT \'ibexa_content status\', \'it\'\'s ibexa_user\', E\'a\\\'ibexa_url\', $$ibexa_url$$, "version" AS "status" FROM ezcontentclass -- ibexa_user status',
        ];
        yield 'names as text and in comments on MySQL' => [
            'MySQL',
            'SELECT \'a\\\'ibexa_content\', "ibexa_user \\" ibexa_url", `status` FROM `ibexa_content_type` # ibexa_user',
            'SELECT \'a\\\'ibexa_content\', "ibexa_user \\" ibexa_url", `version` AS `status` FROM `ezcontentclass` # ibexa_user',
        ];
        yield 'names as text on Oracle' => [
            'Oracle',
            'SELECT q\'[it\'s ibexa_user]\' FROM ibexa_content',
            'SELECT q\'[it\'s ibexa_user]\' FROM ezcontentobject',
        ];
        yield 'INSERT' => [
            'PostgreSQL',
            'INSERT INTO ibexa_content_type_name (content_type_id, content_type_status, name) VALUES (?, ?, \'ibexa_user\')',
            'INSERT INTO ezcontentclass_name (contentclass_id, contentclass_version, name) VALUES (?, ?, \'ibexa_user\')',
        ];
        yield 'INSERT ... SELECT' => [
            'PostgreSQL',
            'INSERT INTO ibexa_content_type_field_definition_ml (content_type_field_definition_id, status) SELECT id, status FROM ibexa_content_type_field_definition WHERE content_type_id = 4 AND status = 1',
            'INSERT INTO ezcontentclass_attribute_ml (contentclass_attribute_id, version) SELECT id, version AS status FROM ezcontentclass_attribute WHERE contentclass_id = 4 AND version = 1',
        ];
        yield 'INSERT ... SELECT from a table with a column of the same name, ON DUPLICATE KEY' => [
            'MySQL',
            'INSERT INTO ibexa_content_type (id, status) SELECT id, status FROM ibexa_content ON DUPLICATE KEY UPDATE status = VALUES(status)',
            'INSERT INTO ezcontentclass (id, version) SELECT id, status FROM ezcontentobject ON DUPLICATE KEY UPDATE version = VALUES(version)',
        ];
        yield 'ON CONFLICT and RETURNING' => [
            'PostgreSQL',
            'INSERT INTO ibexa_content_type (id, status) VALUES (1, 2) ON CONFLICT (id, status) DO UPDATE SET status = 1 RETURNING status',
            'INSERT INTO ezcontentclass (id, version) VALUES (1, 2) ON CONFLICT (id, version) DO UPDATE SET version = 1 RETURNING version AS status',
        ];
        yield 'UPDATE' => [
            'PostgreSQL',
            'UPDATE ibexa_content_type SET status = 1, name = \'status\' WHERE id = 3 AND status = 0',
            'UPDATE ezcontentclass SET version = 1, name = \'status\' WHERE id = 3 AND version = 0',
        ];
        yield 'UPDATE of two tables' => [
            'MySQL',
            'UPDATE ibexa_content c, ibexa_content_type t SET c.status = t.status WHERE c.content_type_id = t.id',
            'UPDATE ezcontentobject c, ezcontentclass t SET c.status = t.version WHERE c.contentclass_id = t.id',
        ];
        yield 'DELETE' => [
            'PostgreSQL',
            'DELETE FROM ibexa_search_object_word_link WHERE content_type_field_definition_id = 3',
            'DELETE FROM ezsearch_object_word_link WHERE contentclass_attribute_id = 3',
        ];
        yield 'name of the table instead of an alias' => [
            'PostgreSQL',
            'SELECT ibexa_content.content_type_id, ibexa_content_type.status FROM ibexa_content INNER JOIN ibexa_content_type ON ibexa_content_type.id = ibexa_content.content_type_id',
            'SELECT ezcontentobject.contentclass_id AS content_type_id, ezcontentclass.version AS status FROM ezcontentobject INNER JOIN ezcontentclass ON ezcontentclass.id = ezcontentobject.contentclass_id',
        ];
        yield 'name of a table as alias' => [
            'PostgreSQL',
            'SELECT ibexa_user.id FROM ibexa_content ibexa_user',
            'SELECT ibexa_user.id FROM ezcontentobject ibexa_user',
        ];
        yield 'UNION' => [
            'PostgreSQL',
            'SELECT content_type_id FROM ibexa_content UNION ALL SELECT content_type_id FROM ibexa_content_type_name',
            'SELECT contentclass_id AS content_type_id FROM ezcontentobject UNION ALL SELECT contentclass_id AS content_type_id FROM ezcontentclass_name',
        ];
        yield 'functions and expressions' => [
            'PostgreSQL',
            'SELECT COUNT(DISTINCT c.content_type_id), MAX(t.status), status + 1 FROM ibexa_content_type t JOIN ibexa_content_name c USING (id) FOR UPDATE',
            'SELECT COUNT(DISTINCT c.content_type_id), MAX(t.version), version + 1 FROM ezcontentclass t JOIN ezcontentobject_name c USING (id) FOR UPDATE',
        ];
        yield 'FROM that is no clause' => [
            'PostgreSQL',
            'SELECT SUBSTRING(name FROM 2), a IS DISTINCT FROM status FROM ibexa_content_type',
            'SELECT SUBSTRING(name FROM 2), a IS DISTINCT FROM version FROM ezcontentclass',
        ];
        yield 'CREATE TABLE' => [
            'PostgreSQL',
            'CREATE TABLE ibexa_content_type (id INT, status INT NOT NULL, PRIMARY KEY (id, status))',
            'CREATE TABLE ezcontentclass (id INT, version INT NOT NULL, PRIMARY KEY (id, version))',
        ];
        yield 'CREATE INDEX' => [
            'PostgreSQL',
            'CREATE INDEX ibexa_ct_status ON ibexa_content_type (status)',
            'CREATE INDEX ibexa_ct_status ON ezcontentclass (version)',
        ];
        yield 'foreign key' => [
            'PostgreSQL',
            'ALTER TABLE x ADD CONSTRAINT fk FOREIGN KEY (content_type_id, status) REFERENCES ibexa_content_type (id, status) ON DELETE CASCADE',
            'ALTER TABLE x ADD CONSTRAINT fk FOREIGN KEY (content_type_id, status) REFERENCES ezcontentclass (id, version) ON DELETE CASCADE',
        ];
        yield 'CHANGE of a column' => [
            'MySQL',
            'ALTER TABLE ibexa_content_type CHANGE status status INT NOT NULL',
            'ALTER TABLE ezcontentclass CHANGE version version INT NOT NULL',
        ];
        yield 'rename of a table of Exponential' => [
            'PostgreSQL',
            'ALTER TABLE ezbinaryfile RENAME TO ibexa_binary_file',
            'ALTER TABLE ezbinaryfile RENAME TO ezbinaryfile',
        ];
        yield 'DROP TABLE' => [
            'PostgreSQL',
            'DROP TABLE IF EXISTS ibexa_url',
            'DROP TABLE IF EXISTS ezurl',
        ];
        yield 'TRUNCATE' => [
            'PostgreSQL',
            'TRUNCATE TABLE ibexa_url_alias_ml_incr',
            'TRUNCATE TABLE ezurlalias_ml_incr',
        ];
        yield 'names of Exponential' => [
            'PostgreSQL',
            'SELECT ezcontentobject.id, \'ibexa_x\' FROM ezcontentobject',
            'SELECT ezcontentobject.id, \'ibexa_x\' FROM ezcontentobject',
        ];
        yield 'common table expression' => [
            'PostgreSQL',
            'WITH RECURSIVE x AS (SELECT node_id FROM ibexa_content_tree) SELECT status FROM ibexa_content_type t JOIN x ON x.node_id = t.id',
            'WITH RECURSIVE x AS (SELECT node_id FROM ezcontentobject_tree) SELECT version AS status FROM ezcontentclass t JOIN x ON x.node_id = t.id',
        ];
        yield 'PostgreSQL operators' => [
            'PostgreSQL',
            'SELECT f.data::text, a[1] FROM ibexa_content_type f WHERE f.status=1',
            'SELECT f.data::text, a[1] FROM ezcontentclass f WHERE f.version=1',
        ];
        yield 'two aliases of a column' => [
            'PostgreSQL',
            'SELECT DISTINCT t.status s, t.status FROM ibexa_content_type AS t',
            'SELECT DISTINCT t.version s, t.version AS status FROM ezcontentclass AS t',
        ];
        yield 'CASE and HAVING' => [
            'PostgreSQL',
            'SELECT CASE WHEN status = 0 THEN 1 ELSE status END AS status FROM ibexa_content_type HAVING status > 1',
            'SELECT CASE WHEN version = 0 THEN 1 ELSE version END AS status FROM ezcontentclass HAVING status > 1',
        ];
        yield 'subquery with a column of the same name in both tables' => [
            'PostgreSQL',
            'SELECT id FROM ibexa_content_type t WHERE id IN (SELECT content_type_id FROM ibexa_content WHERE status = 1 AND content_type_id = 1) AND status = 0',
            'SELECT id FROM ezcontentclass t WHERE id IN (SELECT contentclass_id AS content_type_id FROM ezcontentobject WHERE status = 1 AND contentclass_id = 1) AND version = 0',
        ];
        yield 'subquery with a table of another package' => [
            'PostgreSQL',
            'SELECT id FROM ibexa_content_type t WHERE id IN (SELECT x FROM acme WHERE status = 1)',
            'SELECT id FROM ezcontentclass t WHERE id IN (SELECT x FROM acme WHERE status = 1)',
        ];
    }
}
