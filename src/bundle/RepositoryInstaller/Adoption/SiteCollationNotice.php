<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Adoption;

use Ibexa\Contracts\DoctrineSchema\Database\Collation\TableCollation;

/**
 * Tells which collation new tables get when it is not the one of the options for new tables.
 *
 * @internal
 */
final class SiteCollationNotice
{
    private function __construct() {}

    /**
     * @param array<string, mixed> $tableOptions the options for new tables, where projects write "collation" or "collate"
     *
     * @return string|null null when the options say the same as the site, or nothing
     */
    public static function get(
        TableCollation $siteCollation,
        array $tableOptions
    ): ?string {
        $charset = $tableOptions['charset'] ?? $siteCollation->charset;
        $collation = $tableOptions['collation'] ?? $tableOptions['collate'] ?? null;
        if ($charset === $siteCollation->charset && in_array($collation, [null, $siteCollation->collation], true)) {
            return null;
        }

        return sprintf(
            'The new tables get the collation %s, which is the one of the content table. '
            . 'The options for new tables would have given %s.',
            $siteCollation->collation,
            implode(' ', array_filter([$charset, $collation], is_string(...)))
        );
    }
}
