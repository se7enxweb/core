<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Doctrine;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;

/**
 * Makes a text safe for the pattern of a LIKE condition.
 *
 * Databases do not agree on how "%" and "_" are escaped: MySQL and PostgreSQL take a backslash unless told otherwise,
 * SQLite, Oracle and SQL Server know no escape character of their own. The condition therefore has to name it, always
 * pass {@see LikePattern::ESCAPE} together with a pattern of this class. SQL Server reads "[" as the start of a set of
 * characters, and Oracle takes the escape character in front of a wildcard only, so the pattern depends on the platform:
 *
 * ```
 * $pattern = LikePattern::escape($login, $connection->getDatabasePlatform()) . '%';
 * $expr->like('login', $query->createNamedParameter($pattern), LikePattern::ESCAPE)
 * ```
 *
 * The character is not the backslash, as MySQL already reads that one as an escape inside a quoted text.
 */
final class LikePattern
{
    /**
     * The escape character as an SQL text, for the third argument of the "like" and "notLike" expressions.
     */
    public const string ESCAPE = "'!'";

    /**
     * Returns the pattern that matches exactly the given text.
     */
    public static function escape(
        string $text,
        AbstractPlatform $platform
    ): string {
        $characters = ['!' => '!!', '%' => '!%', '_' => '!_'];
        if ($platform instanceof SQLServerPlatform) {
            $characters['['] = '![';
        }

        return strtr($text, $characters);
    }

    /**
     * Returns the pattern for a text in which "*" stands for any characters, and everything else for itself.
     */
    public static function fromWildcards(
        string $text,
        AbstractPlatform $platform
    ): string {
        return str_replace('*', '%', self::escape($text, $platform));
    }
}
