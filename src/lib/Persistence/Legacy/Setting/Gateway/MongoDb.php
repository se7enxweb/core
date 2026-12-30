<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Setting\Gateway;

use Ibexa\Contracts\Core\Persistence\Setting\Handler;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\Setting\Gateway;

/**
 * @internal Gateway implementation is considered internal. Use Persistence Setting Handler instead.
 *
 * @see Handler
 */
final class MongoDb extends Gateway
{
    public function __construct(private readonly Storage $storage) {}

    public function insertSetting(
        string $group,
        string $identifier,
        string $serializedValue
    ): int {
        return (int)$this->storage->insert(
            self::SETTING_TABLE,
            ['group' => $group, 'identifier' => $identifier, 'value' => $serializedValue]
        );
    }

    public function updateSetting(
        string $group,
        string $identifier,
        string $serializedValue
    ): void {
        $this->storage->update(
            self::SETTING_TABLE,
            ['group' => $group, 'identifier' => $identifier],
            ['value' => $serializedValue]
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function loadSetting(
        string $group,
        string $identifier
    ): ?array {
        return $this->findSetting(['group' => $group, 'identifier' => $identifier]);
    }

    /**
     * @return array<string, mixed>
     */
    public function loadSettingById(int $id): ?array
    {
        return $this->findSetting(['id' => $id]);
    }

    public function deleteSetting(
        string $group,
        string $identifier
    ): void {
        $this->storage->delete(self::SETTING_TABLE, ['group' => $group, 'identifier' => $identifier]);
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return array<string, mixed>|null
     */
    private function findSetting(array $filter): ?array
    {
        return $this->storage->findColumns(self::SETTING_TABLE, ['group', 'identifier', 'value'], $filter)[0] ?? null;
    }
}
