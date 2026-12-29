<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Performance;

use Ibexa\Contracts\Core\Persistence\Content\Type;
use Ibexa\Contracts\Core\Persistence\Content\Type\CreateStruct;
use Ibexa\Contracts\Core\Persistence\Content\Type\FieldDefinition;
use Ibexa\Contracts\Core\Persistence\Content\Type\Group\CreateStruct as GroupCreateStruct;
use Ibexa\Contracts\Core\Persistence\Content\Type\Group\UpdateStruct as GroupUpdateStruct;
use Ibexa\Contracts\Core\Persistence\Content\Type\Handler;
use Ibexa\Contracts\Core\Persistence\Content\Type\UpdateStruct;
use Ibexa\Contracts\Core\Repository\Values\ContentType\Query\ContentTypeQuery;

/**
 * Passes every call on, but cannot read all field definitions of a type at once: each is asked for alone.
 */
class PassingTypeHandler implements Handler
{
    public function __construct(protected readonly Handler $handler) {}

    public function createGroup(GroupCreateStruct $group)
    {
        return $this->handler->createGroup($group);
    }

    public function updateGroup(GroupUpdateStruct $group): mixed
    {
        return $this->handler->updateGroup($group);
    }

    public function deleteGroup($groupId): mixed
    {
        return $this->handler->deleteGroup($groupId);
    }

    public function loadGroup($groupId)
    {
        return $this->handler->loadGroup($groupId);
    }

    /**
     * @param int[] $groupIds
     */
    public function loadGroups(array $groupIds)
    {
        return $this->handler->loadGroups($groupIds);
    }

    public function loadGroupByIdentifier($identifier)
    {
        return $this->handler->loadGroupByIdentifier($identifier);
    }

    public function loadAllGroups()
    {
        return $this->handler->loadAllGroups();
    }

    public function loadContentTypes(
        $groupId,
        $status = Type::STATUS_DEFINED
    ) {
        return $this->handler->loadContentTypes($groupId, $status);
    }

    /**
     * @param int[] $contentTypeIds
     */
    public function loadContentTypeList(array $contentTypeIds): array
    {
        return $this->handler->loadContentTypeList($contentTypeIds);
    }

    public function findContentTypes(
        ?ContentTypeQuery $query = null,
        array $prioritizedLanguages = []
    ): array {
        return $this->handler->findContentTypes($query, $prioritizedLanguages);
    }

    public function loadContentTypesByFieldDefinitionIdentifier(string $identifier): array
    {
        return $this->handler->loadContentTypesByFieldDefinitionIdentifier($identifier);
    }

    public function load(
        $contentTypeId,
        $status = Type::STATUS_DEFINED
    ) {
        return $this->handler->load($contentTypeId, $status);
    }

    public function loadByIdentifier($identifier)
    {
        return $this->handler->loadByIdentifier($identifier);
    }

    public function loadByRemoteId($remoteId)
    {
        return $this->handler->loadByRemoteId($remoteId);
    }

    public function create(CreateStruct $contentType)
    {
        return $this->handler->create($contentType);
    }

    public function update(
        $contentTypeId,
        $status,
        UpdateStruct $contentType
    ): mixed {
        return $this->handler->update($contentTypeId, $status, $contentType);
    }

    public function delete(
        $contentTypeId,
        $status
    ): mixed {
        return $this->handler->delete($contentTypeId, $status);
    }

    public function createDraft(
        $modifierId,
        $contentTypeId
    ) {
        return $this->handler->createDraft($modifierId, $contentTypeId);
    }

    public function copy(
        $userId,
        $contentTypeId,
        $status
    ) {
        return $this->handler->copy($userId, $contentTypeId, $status);
    }

    public function unlink(
        $groupId,
        $contentTypeId,
        $status
    ): mixed {
        return $this->handler->unlink($groupId, $contentTypeId, $status);
    }

    public function link(
        $groupId,
        $contentTypeId,
        $status
    ): mixed {
        return $this->handler->link($groupId, $contentTypeId, $status);
    }

    public function getFieldDefinition(
        $id,
        $status
    ) {
        return $this->handler->getFieldDefinition($id, $status);
    }

    public function getContentCount($contentTypeId)
    {
        return $this->handler->getContentCount($contentTypeId);
    }

    public function addFieldDefinition(
        $contentTypeId,
        $status,
        FieldDefinition $fieldDefinition
    ) {
        return $this->handler->addFieldDefinition($contentTypeId, $status, $fieldDefinition);
    }

    public function removeFieldDefinition(
        int $contentTypeId,
        int $status,
        FieldDefinition $fieldDefinition
    ): void {
        $this->handler->removeFieldDefinition($contentTypeId, $status, $fieldDefinition);
    }

    public function updateFieldDefinition(
        $contentTypeId,
        $status,
        FieldDefinition $fieldDefinition
    ): mixed {
        return $this->handler->updateFieldDefinition($contentTypeId, $status, $fieldDefinition);
    }

    public function publish($contentTypeId): mixed
    {
        return $this->handler->publish($contentTypeId);
    }

    /**
     * @return array<string, mixed>
     */
    public function getSearchableFieldMap()
    {
        return $this->handler->getSearchableFieldMap();
    }

    public function removeContentTypeTranslation(
        int $contentTypeId,
        string $languageCode
    ): Type {
        return $this->handler->removeContentTypeTranslation($contentTypeId, $languageCode);
    }

    public function deleteByUserAndStatus(
        int $userId,
        int $status
    ): void {
        $this->handler->deleteByUserAndStatus($userId, $status);
    }
}
