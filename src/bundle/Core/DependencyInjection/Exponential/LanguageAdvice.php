<?php

/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\DependencyInjection\Exponential;

/**
 * Tells which languages the project names although Exponential does not use them.
 *
 * @internal
 */
final class LanguageAdvice
{
    /**
     * @param array<string, mixed> $report see SettingsMapper::getReport()
     *
     * @return string[] paragraphs, empty when Exponential uses every language of the project
     */
    public static function get(array $report): array
    {
        $lines = [];
        foreach ($report['language_settings'] ?? [] as $setting => $languages) {
            $lines[] = sprintf('%s: %s', $setting, implode(', ', $languages));
        }
        if ($lines === []) {
            return [];
        }

        return [
            'The project names languages that no siteaccess of Exponential uses:',
            implode("\n", $lines),
            'If the content is not in these languages, its pages are not found and the administration shows no content. ' .
            'Without the setting, the platform takes the languages of Exponential.',
        ];
    }
}
