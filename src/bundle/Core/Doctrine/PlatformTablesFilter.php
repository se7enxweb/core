<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Doctrine;

use Doctrine\DBAL\Schema\AbstractAsset;

/**
 * Leaves tables and sequences out of what Doctrine reads from a database, from {@see hide()} or {@see showOnly()} to
 * {@see showAll()}.
 *
 * It has no dependencies: the connections need it before anything can use them.
 *
 * @internal
 */
final class PlatformTablesFilter
{
    /** @var array<string, true>|null */
    private ?array $hiddenNames = null;

    /** @var array<string, true>|null */
    private ?array $shownNames = null;

    /**
     * @param string[] $names of tables and sequences
     */
    public function hide(array $names): void
    {
        $this->showAll();
        $this->hiddenNames = array_fill_keys(array_map(strtolower(...), $names), true);
    }

    /**
     * @param string[] $names of tables and sequences, all others are left out
     */
    public function showOnly(array $names): void
    {
        $this->showAll();
        $this->shownNames = array_fill_keys(array_map(strtolower(...), $names), true);
    }

    public function showAll(): void
    {
        $this->hiddenNames = null;
        $this->shownNames = null;
    }

    /**
     * True from {@see hide()} on, for the commands that compare the tables of the project.
     */
    public function isActive(): bool
    {
        return $this->hiddenNames !== null;
    }

    /**
     * @param string|AbstractAsset<*> $asset
     */
    public function __invoke(string | AbstractAsset $asset): bool
    {
        if ($this->hiddenNames === null && $this->shownNames === null) {
            return true;
        }
        $name = strtolower(trim($asset instanceof AbstractAsset ? $asset->getName() : $asset, '"`[]'));

        return $this->shownNames !== null ? isset($this->shownNames[$name]) : !isset($this->hiddenNames[$name]);
    }
}
