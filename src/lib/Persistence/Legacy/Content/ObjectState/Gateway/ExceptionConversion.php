<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\ObjectState\Gateway;

use Doctrine\DBAL\DBALException;
use Ibexa\Contracts\Core\Persistence\Content\ObjectState;
use Ibexa\Contracts\Core\Persistence\Content\ObjectState\Group;
use Ibexa\Core\Base\Exceptions\DatabaseException;
use Ibexa\Core\Persistence\Legacy\Content\ObjectState\Gateway;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use PDOException;

/**
 * @internal Internal exception conversion layer.
 */
final class ExceptionConversion extends Gateway
{
    /**
     * The wrapped gateway.
     *
     * @var Gateway
     */
    private $innerGateway;

    /** @var ExtraLanguagesGuard|null */
    private $guard;

    public function __construct(
        Gateway $innerGateway,
        ?ExtraLanguagesGuard $guard = null
    ) {
        $this->innerGateway = $innerGateway;
        $this->guard = $guard;
    }

    public function loadObjectStateData(int $stateId): array
    {
        try {
            return $this->innerGateway->loadObjectStateData($stateId);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function loadObjectStateDataByIdentifier(
        string $identifier,
        int $groupId
    ): array {
        try {
            return $this->innerGateway->loadObjectStateDataByIdentifier($identifier, $groupId);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function loadObjectStateListData(int $groupId): array
    {
        try {
            return $this->innerGateway->loadObjectStateListData($groupId);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function loadObjectStateGroupData(int $groupId): array
    {
        try {
            return $this->innerGateway->loadObjectStateGroupData($groupId);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function loadObjectStateGroupDataByIdentifier(string $identifier): array
    {
        try {
            return $this->innerGateway->loadObjectStateGroupDataByIdentifier($identifier);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function loadObjectStateGroupListData(
        int $offset,
        int $limit
    ): array {
        try {
            return $this->innerGateway->loadObjectStateGroupListData($offset, $limit);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function insertObjectState(
        ObjectState $objectState,
        int $groupId
    ): void {
        $this->refuseWithExtraLanguages();
        try {
            $this->innerGateway->insertObjectState($objectState, $groupId);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function updateObjectState(ObjectState $objectState): void
    {
        $this->refuseWithExtraLanguages();
        try {
            $this->innerGateway->updateObjectState($objectState);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function deleteObjectState(int $stateId): void
    {
        $this->refuseWithExtraLanguages();
        try {
            $this->innerGateway->deleteObjectState($stateId);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function updateObjectStateLinks(
        int $oldStateId,
        int $newStateId
    ): void {
        try {
            $this->innerGateway->updateObjectStateLinks($oldStateId, $newStateId);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function deleteObjectStateLinks(int $stateId): void
    {
        try {
            $this->innerGateway->deleteObjectStateLinks($stateId);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function insertObjectStateGroup(Group $objectStateGroup): void
    {
        $this->refuseWithExtraLanguages();
        try {
            $this->innerGateway->insertObjectStateGroup($objectStateGroup);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function updateObjectStateGroup(Group $objectStateGroup): void
    {
        $this->refuseWithExtraLanguages();
        try {
            $this->innerGateway->updateObjectStateGroup($objectStateGroup);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function deleteObjectStateGroup(int $groupId): void
    {
        $this->refuseWithExtraLanguages();
        try {
            $this->innerGateway->deleteObjectStateGroup($groupId);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function setContentState(
        int $contentId,
        int $groupId,
        int $stateId
    ): void {
        try {
            $this->innerGateway->setContentState($contentId, $groupId, $stateId);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function loadObjectStateDataForContent(
        int $contentId,
        int $stateGroupId
    ): array {
        try {
            return $this->innerGateway->loadObjectStateDataForContent($contentId, $stateGroupId);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function getContentCount(int $stateId): int
    {
        try {
            return $this->innerGateway->getContentCount($stateId);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    public function updateObjectStatePriority(
        int $stateId,
        int $priority
    ): void {
        try {
            $this->innerGateway->updateObjectStatePriority($stateId, $priority);
        } catch (DBALException | PDOException $e) {
            throw DatabaseException::wrap($e);
        }
    }

    private function refuseWithExtraLanguages(): void
    {
        if ($this->guard !== null) {
            $this->guard->refuseSaving();
        }
    }
}

class_alias(ExceptionConversion::class, 'eZ\Publish\Core\Persistence\Legacy\Content\ObjectState\Gateway\ExceptionConversion');
