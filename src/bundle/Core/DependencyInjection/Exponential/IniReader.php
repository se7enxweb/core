<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\DependencyInjection\Exponential;

use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\Config\Resource\GlobResource;
use Symfony\Component\Config\Resource\ResourceInterface;

/**
 * Reads settings files of an Exponential installation by the rules of its own settings class. Nothing is written or
 * executed there.
 *
 * Only the settings in {@see self::SETTINGS} are kept: no other value of the installation, like a login, a password
 * or a key, ever gets into the memory of the application, its container or its output.
 *
 * @internal
 */
final class IniReader
{
    /** File, group and names of the settings that are read; true stands for every numeric name (the ports). */
    private const array SETTINGS = [
        'site.ini' => [
            'ExtensionSettings' => [
                'ExtensionDirectory', 'AdditionalExtensionDirectories', 'ExtensionOrdering', 'RequiredExtensions',
                'ActiveExtensions', 'ActiveAccessExtensions',
            ],
            'SiteSettings' => ['DefaultAccess', 'IndexPage'],
            'SiteAccessSettings' => [
                'AvailableSiteAccessList', 'RequireUserLogin', 'SiteAccessType', 'ExtensionSettingsSiteAccess',
                'MatchOrder', 'StaticMatch', 'PathPrefix', 'PathPrefixExclude',
                'URIMatchType', 'URIMatchMapItems', 'URIMatchElement', 'URIMatchSubtextPre', 'URIMatchSubtextPost',
                'URIMatchRegexp', 'URIMatchRegexpItem',
                'HostMatchType', 'HostMatchMapItems', 'HostMatchMethod', 'HostMatchElement', 'HostMatchSubtextPre',
                'HostMatchSubtextPost', 'HostMatchRegexp', 'HostMatchRegexpItem',
                'HostUriMatchMapItems', 'HostUriMatchMethodDefault',
            ],
            'PortAccessSettings' => true,
            'DesignSettings' => ['SiteDesign', 'AdditionalSiteDesignList'],
            'RegionalSettings' => ['SiteLanguageList', 'ContentObjectLocale'],
            'FileSettings' => ['VarDir', 'StorageDir', 'StorageDirPermissions', 'StorageFilePermissions'],
        ],
        'content.ini' => [
            'NodeSettings' => ['RootNode'],
            'DataTypeSettings' => ['AvailableDataTypes'],
        ],
        'file.ini' => ['ClusteringSettings' => ['FileHandler']],
        // The groups named in AliasList are added while reading
        'image.ini' => ['AliasSettings' => ['AliasList']],
    ];

    /** Settings of an image alias; the groups of the aliases are only known from the file itself. */
    private const array IMAGE_ALIAS_SETTINGS = ['Reference', 'Filters'];

    private const int MAX_INCLUDE_DEPTH = 10;

    /** @var string */
    private $root;

    /** @var string|null */
    private $environment;

    /** @var array<string, ResourceInterface> */
    private $resources = [];

    /** @var array<string, string|null> contents by path, null for a missing file */
    private $contents = [];

    public function __construct(string $root)
    {
        $this->root = rtrim($root, '/');
        $this->environment = $this->readEnvironment();
    }

    public function getRoot(): string
    {
        return $this->root;
    }

    /**
     * The name of the environment (EXP_ENV) the installation reads additional files for.
     */
    public function getEnvironment(): ?string
    {
        return $this->environment;
    }

    /**
     * Everything the values depend on, so that the container is built again when a settings file changes.
     *
     * @return ResourceInterface[]
     */
    public function getResources(): array
    {
        return array_values($this->resources);
    }

    /**
     * @param string $file for example "site.ini"
     * @param string[] $directories relative to the installation, the later one wins
     *
     * @return array<string, array<string, string|array<int|string, string>>> values by group and name
     */
    public function read(
        string $file,
        array $directories
    ): array {
        $values = [];
        foreach ($this->getCandidates('settings/' . $file, ['', '.php']) as $path) {
            $this->parse($file, $path, $values);
        }
        $this->track('settings', $file);
        foreach (array_unique($directories) as $directory) {
            $this->track($directory, $file);
            foreach ($this->getCandidates($directory . '/' . $file, ['.php', '', '.append.php', '.append']) as $path) {
                $this->parse($file, $path, $values);
            }
        }

        return $values;
    }

    /**
     * Values of a single file, without any override.
     *
     * @return array<string, array<string, string|array<int|string, string>>>
     */
    public function readFile(
        string $file,
        string $path
    ): array {
        $values = [];
        $this->parse($file, $path, $values);

        return $values;
    }

    /**
     * Contents of a file of the installation, null if there is none.
     */
    public function getContents(string $path): ?string
    {
        if (!array_key_exists($path, $this->contents)) {
            $absolutePath = $this->root . '/' . $path;
            if (!is_file($absolutePath)) {
                $this->resources[$path] = new FileExistenceResource($absolutePath);

                return $this->contents[$path] = null;
            }
            $contents = is_readable($absolutePath) ? file_get_contents($absolutePath) : false;
            if ($contents === false) {
                throw new InvalidConfigurationException(sprintf(
                    'The setting "%s" points to an Exponential installation with a file that cannot be read: "%s".',
                    SettingsReader::SETTING,
                    $absolutePath
                ));
            }
            $this->resources[$path] = new FileResource($absolutePath);
            $this->contents[$path] = $contents;
        }

        return $this->contents[$path];
    }

    public function isDirectory(string $path): bool
    {
        $this->resources[$path . '/'] = new FileExistenceResource($this->root . '/' . $path);

        return is_dir($this->root . '/' . $path);
    }

