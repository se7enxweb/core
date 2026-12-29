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
     * @return string|null null when there is no such entry
     */
    public function getValue(string $name): ?string;

    /**
     * Tells databases apart, without anything secret.
     */
    public function getDatabaseId(): string;
}
