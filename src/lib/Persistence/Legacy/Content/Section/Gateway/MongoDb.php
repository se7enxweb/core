<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\Section\Gateway;

use Ibexa\Contracts\Core\Persistence\Content\Section\Handler;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Section\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\User\Role\Gateway as RoleGateway;

/**
 * @internal Gateway implementation is considered internal. Use Persistence Section Handler instead.
 *
 * @see Handler
 */
final class MongoDb extends Gateway
{
    public function __construct(private readonly Storage $storage) {}

    public function insertSection(
        string $name,
        string $identifier
    ): int {
        return (int)$this->storage->insert(
            self::CONTENT_SECTION_TABLE,
            ['name' => $name, 'identifier' => $identifier]
        );
    }

    public function updateSection(
        int $id,
        string $name,
        string $identifier
    ): void {
        $this->storage->update(
            self::CONTENT_SECTION_TABLE,
            ['id' => $id],
            ['name' => $name, 'identifier' => $identifier]
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadSectionData(int $id): array
    {
        return $this->load(['id' => $id]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadAllSectionData(): array
    {
        return $this->load([]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadSectionDataByIdentifier(string $identifier): array
    {
        return $this->load(['identifier' => $identifier]);
    }

    public function countContentObjectsInSection(int $id): int
    {
        return $this->storage->count(ContentGateway::CONTENT_ITEM_TABLE, ['section_id' => $id]);
    }

    public function countPoliciesUsingSection(int $id): int
    {
        $limitationIds = $this->storage->findColumn(
            RoleGateway::POLICY_LIMITATION_TABLE,
            'id',
            ['identifier' => 'Section']
        );

        return $this->storage->count(
            RoleGateway::POLICY_LIMITATION_VALUE_TABLE,
            ['limitation_id' => ['in' => $limitationIds], 'value' => (string)$id]
        );
    }

    public function countRoleAssignmentsUsingSection(int $id): int
    {
        return $this->storage->count(
            RoleGateway::USER_ROLE_TABLE,
            ['limit_identifier' => 'Section', 'limit_value' => (string)$id]
        );
    }

    public function deleteSection(int $id): void
    {
        $this->storage->delete(self::CONTENT_SECTION_TABLE, ['id' => $id]);
    }

    public function assignSectionToContent(
        int $sectionId,
        int $contentId
    ): void {
        $this->storage->update(
            ContentGateway::CONTENT_ITEM_TABLE,
            ['id' => $contentId],
            ['section_id' => $sectionId]
        );
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return array<int, array<string, mixed>>
     */
    private function load(array $filter): array
    {
        return array_map(
            static fn (array $row): array => [
                'id' => $row['id'],
                'identifier' => $row['identifier'],
                'name' => $row['name'],
            ],
            $this->storage->find(self::CONTENT_SECTION_TABLE, $filter, ['id' => 1])
        );
    }
}
