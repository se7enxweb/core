<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Doctrine;

use Doctrine\DBAL\Schema\AbstractAsset;

/**
 * Leaves tables and sequences out of what Doctrine reads from a database, from {@see hide()} to {@see showAll()}.
 *
 * It has no dependencies: the connections need it before anything can use them.
 *
 * @internal
 */
final class PlatformTablesFilter
{
    /** @var array<string, true>|null */
    private ?array $hiddenNames = null;

    /**
     * @param string[] $names of tables and sequences
     */
    public function hide(array $names): void
    {
        $this->hiddenNames = array_fill_keys(array_map(strtolower(...), $names), true);
    }

    public function showAll(): void
    {
        $this->hiddenNames = null;
    }

    public function isActive(): bool
    {
        return $this->hiddenNames !== null;
    }

    /**
     * @param string|AbstractAsset<*> $asset
     */
    public function __invoke(string | AbstractAsset $asset): bool
    {
        if ($this->hiddenNames === null) {
            return true;
        }
        $name = $asset instanceof AbstractAsset ? $asset->getName() : $asset;

        return !isset($this->hiddenNames[strtolower(trim($name, '"`[]'))]);
    }
}
