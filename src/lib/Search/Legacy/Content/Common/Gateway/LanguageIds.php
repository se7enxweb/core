<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Search\Legacy\Content\Common\Gateway;

use Ibexa\Contracts\Core\Persistence\Content\Language\Handler as LanguageHandler;

/**
 * The languages a search is limited to.
 *
 * @internal
 */
final class LanguageIds
{
    /**
     * A language the database does not have is left out, as no content can be in it. The settings of a siteaccess may
     * name one: a project keeps its own list when it uses a database with other languages.
     *
     * @param string[] $languageCodes
     *
     * @return int[] in the order of the codes
     */
    public static function get(
        LanguageHandler $languageHandler,
        array $languageCodes
    ): array {
        $idsByCode = [];
        foreach ($languageHandler->loadListByLanguageCodes(array_values($languageCodes)) as $language) {
            $idsByCode[$language->languageCode] = (int)$language->id;
        }

        $ids = [];
        foreach ($languageCodes as $languageCode) {
            if (isset($idsByCode[$languageCode])) {
                $ids[] = $idsByCode[$languageCode];
            }
        }

        return $ids;
    }
}
