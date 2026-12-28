<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\DependencyInjection\Exponential;

use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Resource\ResourceInterface;

/**
 * Settings of an Exponential installation, as Exponential itself sees them without and with a siteaccess: the defaults
 * are overridden by the extensions of the siteaccess, the siteaccess, the active extensions and settings/override.
 *
 * @internal
 */
final class SettingsReader
{
    public const string SETTING = 'ibexa.shared_database.exponential_root';

    /** Context without a siteaccess. */
    public const string GLOBAL_CONTEXT = '';

    /** @var IniReader */
    private $reader;

    /** @var array<string, string[]> override directories by siteaccess */
    private $directories = [];

    /** @var array<string, array<string, array<string, array<string, mixed>>>> values by siteaccess and file */
    private $values = [];

    /** @var array<string, string|null> */
    private $extensionPaths = [];

    public function __construct(string $root)
    {
        if ($root === '') {
            throw new InvalidConfigurationException(sprintf(
                'The setting "%s" is empty. Set the root directory of the Exponential installation, or remove the setting.',
                self::SETTING
            ));
        }
        if (!is_dir($root) || !is_readable($root)) {
            throw new InvalidConfigurationException(sprintf(
                'The setting "%s" does not point to a directory that exists and can be read: "%s".',
                self::SETTING,
                $root
            ));
        }
        if (!is_file($root . '/settings/site.ini')) {
            throw new InvalidConfigurationException(sprintf(
                'The setting "%s" does not point to an Exponential installation, "%s/settings/site.ini" is missing.',
                self::SETTING,
                rtrim($root, '/')
            ));
        }
        $this->reader = new IniReader($root);
    }

    public function getRoot(): string
    {
        return $this->reader->getRoot();
    }

    public function getEnvironment(): ?string
    {
        return $this->reader->getEnvironment();
    }

    /**
     * @return ResourceInterface[]
     */
    public function getResources(): array
    {
        return $this->reader->getResources();
    }

    /**
     * Changes with every setting that is read, to notice a container that was built from older ones.
     */
    public function getFingerprint(): string
    {
        $siteAccesses = $this->getArray(self::GLOBAL_CONTEXT, 'site.ini', 'SiteAccessSettings', 'AvailableSiteAccessList');
        $values = [];
        foreach (array_merge([self::GLOBAL_CONTEXT], $siteAccesses) as $siteAccess) {
            foreach (['site.ini', 'content.ini', 'file.ini', 'image.ini'] as $file) {
                $values[] = $this->getValues($siteAccess, $file);
            }
        }

        return hash('sha256', serialize($values));
    }

    public function getString(
        string $siteAccess,
        string $file,
        string $group,
        string $name
    ): string {
        $value = $this->getValues($siteAccess, $file)[$group][$name] ?? '';

        return is_string($value) ? trim($value) : '';
    }

    /**
     * @return array<int|string, string>
     */
    public function getArray(
        string $siteAccess,
        string $file,
        string $group,
        string $name
    ): array {
        $value = $this->getValues($siteAccess, $file)[$group][$name] ?? [];

        return is_array($value) ? array_map('trim', $value) : [];
    }

