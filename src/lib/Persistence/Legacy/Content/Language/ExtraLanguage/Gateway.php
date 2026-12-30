<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage;

/**
 * Reads the tables that list what exists in the content languages beyond the 62 with a bit. Exponential has the same
 * ones. Values and names of content are in the tables of the other languages, with the language code and 0 as id.
 *
 * @internal
 */
abstract class Gateway
{
    public const string LANGUAGE_TABLE = 'exp_language';
    public const string CONTENT_TABLE = 'exp_content_translation';
    public const string CONTENT_TYPE_TABLE = 'exp_class_translation';
    public const string OBJECT_STATE_TABLE = 'exp_state_translation';
    public const string URL_ALIAS_TABLE = 'exp_urlalias';

    public const array TABLES = [
        self::LANGUAGE_TABLE,
        self::CONTENT_TABLE,
        self::CONTENT_TYPE_TABLE,
        self::OBJECT_STATE_TABLE,
        self::URL_ALIAS_TABLE,
    ];

    /** Values of the column "owner_type" of OBJECT_STATE_TABLE */
    public const int OBJECT_STATE = 1;
    public const int OBJECT_STATE_GROUP = 2;

    /**
     * @return list<array{id: int, locale: string, name: string, disabled: int}> sorted by id
     */
    abstract public function loadLanguages(): array;

    /**
     * The extra languages of all versions of content items, and the name of the version in each of them. "is_edited" is 1
     * for the language a draft was made for.
     *
     * @param int[] $contentIds
     *
     * @return list<array{contentobject_id: int, version: int, language_id: int, is_edited: int, locale: string, name: string|null}>
     *         sorted by the first three columns
     */
    abstract public function loadContentTranslations(array $contentIds): array;

    /**
     * The names of content types in extra languages, in all their versions.
     *
     * @param int[] $contentTypeIds
     *
     * @return list<array{contentclass_id: int, contentclass_version: int, language_id: int, locale: string, name: string}>
     *         sorted by the first three columns
     */
    abstract public function loadContentTypeTranslations(array $contentTypeIds): array;

    /**
     * @param int $ownerType OBJECT_STATE or OBJECT_STATE_GROUP
     * @param int[] $ownerIds
     *
     * @return list<array{owner_id: int, language_id: int, locale: string, name: string, description: string}> sorted by
     *         the first two columns; a missing description is an empty one, Oracle knows no difference
     */
    abstract public function loadObjectStateTranslations(
        int $ownerType,
        array $ownerIds
    ): array;
}
