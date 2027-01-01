<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\DependencyInjection\Exponential;

/**
 * Tells where the languages of the project are not the ones of Exponential.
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

    /**
     * @param array<string, mixed>|null $report see SettingsMapper::getReport(), null when no installation is configured
     *
     * @return string[] paragraphs, empty when the project leaves out no language Exponential uses for a siteaccess
     */
    public static function getMissing(?array $report): array
    {
        $lines = $settings = [];
        foreach ($report['missing_languages'] ?? [] as $siteAccess => $missing) {
            $lines[] = sprintf('%s: %s', $siteAccess, implode(', ', $missing['languages']));
            array_push($settings, ...$missing['settings']);
        }
        if ($lines === []) {
            return [];
        }

        return [
            'Exponential uses languages for these siteaccesses that the project leaves out:',
            implode("\n", $lines),
            'Content that is only in such a language, and not always available, is not found there: its pages answer with ' .
            'the status 404, also the start page. To use the languages of Exponential, remove these settings of the ' .
            'project, or add the languages to them:',
            implode("\n", array_unique($settings)),
        ];
    }
}