    /**
     * Names and values of a group; only for settings whose names are not known, like the ports.
     *
     * @return array<int|string, string>
     */
    public function getGroup(
        string $siteAccess,
        string $file,
        string $group
    ): array {
        return array_filter($this->getValues($siteAccess, $file)[$group] ?? [], 'is_string');
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function getValues(
        string $siteAccess,
        string $file
    ): array {
        if (!isset($this->values[$siteAccess][$file])) {
            $this->values[$siteAccess][$file] = $this->reader->read($file, $this->getDirectories($siteAccess));
        }

        return $this->values[$siteAccess][$file];
    }

    /**
     * @return string[]
     */
    private function getDirectories(string $siteAccess): array
    {
        if (!isset($this->directories[$siteAccess])) {
            $this->directories[$siteAccess] = $this->findDirectories($siteAccess);
        }

        return $this->directories[$siteAccess];
    }

    /**
     * @return string[]
     */
    private function findDirectories(string $siteAccess): array
    {
        $override = 'settings/override';
        $site = $this->reader->read('site.ini', [$override]);
        $activeExtensions = $this->getExtensions($site, true);

        // A directory put in front has a lower priority than the ones already there
        $extensions = [];
        foreach ($activeExtensions as $extension) {
            array_unshift($extensions, $this->getExtensionPath($site, $extension) . '/settings');
        }
        if ($siteAccess === self::GLOBAL_CONTEXT) {
            return array_merge($extensions, [$override]);
        }

        $base = $this->getExtensionSettingsSiteAccess($siteAccess);
        $siteAccessDirectories = ['settings/siteaccess/' . $siteAccess];
        foreach ($activeExtensions as $extension) {
            $path = (string)$this->getExtensionPath($site, $extension);
            $siteAccessDirectories = $this->prependSiteAccess($siteAccessDirectories, $path, $siteAccess, $base);
        }

        $site = $this->reader->read('site.ini', array_merge($siteAccessDirectories, $extensions, [$override]));
        $accessExtensions = [];
        foreach ($this->getExtensions($site, false) as $extension) {
            $path = (string)$this->getExtensionPath($site, $extension);
            array_unshift($accessExtensions, $path . '/settings');
            $siteAccessDirectories = $this->prependSiteAccess($siteAccessDirectories, $path, $siteAccess, $base);
        }

        return array_merge($accessExtensions, $siteAccessDirectories, $extensions, [$override]);
    }

    /**
     * @param string[] $directories
     *
     * @return string[]
     */
    private function prependSiteAccess(
        array $directories,
        string $extensionPath,
        string $siteAccess,
        ?string $base
    ): array {
        foreach ($base === null ? [$siteAccess] : [$siteAccess, $base] as $name) {
            if (!$this->reader->isDirectory("$extensionPath/settings/siteaccess/$name")) {
                continue;
            }
            $added = ["$extensionPath/settings/override"];
            if (strpos($name, '__') !== false) {
                $added[] = "$extensionPath/settings/override__" . explode('__', $name)[0];
            }
            $added[] = "$extensionPath/settings/siteaccess/$name";
            foreach ($added as $directory) {
                if (!in_array($directory, $directories, true)) {
                    array_unshift($directories, $directory);
                }
            }
        }

        return $directories;
    }

    /**
     * Name of the siteaccess whose settings in the extensions a siteaccess uses as well.
     */
    private function getExtensionSettingsSiteAccess(string $siteAccess): ?string
    {
        foreach (['site.ini.append.php', 'site.ini.append'] as $file) {
            $path = "settings/siteaccess/$siteAccess/$file";
            if ($this->reader->getContents($path) === null) {
                continue;
            }
            $base = $this->reader->readFile('site.ini', $path)['SiteAccessSettings']['ExtensionSettingsSiteAccess'] ?? '';
            $base = is_string($base) ? trim($base) : '';

            return $base !== $siteAccess && preg_match('/^[A-Za-z0-9_-]+$/', $base) === 1 ? $base : null;
        }

        return null;
    }

    /**
     * Names of the extensions that are installed, in the order Exponential activates them.
     *
     * @param array<string, array<string, mixed>> $site
     *
     * @return string[]
     */
    private function getExtensions(
        array $site,
        bool $default
    ): array {
        $settings = $site['ExtensionSettings'] ?? [];
        $names = $default
            ? array_merge((array)($settings['RequiredExtensions'] ?? []), (array)($settings['ActiveExtensions'] ?? []))
            : (array)($settings['ActiveAccessExtensions'] ?? []);

        $extensions = [];
        foreach ($names as $name) {
            $path = $this->getExtensionPath($site, trim($name));
            if ($path !== null) {
                $extensions[] = basename($path);
            }
        }
        $extensions = array_values(array_unique($extensions));
        if (($settings['ExtensionOrdering'] ?? '') === 'enabled') {
            return $this->sortExtensions($site, $extensions);
        }

        return $extensions;
    }

    /**
     * @param array<string, array<string, mixed>> $site
     */
    private function getExtensionPath(
        array $site,
        string $name
    ): ?string {
        if ($name === '') {
            return null;
        }
        $settings = $site['ExtensionSettings'] ?? [];
        $roots = array_merge(
            [$settings['ExtensionDirectory'] ?? 'extension'],
            (array)($settings['AdditionalExtensionDirectories'] ?? [])
        );
        $roots = array_filter(array_map('trim', $roots));

        $key = implode("\n", $roots) . "\n" . $name;
        if (!array_key_exists($key, $this->extensionPaths)) {
            $this->extensionPaths[$key] = null;
            foreach (array_reverse($roots) as $root) {
                $path = $this->findExtension(rtrim($root, '/'), $name);
                if ($path !== null) {
                    $this->extensionPaths[$key] = $path;
                    break;
                }
            }
        }

        return $this->extensionPaths[$key];
    }

    /**
     * An extension may be named with another case than its directory.
     */
    private function findExtension(
        string $root,
        string $name
    ): ?string {
        if ($this->reader->isDirectory("$root/$name")) {
            return "$root/$name";
        }
        $directory = $this->reader->getRoot() . '/' . $root;
        foreach (is_dir($directory) ? (scandir($directory) ?: []) : [] as $entry) {
            if (strcasecmp($entry, $name) === 0 && is_dir("$directory/$entry")) {
                return "$root/$entry";
            }
        }

        return null;
    }

    /**
     * Puts an extension after the ones its extension.xml requires or uses, and before the ones it extends.
     *
     * @param array<string, array<string, mixed>> $site
     * @param string[] $extensions
     *
     * @return string[]
     */
    private function sortExtensions(
        array $site,
        array $extensions
    ): array {
        $dependencies = [];
        foreach ($extensions as $extension) {
            $dependencies[$extension] = $dependencies[$extension] ?? [];
            [$after, $before] = $this->getLoadingOrder((string)$this->getExtensionPath($site, $extension));
            foreach (array_intersect($after, $extensions) as $other) {
                $dependencies[$extension][] = $other;
            }
            foreach (array_intersect($before, $extensions) as $other) {
                $dependencies[$other][] = $extension;
            }
        }

        // The order of equal extensions is the one Exponential's sorting gives
        $parents = [];
        $children = [];
        foreach ($dependencies as $extension => $others) {
            $parents[$extension] = $parents[$extension] ?? [];
            foreach ($others as $other) {
                $parents[$other] = $parents[$other] ?? [];
                $parents[$extension][$other] = true;
                $children[$other][$extension] = true;
            }
        }
        $queue = array_keys(array_filter($parents, static function (array $others): bool {
            return $others === [];
        }));
        $sorted = [];
        while ($queue !== []) {
            $current = array_shift($queue);
            $sorted[] = (string)$current;
            foreach (array_keys($children[$current] ?? []) as $child) {
                unset($parents[$child][$current]);
                if ($parents[$child] === []) {
                    $queue[] = $child;
                }
            }
        }

        // Extensions that depend on each other keep the order of the setting
        return count($sorted) === count($parents) ? $sorted : $extensions;
    }

    /**
     * @return array{string[], string[]} the extensions it comes after and the ones it comes before
     */
    private function getLoadingOrder(string $extensionPath): array
    {
        $order = ['requires' => [], 'uses' => [], 'extends' => []];
        $contents = $this->reader->getContents($extensionPath . '/extension.xml');
        if ($contents === null) {
            return [[], []];
        }
        $useErrors = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($contents);
        libxml_clear_errors();
        libxml_use_internal_errors($useErrors);
        if ($xml === false) {
            return [[], []];
        }
        foreach ($xml->dependencies as $dependencies) {
            foreach ($dependencies as $type => $extensions) {
                foreach (isset($order[$type]) ? $extensions : [] as $extension) {
                    $order[$type][] = (string)$extension['name'];
                }
            }
        }

        return [array_merge($order['requires'], $order['uses']), $order['extends']];
    }
}
