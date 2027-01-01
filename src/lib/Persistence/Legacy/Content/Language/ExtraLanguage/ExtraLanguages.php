<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage;

use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;

/**
 * What exists in the content languages beyond the 62 with a bit in the language masks, for the classes that make objects
 * from rows. While a website has no such language, nothing is asked here and every list is empty.
 *
 * @internal
 *
 * @phpstan-type TContentTranslations array{languageCodes: list<string>, initialLanguageCode: string|null, names: array<string, string>}
 */
final class ExtraLanguages
{
    private ExtraLanguagesGuard $guard;

    private Gateway $gateway;

    public function __construct(
        ExtraLanguagesGuard $guard,
        Gateway $gateway
    ) {
        $this->guard = $guard;
        $this->gateway = $gateway;
    }

    /**
     * @return list<array{id: int, locale: string, name: string, disabled: int}> as rows of the table with the other
     *         languages
     */
    public function loadLanguages(): array
    {
        return $this->guard->hasExtraLanguages() ? $this->gateway->loadLanguages() : [];
    }

    /**
     * @param int[] $contentIds
     *
     * @return array<int, array<int, TContentTranslations>> by content id and version number; "initialLanguageCode" is
     *         null if the version was made for a language with a bit
     */
    public function loadContentTranslations(array $contentIds): array
    {
        if ($contentIds === [] || !$this->guard->hasExtraLanguages()) {
            return [];
        }

        $translations = [];
        foreach ($this->gateway->loadContentTranslations($contentIds) as $row) {
            $version = $translations[$row['contentobject_id']][$row['version']]
                ?? ['languageCodes' => [], 'initialLanguageCode' => null, 'names' => []];
            $version['languageCodes'][] = $row['locale'];
            if ($row['is_edited'] === 1) {
                $version['initialLanguageCode'] = $row['locale'];
            }
            if ($row['name'] !== null) {
                $version['names'][$row['locale']] = $row['name'];
            }
            $translations[$row['contentobject_id']][$row['version']] = $version;
        }

        return $translations;
    }

    /**
     * @param int[] $contentTypeIds
     *
     * @return array<int, array<int, array<string, string>>> names by content type id, status and language code
     */
    public function loadContentTypeNames(array $contentTypeIds): array
    {
        if ($contentTypeIds === [] || !$this->guard->hasExtraLanguages()) {
            return [];
        }

        $names = [];
        foreach ($this->gateway->loadContentTypeTranslations($contentTypeIds) as $row) {
            $names[$row['contentclass_id']][$row['contentclass_version']][$row['locale']] = $row['name'];
        }

        return $names;
    }

    /**
     * @param int $ownerType Gateway::OBJECT_STATE or Gateway::OBJECT_STATE_GROUP
     * @param int[] $ownerIds
     *
     * @return array<int, array<string, array{name: string, description: string}>> by id and language code
     */
    public function loadObjectStateTranslations(
        int $ownerType,
        array $ownerIds
    ): array {
        if ($ownerIds === [] || !$this->guard->hasExtraLanguages()) {
            return [];
        }

        $translations = [];
        foreach ($this->gateway->loadObjectStateTranslations($ownerType, $ownerIds) as $row) {
            $translations[$row['owner_id']][$row['locale']] = [
                'name' => $row['name'],
                'description' => $row['description'],
            ];
        }

        return $translations;
    }
}
