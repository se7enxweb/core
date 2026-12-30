<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Maintenance;

/**
 * What the commands that clean up or repair a database need from it.
 *
 * @internal
 */
abstract class Gateway
{
    /**
     * Content with more versions of one status than are kept, if the item and its content type exist.
     *
     * @param int|null $status null for every status but the published one
     * @param string[] $excludedContentTypes identifiers
     *
     * @return int[]
     */
    abstract public function findContentWithManyVersions(
        int $keep,
        ?int $status,
        array $excludedContentTypes
    ): array;

    /**
     * @param string[] $fieldTypes as they are stored
     * @param int|null $from versions changed at this time or later
     * @param int|null $to versions changed at this time or earlier
     */
    abstract public function countDates(
        array $fieldTypes,
        ?int $from,
        ?int $to
    ): int;

    /**
     * The fields that countDates() counts, each one once, sorted by id and version.
     *
     * @param string[] $fieldTypes as they are stored
     *
     * @return array<int, array{id: int, version: int, data_int: int}>
     */
    abstract public function findDates(
        array $fieldTypes,
        ?int $from,
        ?int $to,
        int $offset,
        int $limit
    ): array;

    abstract public function updateDate(
        int $fieldId,
        int $versionNo,
        int $timestamp
    ): void;

    /**
     * Fields that are there more than once in the same version and language. Languages beyond the 62 with a bit all have
     * 0 as language_id, only the code tells them apart.
     *
     * @param int $limit 0 for all
     *
     * @return array<int, array<string, int|string>> version, content_type_field_definition_id, contentobject_id,
     *         language_id, language_code
     */
    abstract public function findDuplicateFields(int $limit = 0): array;

    abstract public function countDuplicateFields(): int;

    /**
     * All but the first of them.
     *
     * @param array<string, int|string> $field one entry of findDuplicateFields()
     *
     * @return int[]
     */
    abstract public function findDuplicateFieldIds(array $field): array;

    /**
     * In this version only: in another one, the same id can be the only row of its field.
     *
     * @param int[] $ids
     */
    abstract public function deleteFields(
        array $ids,
        int $versionNo
    ): int;
}
