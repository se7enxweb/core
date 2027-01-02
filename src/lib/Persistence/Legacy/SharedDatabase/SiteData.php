<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase;

/**
 * Reads what Exponential and the platform note about the database itself, for example their versions.
 *
 * @internal
 */
interface SiteData
{
    /**
     * @return string|null null when there is no such entry, or no table for the entries
     *
     * @throws MissingRightException if the database user is not allowed to read the table
     */
    public function getValue(string $name): ?string;

    /**
     * Adds the entry, or gives it another value.
     */
    public function setValue(
        string $name,
        string $value
    ): void;

    /**
     * The same with a single statement, for a value that several processes may write at once: the last one stays. The value
     * must differ from the stored one. Not for use within a transaction, which a failed statement can end.
     */
    public function replaceValue(
        string $name,
        string $value
    ): void;

    /**
     * Tells databases apart, without anything secret.
     */
    public function getDatabaseId(): string;
}
