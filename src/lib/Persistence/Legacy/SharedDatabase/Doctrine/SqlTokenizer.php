<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine;

use Ibexa\Contracts\DoctrineSchema\Database\Capabilities\SqlLexicalRules;

/**
 * Splits a statement into texts, comments, parameters, names and everything else, by the rules of the database.
 *
 * @internal
 */
final readonly class SqlTokenizer
{
    public const string NAME = 'name';
    public const string QUOTED_NAME = 'quoted';
    public const string TEXT = 'text';
    public const string SPACE = 'space';
    public const string PARAMETER = 'parameter';
    public const string OTHER = 'other';

    private string $pattern;

    public function __construct(SqlLexicalRules $rules)
    {
        $this->pattern = self::getPattern($rules);
    }

    /**
     * @return list<array{string, string}>|null type and text of each token; null when the statement cannot be read
     */
    public function tokenize(string $sql): ?array
    {
        if (preg_match_all($this->pattern, $sql, $matches, PREG_SET_ORDER) === false) {
            return null;
        }

        $tokens = [];
        $length = 0;
        foreach ($matches as $match) {
            $tokens[] = [$match['MARK'], $match[0]];
            $length += strlen($match[0]);
        }

        return $length === strlen($sql) ? $tokens : null;
    }

    private static function getPattern(SqlLexicalRules $rules): string
    {
        $comment = $rules->nestedComments
            ? '(?<comment>/\*(?:[^*/]++|\*(?!/)|/(?!\*)|(?&comment))*+\*/)'
            : '/\*(?:[^*]++|\*(?!/))*+\*/';
        $spaces = ['\s++', '--[^\n]*+', $comment];
        if ($rules->hashComments) {
            $spaces[] = '#[^\n]*+';
        }

        $prefixedTexts = [];
        if ($rules->alternativeQuotes) {
            $prefixedTexts[] = "[nN]?[qQ]'(?:\\[.*?\\]|\\{.*?\\}|\\(.*?\\)|<.*?>|(?<delimiter>[^\\s\\[{(<]).*?\\k<delimiter>)'";
        }
        if ($rules->escapeStrings) {
            $prefixedTexts[] = "[eE]'(?:[^'\\\\]++|\\\\.|'')*+'";
        }
        $texts = [];
        if ($rules->dollarQuotes) {
            $texts[] = '(?<tag>\$(?:[A-Za-z_]\w*+)?\$).*?\k<tag>';
        }
        foreach ($rules->stringQuotes as $quote) {
            $texts[] = self::getQuotedPattern($quote, $quote, $rules->backslashEscapes);
        }

        $quotedNames = [];
        foreach ($rules->identifierQuotes as $open => $close) {
            $quotedNames[] = self::getQuotedPattern((string)$open, $close, false);
        }

        // In the order in which they have to be tried: E'...' and q'[...]' begin like a name
        $patterns = [
            [self::TEXT, $prefixedTexts],
            [self::NAME, ['[A-Za-z_\x80-\xff][\w$\x80-\xff]*+']],
            [self::SPACE, $spaces],
            [self::OTHER, ['[.,()=*;]', '\d[\w.]*+']],
            [self::PARAMETER, ['\?', '::', '[:@]++\w++']],
            [self::QUOTED_NAME, $quotedNames],
            [self::TEXT, $texts],
            [self::OTHER, ['.']],
        ];
        $alternatives = [];
        foreach ($patterns as [$type, $typePatterns]) {
            if ($typePatterns !== []) {
                $alternatives[] = '(?:' . implode('|', $typePatterns) . ')(*MARK:' . $type . ')';
            }
        }

        return '~\G(?:' . implode('|', $alternatives) . ')~s';
    }

    private static function getQuotedPattern(
        string $open,
        string $close,
        bool $backslashEscapes
    ): string {
        $end = preg_quote($close, '~');

        return preg_quote($open, '~')
            . '(?:[^' . $end . ($backslashEscapes ? '\\\\' : '') . ']++|' . $end . $end
            . ($backslashEscapes ? '|\\\\.' : '') . ')*+' . $end;
    }
}
