<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\DependencyInjection\Exponential;

/**
 * Tells what keeps the platform from using the images and files of the Exponential installation.
 *
 * @internal
 */
final class StorageAdvice
{
    /**
     * @param array<string, mixed>|null $report see SettingsMapper::getReport(), null when no installation is configured
     *
     * @return string[] paragraphs, empty when all storage is shared
     */
    public static function get(?array $report): array
    {
        if ($report === null) {
            return [
                'Images and files are not shared with Exponential: the platform looks for them in its own directory.',
                sprintf(
                    'To share them, set "%s" to the root directory of the Exponential installation, and remove "var_dir" ' .
                    'from "ibexa.system" if the project sets it.',
                    SettingsReader::SETTING
                ),
            ];
        }

        $scopes = [];
        foreach ($report['settings'] ?? [] as [$scope, $name, , $isMapped]) {
            if ($name === 'storage' && !$isMapped) {
                $scopes[] = $scope;
            }
        }
        if ($scopes === []) {
            return [];
        }

        return [
            sprintf('Images and files are not shared with Exponential for: %s.', implode(', ', $scopes)),
            'Images of Exponential are missing there, and uploads stay in the directory of the project. The reason is a ' .
            'setting of the project, which wins over the one of Exponential. To share the storage, remove:',
            implode("\n", $report['storage_settings'] ?? []),
        ];
    }
}