    /**
     * Notices settings files that are added to or removed from a directory.
     */
    private function track(
        string $directory,
        string $file
    ): void {
        if ($this->isDirectory($directory)) {
            $this->resources[$directory . '/' . $file . '*'] = new GlobResource(
                $this->root . '/' . $directory,
                '/' . basename($file, '.ini') . '.ini*',
                false
            );
        }
    }

    /**
     * @param string[] $suffixes
     *
     * @return string[]
     */
    private function getCandidates(
        string $path,
        array $suffixes
    ): array {
        $candidates = [];
        foreach ($suffixes as $suffix) {
            $candidates[] = $path . $suffix;
            if ($this->environment !== null) {
                $candidates[] = $path . '.' . $this->environment . $suffix;
            }
        }

        return array_filter($candidates, function (string $candidate): bool {
            return is_file($this->root . '/' . $candidate);
        });
    }

    /**
     * @param array<string, array<string, string|array<int|string, string>>> $values
     * @param string[] $including files that are being read
     */
    private function parse(
        string $file,
        string $path,
        array &$values,
        array $including = []
    ): void {
        $contents = str_replace("\r", '', (string)$this->getContents($path));
        $contents = $this->convertToUtf8($contents);
        $including[] = (string)realpath($this->root . '/' . $path);

        $group = '';
        foreach (explode("\n", $contents) as $line) {
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (preg_match('/^(.+)##.*/', $line, $match) === 1) {
                $line = $match[1];
            }
            if (trim($line) === '') {
                continue;
            }
            if (preg_match('#^\[Include\s+(\S.*?)\s*\]\s*$#', $line, $match) === 1) {
                $this->parseIncluded($file, $path, $match[1], $values, $including);
                $group = '';
            } elseif (preg_match('#^\[(.+)\]\s*$#', $line, $match) === 1) {
                $group = trim($match[1]);
            } elseif (preg_match('#^([\w_*@-]+)\[\]$#', $line, $match) === 1) {
                if ($this->isRead($file, $group, $match[1])) {
                    $values[$group][$match[1]] = [];
                }
            } elseif (
                preg_match('#^([\w_*@-]+)(\[([^\]]*)\])?=(.*)$#', $line, $match) === 1
                && $this->isRead($file, $group, $match[1])
            ) {
                $this->setValue($values, $group, $match);
            }
        }
    }

    /**
     * @param array<string, array<string, string|array<int|string, string>>> $values
     * @param string[] $match name, brackets, key and value
     */
    private function setValue(
        array &$values,
        string $group,
        array $match
    ): void {
        [, $name, $brackets, $key, $value] = $match;
        if ($brackets === '') {
            $values[$group][$name] = $value;

            return;
        }
        if (!isset($values[$group][$name]) || !is_array($values[$group][$name])) {
            $values[$group][$name] = [];
        }
        // "0" is not a key, as in Exponential
        if ($key === '' || $key === '0') {
            $values[$group][$name][] = $value;
        } else {
            $values[$group][$name][$key] = $value;
        }
    }

    /**
     * @param array<string, array<string, string|array<int|string, string>>> $values
     * @param string[] $including
     */
    private function parseIncluded(
        string $file,
        string $path,
        string $pattern,
        array &$values,
        array $including
    ): void {
        $pattern = dirname($path) . '/' . ltrim($pattern, '/');
        if ($this->isDirectory(dirname($pattern))) {
            $this->resources[$pattern] = new GlobResource(
                $this->root . '/' . dirname($pattern),
                '/' . basename($pattern),
                false
            );
        }
        if (count($including) > self::MAX_INCLUDE_DEPTH) {
            return;
        }

        $included = array_filter(glob($this->root . '/' . $pattern) ?: [], 'is_file');
        sort($included, SORT_STRING);
        foreach ($included as $includedPath) {
            if (!in_array(realpath($includedPath), $including, true)) {
                $this->parse($file, substr($includedPath, strlen($this->root) + 1), $values, $including);
            }
        }
    }

    private function isRead(
        string $file,
        string $group,
        string $name
    ): bool {
        if ($file === 'image.ini' && $group !== 'AliasSettings') {
            return in_array($name, self::IMAGE_ALIAS_SETTINGS, true);
        }
        $names = self::SETTINGS[$file][$group] ?? [];

        return $names === true ? ctype_digit($name) : in_array($name, $names, true);
    }

    private function convertToUtf8(string $contents): string
    {
        $firstLine = strstr($contents, "\n", true) ?: '';
        if (preg_match('/#\?ini.*\scharset="?([\w.:-]+)"?.*\?/', $firstLine, $match) !== 1) {
            return $contents;
        }
        $charset = strtolower($match[1]);
        if (in_array($charset, ['utf-8', 'utf8', 'us-ascii', 'ascii'], true)) {
            return $contents;
        }
        $converted = @iconv($charset, 'UTF-8', $contents);

        return $converted === false ? $contents : $converted;
    }

    /**
     * EXP_ENV is a constant in a PHP file of the installation: the file is not executed, a literal value is read.
     */
    private function readEnvironment(): ?string
    {
        foreach (['config.env.php', 'config.php'] as $file) {
            $contents = $this->getContents($file);
            if ($contents === null) {
                continue;
            }
            $code = '';
            foreach (token_get_all($contents) as $token) {
                if (!is_array($token)) {
                    $code .= $token;
                } elseif (!in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_INLINE_HTML], true)) {
                    $code .= $token[1];
                }
            }
            $pattern = '/\bdefine\(([\'"])EXP_ENV\1,([\'"])\s*([a-z][a-z0-9_-]{0,31})\s*\2\)/';
            if (preg_match($pattern, $code, $match) === 1) {
                return $match[3];
            }
        }

        return null;
    }
}
