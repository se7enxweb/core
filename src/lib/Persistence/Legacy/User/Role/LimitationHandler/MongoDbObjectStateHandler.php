<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\User\Role\LimitationHandler;

use Ibexa\Core\Persistence\Legacy\Content\ObjectState\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

/**
 * @internal
 */
final class MongoDbObjectStateHandler extends ObjectStateHandler
{
    /** @var Storage */
    private $storage;

    public function __construct(Storage $storage)
    {
        $this->storage = $storage;
    }

    /**
     * @param array<int, int|string>|null $limitIds
     *
     * @return array<string, int[]>
     */
    protected function getGroupMap(?array $limitIds = null): array
    {
        $filter = $limitIds === null ? [] : ['id' => ['in' => array_map('intval', array_values($limitIds))]];
        $states = $this->storage->findColumns(Gateway::OBJECT_STATE_TABLE, ['id', 'group_id'], $filter, ['id' => 1]);
        $identifiers = array_column(
            $this->storage->findColumns(Gateway::OBJECT_STATE_GROUP_TABLE, ['id', 'identifier']),
            'identifier',
            'id'
        );

        $map = [];
        foreach ($states as $state) {
            if (isset($identifiers[$state['group_id']])) {
                $map[self::STATE_GROUP . $identifiers[$state['group_id']]][] = $state['id'];
            }
        }

        return $map;
    }
}
