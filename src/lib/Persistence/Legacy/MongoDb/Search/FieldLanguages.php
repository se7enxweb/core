<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search;

use Ibexa\Contracts\Core\Persistence\Content\Language\Handler;
use Ibexa\Contracts\Core\Persistence\Content\Language\Handler as LanguageHandler;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\LanguageSet;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\LanguageIds;

/**
 * Which translation of a field counts for a search: the first of the wanted languages that the content has.
 *
 * @internal
 */
final class FieldLanguages
{
    /** @var Handler */
    private $languageHandler;

    public function __construct(LanguageHandler $languageHandler)
    {
        $this->languageHandler = $languageHandler;
    }

    /**
     * The same calculation as in SQL: every language weighs as much as its place in the list, "always available"
     * weighs least. The field counts when nothing the content has besides weighs more.
     *
     * @param array<string, mixed> $content with language_mask and initial_language_id
     * @param int $fieldLanguageId can have the bit for "always available"
     * @param array{languages?: string[], useAlwaysAvailable?: bool} $languageSettings
     */
    public function isWanted(
        array $content,
        int $fieldLanguageId,
        array $languageSettings
    ): bool {
        if (empty($languageSettings['languages'])) {
            return ((int)$content['initial_language_id'] & $fieldLanguageId) > 0;
        }

        $mask = (int)$content['language_mask'];
        $others = $mask - ($mask & $fieldLanguageId);
        $weightOfOthers = $others & 1;
        $weight = $fieldLanguageId & 1;
        $place = 2;
        foreach (array_reverse(LanguageIds::get($this->languageHandler, $languageSettings['languages'])) as $languageId) {
            // It has no bit that could be compared, and takes no place in the order of those that have one
            if (LanguageSet::isExtraId($languageId)) {
                continue;
            }
            $weightOfOthers += ($others & $languageId) !== 0 ? $place : 0;
            $weight += ($fieldLanguageId & $languageId) !== 0 ? $place : 0;
            $place *= 2;
        }

        return ($mask & $fieldLanguageId) > 0 && $weightOfOthers < $weight;
    }
}
