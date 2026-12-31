<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/**
 * Lets the layouts of a new media site use the locations of its demo.
 *
 * The settings of Exponential Layouts give the ids of some locations another meaning, for sites whose content comes from
 * the package of Exponential. The demo of the Platform has locations with these ids. In a site made from it, each of
 * them means itself. That is written into the settings of the project, for the Platform and for Exponential.
 *
 * What a site has set itself stays as it is.
 *
 * @internal
 */
final class LayoutsLocationSettings
{
    /** The locations of the demo whose ids have another meaning in the settings as they are shipped */
    public const array LOCATION_IDS = [190, 195, 218, 721, 722, 749, 752, 911, 939];

    public const string PARAMETER = 'netgen_layouts.exponential.location_map';
    public const string CONFIG_FILE = 'config/packages/exponential_layouts_locations.yaml';
    public const string INI_FILE = 'ezpublish_legacy/settings/override/explayouts.ini.append.php';

    private const string INI_SECTION = 'NexusNodeMap';

    /**
     * @param array<int|string, int|string> $shippedMap the present value of the parameter
     */
    public function __construct(
        private readonly string $projectDir,
        private readonly array $shippedMap
    ) {}

    /**
     * @return string[] what was done, one sentence each
     */
    public function useOwnLocations(): array
    {
        $configFile = $this->findConfigFileOfSite();
        if ($configFile !== null) {
            return [sprintf(
                'The setting %s is in %s already and was not changed. Layouts that use the locations %s need them mapped to themselves.',
                self::PARAMETER,
                $configFile,
                implode(', ', self::LOCATION_IDS)
            )];
        }

        $messages = [];
        $setIds = $this->findIdsSetInExponential();
        if ($setIds !== []) {
            $messages[] = sprintf(
                'The settings of Exponential have values for the locations %s in [%s] of explayouts.ini already. They were not changed.',
                implode(', ', $setIds),
                self::INI_SECTION
            );
        }
        $ids = array_values(array_diff(self::LOCATION_IDS, $setIds));
        if ($ids === []) {
            return $messages;
        }

        $files = [self::CONFIG_FILE];
        if (is_dir($this->projectDir . '/ezpublish_legacy/settings')) {
            $this->writeIniFile($ids);
            $files[] = self::INI_FILE;
        }
        $this->writeConfigFile($ids);
        $messages[] = sprintf(
            'The locations %s of the demo mean themselves in layouts, see %s. Clear the cache before you use the site.',
            implode(', ', $ids),
            implode(' and ', $files)
        );

        return $messages;
    }

    private function findConfigFileOfSite(): ?string
    {
        if (!is_dir($this->projectDir . '/config')) {
            return null;
        }
        $files = (new Finder())
            ->files()
            ->in($this->projectDir . '/config')
            ->name(['*.yaml', '*.yml', '*.php', '*.xml'])
            ->notName('reference.php')
            ->contains(self::PARAMETER);
        foreach ($files as $file) {
            return 'config/' . $file->getRelativePathname();
        }

        return null;
    }

    /**
     * @return int[]
     */
    private function findIdsSetInExponential(): array
    {
        $settings = $this->projectDir . '/ezpublish_legacy/settings';
        $files = array_merge(
            glob($settings . '/override/explayouts.ini*') ?: [],
            glob($settings . '/siteaccess/*/explayouts.ini*') ?: []
        );
        $ids = [];
        foreach ($files as $file) {
            $section = null;
            foreach (preg_split('/\R/', (string)file_get_contents($file)) ?: [] as $line) {
                if (preg_match('/^\[(\w+)\]/', $line, $match) === 1) {
                    $section = $match[1];
                } elseif ($section === self::INI_SECTION && preg_match('/^(\d+)\s*=/', $line, $match) === 1) {
                    $ids[] = (int)$match[1];
                }
            }
        }

        return array_values(array_intersect(self::LOCATION_IDS, $ids));
    }

    /**
     * @param int[] $ids
     */
    private function writeConfigFile(array $ids): void
    {
        $yaml = Yaml::dump(
            ['parameters' => [self::PARAMETER => array_replace($this->shippedMap, array_combine($ids, $ids))]],
            3
        );
        (new Filesystem())->dumpFile(
            $this->projectDir . '/' . self::CONFIG_FILE,
            '# Written by exponential:install. In layouts, these ids of locations stand for the location or remote id on the right.' . "\n"
            . '# The same values belong into [' . self::INI_SECTION . '] of explayouts.ini, if the site has Exponential.' . "\n"
            . $yaml
        );
    }

    /**
     * @param int[] $ids
     */
    private function writeIniFile(array $ids): void
    {
        $file = $this->projectDir . '/' . self::INI_FILE;
        $header = '[' . self::INI_SECTION . ']';
        $lines = implode("\n", array_map(static fn (int $id): string => $id . '=' . $id, $ids)) . "\n";
        $content = is_file($file) ? (string)file_get_contents($file) : '';
        if (trim($content) === '') {
            $content = "<?php /* #?ini charset=\"utf-8\"?\n\n" . $header . "\n" . $lines . "\n*/ ?>\n";
        } elseif (preg_match('/^' . preg_quote($header, '/') . '[^\r\n]*\R/m', $content, $match, PREG_OFFSET_CAPTURE) === 1) {
            $content = substr_replace($content, $lines, $match[0][1] + strlen($match[0][0]), 0);
        } else {
            $end = strrpos($content, '*/');
            $end = $end === false ? strlen($content) : $end;
            $content = rtrim(substr($content, 0, $end)) . "\n\n" . $header . "\n" . $lines . "\n" . substr($content, $end);
        }
        (new Filesystem())->dumpFile($file, $content);
    }
}
