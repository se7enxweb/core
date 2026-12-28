<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search;

use Ibexa\Core\Persistence\Legacy\Content\Location\Gateway as LocationGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

/**
 * Reads what a criterion needs to know from other tables: for everything, for the given contents only, or as long as
 * it is little.
 *
 * @internal
 */
final class Context
{
    /** @var \Ibexa\Core\Persistence\Legacy\MongoDb\Storage */
    private $storage;

    /** @var \Ibexa\Core\Persistence\Legacy\MongoDb\Search\Target */
    private $target;

    /** @var array{languages?: string[], useAlwaysAvailable?: bool} */
    private $languageSettings;

    /** @var int[]|null */
    private $contentIds;

    /** @var int */
    private $most;

    /**
     * @param array{languages?: string[], useAlwaysAvailable?: bool} $languageSettings
     * @param int[]|null $contentIds the only contents the answer is needed for
     * @param int $most answers with more rows are not read; 0 reads all of them
     */
    public function __construct(
        Storage $storage,
        Target $target,
        array $languageSettings,
        ?array $contentIds = null,
        int $most = 0
    ) {
        $this->storage = $storage;
        $this->target = $target;
        $this->languageSettings = $languageSettings;
        $this->contentIds = $contentIds;
        $this->most = $most;
    }

    public function getStorage(): Storage
    {
        return $this->storage;
    }

    public function getTarget(): Target
    {
        return $this->target;
    }

    /**
     * @return array{languages?: string[], useAlwaysAvailable?: bool}
     */
    public function getLanguageSettings(): array
    {
        return $this->languageSettings;
    }

    /**
     * @param string[] $columns
     * @param array<string, mixed> $filter
     * @param string|null $contentColumn the column with the id of the content, if the table has one
     *
     * @return array<int, array<string, mixed>>|null null when there are too many
     */
    public function findRows(
        string $table,
        array $columns,
        array $filter,
        ?string $contentColumn = null
    ): ?array {
        if ($this->contentIds !== null && $contentColumn !== null) {
            $filter = ['and' => [[$contentColumn => ['ids' => $this->contentIds]], $filter]];
        }
        $rows = $this->storage->findColumns(
            $table,
            $columns,
            $filter,
            [],
            $this->most === 0 ? 0 : $this->most + 1
        );

        return $this->most !== 0 && count($rows) > $this->most ? null : $rows;
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return int[]|null every id once; null when there are too many
     */
    public function findIds(
        string $table,
        string $column,
        array $filter,
        ?string $contentColumn = null
    ): ?array {
        $rows = $this->findRows($table, [$column], $filter, $contentColumn);

        return $rows === null ? null : array_values(array_unique(array_column($rows, $column)));
    }

    /**
     * Something about the location: of the one that is looked for, or of any location of the content.
     *
     * @param array<string, mixed> $filter
     */
    public function getLocationCondition(array $filter): Condition
    {
        if (!$this->target->isContent()) {
            return new Condition([], $filter);
        }
        if ($this->target->isFiltering()) {
            $filter = ['and' => [$filter, ['node_id' => ['sameAs' => 'main_node_id']]]];
        }

        return Condition::contentIn(
            $this->findIds(LocationGateway::CONTENT_TREE_TABLE, 'contentobject_id', $filter, 'contentobject_id')
        );
    }
}
