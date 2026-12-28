<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine;

use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\SqlLexicalRules;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExponentialNames;

/**
 * Gives a statement of the platform the names of tables and columns a database of Exponential has.
 *
 * "SELECT t.status FROM ibexa_content_type t" becomes "SELECT t.version AS status FROM ezcontentclass t". Only names are
 * replaced. Texts, comments and parameters stay as they are, whatever they contain, and so does a statement that names
 * none of the renamed tables, one with the names of Exponential among them.
 *
 * It reads the structure of a statement as far as a column needs it: "status" is another column in "ibexa_content"
 * than in "ibexa_content_type". It knows no database; {@see SqlLexicalRules} tells how one writes texts and names.
 *
 * @internal
 */
final class SqlTranslator
{
    private const int MAX_REMEMBERED = 500;

    /** Every renamed table begins with it; the columns of others have no other name */
    private const string TABLE_PREFIX = 'ibexa_';

    private readonly SqlTokenizer $tokenizer;

    /** @var array<string, string> */
    private readonly array $tables;

    /** @var array<string, true> every column that has another name in some table */
    private readonly array $columns;

    /** @var array<string, TranslatedSql> */
    private array $remembered = [];

    public function __construct(
        private readonly ExponentialNames $names,
        SqlLexicalRules $rules
    ) {
        $this->tokenizer = new SqlTokenizer($rules);
        $this->tables = $names->getTables();
        $columns = [];
        foreach (array_keys($this->tables) as $table) {
            $columns += array_fill_keys(array_keys($names->getRenamedColumns($table)), true);
        }
        $this->columns = $columns;
    }

    public function translate(string $sql): TranslatedSql
    {
        if (stripos($sql, self::TABLE_PREFIX) === false) {
            return new TranslatedSql($sql);
        }
        if (isset($this->remembered[$sql])) {
            return $this->remembered[$sql];
        }

        $translated = $this->translateNames($sql);
        if (count($this->remembered) >= self::MAX_REMEMBERED) {
            // Statements with long lists of numbers are all different and would fill the memory of a worker
            $this->remembered = [];
        }

        return $this->remembered[$sql] = $translated;
    }

    private function translateNames(string $sql): TranslatedSql
    {
        $tokens = $this->tokenizer->tokenize($sql);
        if ($tokens === null) {
            return new TranslatedSql($sql);
        }

        $structure = (new SqlStructureReader($tokens, $this->tables, $this->columns))->read();

        foreach ($structure->tables as $position => $table) {
            $tokens[$position][1] = self::replaceName($tokens[$position], $this->tables[$table]);
        }
        foreach ($structure->qualifiers as [$position, $scope, $table]) {
            if (!$scope->isTableAlias($table)) {
                $tokens[$position][1] = self::replaceName($tokens[$position], $this->tables[$table]);
            }
        }
        foreach ($structure->columns as [$position, $scope, $column, $qualifier, $isSelected]) {
            $storedColumn = $scope->findStoredColumn($this->names, $column, $qualifier);
            if ($storedColumn === null) {
                continue;
            }
            $name = $tokens[$position][1];
            $tokens[$position][1] = self::replaceName($tokens[$position], $storedColumn)
                // The result, and a query around this one, keep the name of the platform
                . ($isSelected ? ' AS ' . $name : '');
        }

        $resultNames = [];
        foreach ($structure->outermost as $scope) {
            $resultNames += $scope->getStarColumns($this->names);
        }

        return new TranslatedSql(implode('', array_column($tokens, 1)), $resultNames);
    }

    /**
     * @param array{string, string} $token
     */
    private static function replaceName(
        array $token,
        string $name
    ): string {
        [$type, $text] = $token;

        return $type === SqlTokenizer::QUOTED_NAME ? $text[0] . $name . $text[-1] : $name;
    }
}
