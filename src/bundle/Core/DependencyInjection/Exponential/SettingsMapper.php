<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\DependencyInjection\Exponential;

use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

/**
 * Turns the settings of an Exponential installation into configuration of the platform. What the project configures
 * itself is left out, so that it always wins.
 *
 * @internal
 */
final class SettingsMapper
{
    /** Group of all siteaccesses that are taken from Exponential, to configure them together. */
    public const string GROUP = 'exponential';

    /** Filters with the same name and parameters on both sides. */
    private const array IMAGE_FILTERS = [
        'border',
        'colorspace/gray',
        'filter/noise',
        'filter/swirl',
        'geometry/crop',
        'geometry/scale',
        'geometry/scaledownonly',
        'geometry/scaleexact',
        'geometry/scaleheight',
        'geometry/scaleheightdownonly',
        'geometry/scalepercent',
        'geometry/scalewidth',
        'geometry/scalewidthdownonly',
    ];

    /** Exponential's handlers that keep files in the directory of the installation. */
    private const array LOCAL_FILE_HANDLERS = ['', 'ezfsfilehandler', 'ezfs2filehandler'];

    private const string PARAMETER_PREFIX = 'ibexa.site_access.config.';

    /** @var SettingsReader */
    private $settings;

    /** @var array<int, array<string, mixed>> */
    private $projectConfigs;

    /** @var array<string, mixed> */
    private $projectParameters;

    /** @var array<string, mixed> */
    private $defaultParameters;

    /** @var array<string, mixed> */
    private $config = [];

    /** @var array<string, mixed> */
    private $parameters = [];

    /** @var list<array{string, string, string, bool}> */
    private $rows = [];

    /** @var array<string, string> */
    private $leftOut = [];

    /** @var string[] */
    private $notes = [];

    /** @var string[] settings of the project that keep a storage of its own */
    private $storageSettings = [];

    /** @var array<string, string[]> languages Exponential does not use, by the setting of the project that names them */
    private $languageSettings = [];

    /** @var array<string, array{languages: string[], settings: string[]}> languages the project leaves out, by siteaccess */
    private $missingLanguages = [];

    /** @var array<string, string[]> groups of the project by siteaccess */
    private $groups = [];

    /**
     * @param array<int, array<string, mixed>> $projectConfigs configuration of the extension "ibexa"
     * @param array<string, mixed> $projectParameters
     * @param array<string, mixed> $defaultParameters with the default settings of the platform
     */
    public function __construct(
        SettingsReader $settings,
        array $projectConfigs,
        array $projectParameters,
        array $defaultParameters
    ) {
        $this->settings = $settings;
        $this->projectConfigs = $projectConfigs;
        $this->projectParameters = $projectParameters;
        $this->defaultParameters = $defaultParameters;
        $this->map();
    }

    /**
     * @return array<string, mixed> configuration of the extension "ibexa"
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * @return array<string, mixed>
     */
    public function getParameters(): array
    {
        return $this->parameters;
    }

    /**
     * Identifiers of all data types that are active in Exponential.
     *
     * @return string[]
     */
    public function getDataTypes(): array
    {
        return array_values(array_unique(array_filter($this->settings->getArray(
            SettingsReader::GLOBAL_CONTEXT,
            'content.ini',
            'DataTypeSettings',
            'AvailableDataTypes'
        ))));
    }

    /**
     * What was taken and what was not, for people.
     *
     * @return array{
     *     root: string,
     *     environment: string|null,
     *     fingerprint: string,
     *     settings: list<array{string, string, string, bool}>,
     *     left_out: array<string, string>,
     *     notes: string[],
     *     storage_settings: string[],
     *     language_settings: array<string, string[]>,
     *     missing_languages: array<string, array{languages: string[], settings: string[]}>
     * }
     */
    public function getReport(): array
    {
        return [
            'root' => $this->settings->getRoot(),
            'environment' => $this->settings->getEnvironment(),
            'fingerprint' => $this->settings->getFingerprint(),
            'settings' => $this->rows,
            'left_out' => $this->leftOut,
            'notes' => array_values(array_unique($this->notes)),
            'storage_settings' => array_values(array_unique($this->storageSettings)),
            'language_settings' => $this->languageSettings,
            'missing_languages' => $this->missingLanguages,
        ];
    }

    private function map(): void
    {
        $matching = new SiteAccessMatching($this->settings);
        $this->notes = $matching->getNotes();
        $projectSiteAccesses = $this->getProjectList('list');
        foreach ($this->projectConfigs as $config) {
            foreach ($config['siteaccess']['groups'] ?? [] as $group => $members) {
                foreach ((array)$members as $member) {
                    $this->groups[$member][] = (string)$group;
                }
            }
        }

        $siteAccesses = $this->selectSiteAccesses($matching, $projectSiteAccesses);
        $this->mapSiteAccesses($matching, $siteAccesses, $projectSiteAccesses);

        // The settings of the default siteaccess are also the ones of the siteaccesses only the project has, like
        // its administration
        $default = in_array($matching->getDefault(), $matching->getAvailable(), true)
            ? $matching->getDefault()
            : SettingsReader::GLOBAL_CONTEXT;
        $this->mapStorage('default', $default);
        $defaultVariations = $this->getImageVariations($default);
        $this->mapImageVariations('default', $defaultVariations, []);

        foreach ($siteAccesses as $siteAccess) {
            $this->mapLanguages($siteAccess, $this->getLanguages($siteAccess));
            $this->findMissingLanguages($siteAccess);
            $this->mapTreeRoot($siteAccess);
            $this->mapStorage($siteAccess, $siteAccess);
            $this->mapImageVariations($siteAccess, $this->getImageVariations($siteAccess), $defaultVariations);
        }
        // Not for "default": the platform adds the languages of a wider scope to the ones of a siteaccess
        $languages = array_merge(...array_map([$this, 'getLanguages'], array_merge([$default], $siteAccesses)));
        $languages = array_values(array_unique($languages));
        foreach (array_diff($projectSiteAccesses, $siteAccesses) as $siteAccess) {
            $this->mapLanguages($siteAccess, $languages);
            if ($this->isStorageOfProject($siteAccess)) {
                $this->keepStorage($siteAccess);
                $this->rows[] = [$siteAccess, 'storage', '', false];
            }
        }
        if ($languages !== []) {
            foreach (array_unique(array_merge($siteAccesses, $projectSiteAccesses)) as $siteAccess) {
                $this->findOtherLanguages($siteAccess, $languages);
            }
        }

        // The tables have the names of Exponential, which the platform has to know
        $names = $this->getFromProject(['shared_database', 'names']) === null;
        if ($names) {
            $this->config['shared_database']['names'] = 'exponential';
        }
        $this->rows[] = ['', 'names', 'exponential', $names];

        $policies = $this->getFromProject(['shared_database', 'node_or_subtree_policies']) === null;
        if ($policies) {
            $this->config['shared_database']['node_or_subtree_policies'] = true;
        }
        $this->rows[] = ['', 'node_or_subtree_policies', 'true', $policies];
    }

    /**
     * @param string[] $projectSiteAccesses
     *
     * @return string[]
     */
    private function selectSiteAccesses(
        SiteAccessMatching $matching,
        array $projectSiteAccesses
    ): array {
        $selected = [];
        foreach ($matching->getAvailable() as $siteAccess) {
            $named = in_array($siteAccess, $projectSiteAccesses, true);
            if (!$matching->isReachable($siteAccess)) {
                $reason = 'No request reaches it by a matching the platform knows.';
            } elseif (!$named && $this->isLoginRequired($siteAccess)) {
                $reason = 'Exponential protects it with a login (site.ini, SiteAccessSettings, RequireUserLogin).';
            } elseif (!$named && $this->isAdministration($siteAccess)) {
                $reason = 'It is an administration.';
            } else {
                if ($named && $this->isLoginRequired($siteAccess)) {
                    $this->notes[] = sprintf(
                        'Exponential protects the siteaccess "%s" with a login. The project names it, and the platform ' .
                        'does not ask for one.',
                        $siteAccess
                    );
                }
                $selected[] = $siteAccess;
                continue;
            }
            $this->leftOut[$siteAccess] = $reason;
        }

        return $selected;
    }

    private function isLoginRequired(string $siteAccess): bool
    {
        $value = $this->settings->getString($siteAccess, 'site.ini', 'SiteAccessSettings', 'RequireUserLogin');

        // Exponential's own default is to require it
        return strtolower($value) !== 'false';
    }

    /**
     * The kind of a siteaccess as Exponential tells it: by its type, else by its design.
     */
    private function isAdministration(string $siteAccess): bool
    {
        $type = strtolower($this->settings->getString($siteAccess, 'site.ini', 'SiteAccessSettings', 'SiteAccessType'));
        if ($type !== '') {
            return in_array($type, ['admin', 'editor', 'login'], true);
        }
        $designs = $this->settings->getArray($siteAccess, 'site.ini', 'DesignSettings', 'AdditionalSiteDesignList');
        $designs[] = $this->settings->getString($siteAccess, 'site.ini', 'DesignSettings', 'SiteDesign');
        foreach ($designs as $design) {
            if (preg_match('/^admin|editor/i', $design) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string[] $siteAccesses
     * @param string[] $projectSiteAccesses
     */
    private function mapSiteAccesses(
        SiteAccessMatching $matching,
        array $siteAccesses,
        array $projectSiteAccesses
    ): void {
        $all = array_values(array_unique(array_merge($projectSiteAccesses, $siteAccesses)));
        if ($all === []) {
            throw new InvalidConfigurationException(sprintf(
                'No siteaccess of the Exponential installation the setting "%s" points to can be used: %s ' .
                'Name the ones to use in "ibexa.siteaccess.list".',
                SettingsReader::SETTING,
                $this->describeLeftOut()
            ));
        }
        // The project's own names are in its configuration already, the lists are joined
        $this->config['siteaccess']['list'] = array_values(array_diff($siteAccesses, $projectSiteAccesses));
        $this->config['siteaccess']['groups'] = [self::GROUP => $siteAccesses];
        $this->rows[] = ['', 'siteaccesses', implode(', ', $siteAccesses), true];

        $this->config['siteaccess']['match'] = $this->joinMatchers($matching->getMatchers($siteAccesses));

        $isDefaultMapped = $this->getFromProject(['siteaccess', 'default_siteaccess']) === null;
        $default = $matching->getDefault();
        if ($isDefaultMapped) {
            if (!in_array($default, $siteAccesses, true)) {
                throw new InvalidConfigurationException(sprintf(
                    'The default siteaccess "%s" of the Exponential installation the setting "%s" points to cannot be ' .
                    'used: %s Set "ibexa.siteaccess.default_siteaccess".',
                    $default,
                    SettingsReader::SETTING,
                    $this->leftOut[$default] ?? 'It is not in AvailableSiteAccessList.'
                ));
            }
            $this->config['siteaccess']['default_siteaccess'] = $default;
        }
        $this->rows[] = ['', 'default_siteaccess', $default, $isDefaultMapped];
    }

    /**
     * The matchers of the project, and their entries, come first; the ones of Exponential follow in its own order.
     *
     * @param array<string, array<int|string, mixed>> $matchers
     *
     * @return array<string, array<int|string, mixed>>
     */
    private function joinMatchers(array $matchers): array
    {
        $joined = [];
        foreach ($this->projectConfigs as $config) {
            foreach ($config['siteaccess']['match'] ?? [] as $class => $entries) {
                $entries = is_array($entries) ? $entries : ['value' => $entries];
                $isList = $entries !== [] && array_keys($entries) === range(0, count($entries) - 1);
                $joined[$class] = $joined[$class] ?? [];
                foreach ($entries as $key => $entry) {
                    // The configuration gives the entries of a list these keys
                    $joined[$class][$isList ? 'i' . $key : $key] = $entry;
                }
            }
        }
        foreach ($matchers as $class => $entries) {
            $isJoinable = strpos($class, 'Map\\') === 0 || $class === 'Compound\LogicalAnd';
            $isMapped = !isset($joined[$class]) || $isJoinable;
            if ($isMapped) {
                $joined[$class] = ($joined[$class] ?? []) + $entries;
            }
            $this->rows[] = ['', 'match ' . $class, $this->describeMatcher($entries), $isMapped];
        }

        return $joined;
    }

    /**
     * @return string[]
     */
    private function getLanguages(string $siteAccess): array
    {
        $languages = $this->settings->getArray($siteAccess, 'site.ini', 'RegionalSettings', 'SiteLanguageList')
            ?: [$this->settings->getString($siteAccess, 'site.ini', 'RegionalSettings', 'ContentObjectLocale')];

        return array_values(array_unique(array_filter($languages)));
    }

    /**
     * @param string[] $languages
     */
    private function mapLanguages(
        string $scope,
        array $languages
    ): void {
        if ($languages !== []) {
            $this->set($scope, ['languages'], $languages, implode(', ', $languages));
        }
    }

    /**
     * Finds the languages the project names and no siteaccess of Exponential uses: the database may not have them.
     *
     * @param string[] $languages the ones of Exponential
     */
    private function findOtherLanguages(
        string $siteAccess,
        array $languages
    ): void {
        foreach ($this->getLanguagesOfProject($siteAccess) as $setting => $values) {
            $others = array_values(array_diff($values, $languages));
            if ($others !== []) {
                $this->languageSettings[$setting] = $others;
            }
        }
    }

    /**
     * Finds the languages Exponential uses for one of its siteaccesses and the project leaves out.
     */
    private function findMissingLanguages(string $siteAccess): void
    {
        $settings = $this->getLanguagesOfProject($siteAccess);
        if ($settings === []) {
            return;
        }
        // The platform adds the languages of a wider scope to the ones of a siteaccess
        $missing = array_values(array_diff($this->getLanguages($siteAccess), ...array_values($settings)));
        if ($missing !== []) {
            $this->missingLanguages[$siteAccess] = ['languages' => $missing, 'settings' => array_keys($settings)];
        }
    }

    /**
     * @return array<string, string[]> the languages the project names for a siteaccess, by setting
     */
    private function getLanguagesOfProject(string $siteAccess): array
    {
        $settings = [];
        foreach ($this->getScopes($siteAccess) as $origin) {
            $parameter = self::PARAMETER_PREFIX . $origin . '.languages';
            $settings[sprintf('ibexa.system.%s.languages', $origin)] = $this->getFromProject(['system', $origin, 'languages']);
            $settings['parameters: ' . $parameter] = $this->projectParameters[$parameter] ?? null;
        }

        return array_filter(array_map(static function ($value): array {
            return array_values(array_filter((array)$value, 'is_string'));
        }, $settings));
    }

    private function mapTreeRoot(string $siteAccess): void
    {
        $page = $this->settings->getString($siteAccess, 'site.ini', 'SiteSettings', 'IndexPage');
        $prefix = $this->settings->getString($siteAccess, 'site.ini', 'SiteAccessSettings', 'PathPrefix');
        $locationId = preg_match('#^/?content/view/[^/]+/(\d+)#', $page, $match) === 1
            ? (int)$match[1]
            : (int)$this->settings->getString($siteAccess, 'content.ini', 'NodeSettings', 'RootNode');
        if ($locationId <= 2) {
            if ($prefix !== '') {
                $this->notes[] = sprintf(
                    'PathPrefix "%s" of the siteaccess "%s" needs a tree root: set "content.tree_root.location_id".',
                    $prefix,
                    $siteAccess
                );
            }

            return;
        }

        $treeRoot = ['location_id' => $locationId];
        $excluded = $prefix === '' ? [] : array_values(array_filter(
            $this->settings->getArray($siteAccess, 'site.ini', 'SiteAccessSettings', 'PathPrefixExclude')
        ));
        if ($excluded !== []) {
            $treeRoot['excluded_uri_prefixes'] = array_map(static function (string $uri): string {
                return '/' . ltrim($uri, '/');
            }, $excluded);
        }
        $this->set(
            $siteAccess,
            ['content', 'tree_root'],
            $treeRoot,
            $locationId . ($excluded === [] ? '' : ', without ' . implode(', ', $treeRoot['excluded_uri_prefixes']))
        );
    }

    /**
     * Content is stored in the directory of Exponential, with the permissions it gives its own files.
     */
    private function mapStorage(
        string $scope,
        string $siteAccess
    ): void {
        $get = function (string $name) use ($siteAccess): string {
            return $this->settings->getString($siteAccess, 'site.ini', 'FileSettings', $name);
        };
        $varDir = trim($get('VarDir'), '/') ?: 'var';
        $storageDir = trim($get('StorageDir'), '/') ?: 'storage';
        $handler = $this->settings->getString($siteAccess, 'file.ini', 'ClusteringSettings', 'FileHandler');
        $isLocal = in_array(strtolower($handler), self::LOCAL_FILE_HANDLERS, true);
        $path = $isLocal
            ? sprintf('%s/%s/%s', $this->settings->getRoot(), $varDir, $storageDir)
            : sprintf('%s/%s (%s)', $varDir, $storageDir, $handler);
        if ($this->isStorageOfProject($scope)) {
            $this->keepStorage($scope);
            $this->rows[] = [$scope, 'storage', $path, false];

            return;
        }

        $this->config['system'][$scope]['var_dir'] = $varDir;
        $this->config['system'][$scope]['storage_dir'] = $storageDir;
        $this->rows[] = [$scope, $isLocal ? 'storage' : 'names of the storage', $path, true];
        if (!$isLocal) {
            $this->notes[] = sprintf(
                'file.ini: Exponential keeps its files with "%s". Set "io.metadata_handler" and "io.binarydata_handler" ' .
                'to the same storage, until then its images are not found and uploads stay in the platform.',
                $handler
            );
            $this->keepStorage($scope);

            return;
        }

        $this->parameters[self::PARAMETER_PREFIX . $scope . '.io.root_dir'] =
            str_replace('%', '%%', $this->settings->getRoot()) . '/$var_dir$/$storage_dir$';
        if (!$this->isInScope($scope, ['io', 'serve_original_images'])) {
            $this->parameters[self::PARAMETER_PREFIX . $scope . '.io.serve_original_images'] = true;
        }
        $permissions = [
            'files' => $get('StorageFilePermissions'),
            'directories' => $get('StorageDirPermissions'),
        ];
        foreach ($permissions as $type => $value) {
            if (preg_match('/^[0-7]{3,4}$/', $value) !== 1) {
                continue;
            }
            $isMapped = !$this->isInScope($scope, ['io', 'permissions', $type]);
            if ($isMapped) {
                $this->parameters[self::PARAMETER_PREFIX . $scope . '.io.permissions.' . $type] = octdec($value);
            }
            $this->rows[] = [$scope, 'permissions of ' . $type, $value, $isMapped];
        }
    }

    /**
     * Keeps the directory and permissions of the platform for a scope that does not share the storage, when the
     * default is the one of Exponential.
     */
    private function keepStorage(string $scope): void
    {
        foreach (['io.root_dir', 'io.permissions.files', 'io.permissions.directories', 'io.serve_original_images'] as $name) {
            $default = self::PARAMETER_PREFIX . 'default.' . $name;
            if (
                $scope !== 'default'
                && isset($this->parameters[$default], $this->defaultParameters[$default])
                && !$this->isInScope($scope, explode('.', $name))
            ) {
                $this->parameters[self::PARAMETER_PREFIX . $scope . '.' . $name] = $this->defaultParameters[$default];
            }
        }
    }

    private function isStorageOfProject(string $scope): bool
    {
        $settings = [];
        foreach (['var_dir', 'storage_dir', 'io.root_dir', 'io.binarydata_handler'] as $name) {
            foreach ($this->getScopes($scope) as $origin) {
                $value = $this->getFromProject(array_merge(['system', $origin], explode('.', $name)));
                if ($value !== null) {
                    $settings[] = sprintf('ibexa.system.%s.%s: %s', $origin, $name, is_scalar($value) ? $value : '...');
                }
                $parameter = self::PARAMETER_PREFIX . $origin . '.' . $name;
                if (isset($this->projectParameters[$parameter])) {
                    $settings[] = 'parameters: ' . $parameter;
                }
            }
        }
        array_push($this->storageSettings, ...$settings);

        return $settings !== [];
    }

    /**
     * @return array<string, array{reference: string|null, filters: list<array{name: string, params: list<int|string>}>}>
     */
    private function getImageVariations(string $siteAccess): array
    {
        $variations = [];
        $unsupported = [];
        foreach (array_unique($this->settings->getArray($siteAccess, 'image.ini', 'AliasSettings', 'AliasList')) as $alias) {
            if ($alias === '' || $alias === 'original') {
                continue;
            }
            $reference = $this->settings->getString($siteAccess, 'image.ini', $alias, 'Reference');
            $filters = [];
            foreach ($this->settings->getArray($siteAccess, 'image.ini', $alias, 'Filters') as $filter) {
                [$name, $params] = explode('=', $filter, 2) + [1 => ''];
                if ($name === '') {
                    continue;
                }
                if (!in_array($name, self::IMAGE_FILTERS, true)) {
                    $unsupported[$alias] = sprintf('filter "%s"', $name);
                } elseif (isset($filters[$name])) {
                    $unsupported[$alias] = sprintf('filter "%s" more than once', $name);
                }
                $filters[$name] = [
                    'name' => $name,
                    'params' => array_map(static function (string $param): int | string {
                        return ctype_digit($param) ? (int)$param : $param;
                    }, $params === '' ? [] : array_map('trim', explode(';', $params))),
                ];
            }
            $variations[$alias] = [
                'reference' => in_array($reference, ['', 'original'], true) ? null : $reference,
                'filters' => array_values($filters),
            ];
        }

        // Without its reference an alias would show another image
        do {
            $count = count($unsupported);
            foreach ($variations as $alias => $variation) {
                if ($variation['reference'] !== null && isset($unsupported[$variation['reference']])) {
                    $unsupported[$alias] = $unsupported[$alias] ?? sprintf('reference "%s"', $variation['reference']);
                }
            }
        } while ($count !== count($unsupported));
        foreach ($unsupported as $alias => $reason) {
            $this->notes[] = sprintf('image.ini: the alias "%s" has no counterpart (%s).', $alias, $reason);
        }

        return array_diff_key($variations, $unsupported);
    }

    /**
     * @param array<string, array<string, mixed>> $variations
     * @param array<string, array<string, mixed>> $defaultVariations
     */
    private function mapImageVariations(
        string $scope,
        array $variations,
        array $defaultVariations
    ): void {
        foreach ($variations as $alias => $variation) {
            if (($defaultVariations[$alias] ?? null) === $variation) {
                continue;
            }
            $filters = array_map(static function (array $filter): string {
                return rtrim($filter['name'] . ' ' . implode(' ', $filter['params']));
            }, $variation['filters']);
            $this->set(
                $scope,
                ['image_variations', (string)$alias],
                $variation,
                implode(', ', $filters) . ($variation['reference'] === null ? '' : " of {$variation['reference']}")
            );
        }
    }

    /**
     * @param string[] $path
     * @param mixed $value
     */
    private function set(
        string $scope,
        array $path,
        $value,
        string $description
    ): void {
        $isMapped = !$this->isInScope($scope, $path);
        if ($isMapped) {
            $config = $value;
            foreach (array_reverse($path) as $key) {
                $config = [$key => $config];
            }
            $this->config['system'][$scope] = array_replace_recursive($this->config['system'][$scope] ?? [], $config);
        }
        $this->rows[] = [$scope, implode(' ', $path), $description, $isMapped];
    }

    /**
     * Whether the project sets a value anywhere it counts for the scope: also a value for all siteaccesses or for a
     * group is a decision of the project.
     *
     * @param string[] $path
     */
    private function isInScope(
        string $scope,
        array $path
    ): bool {
        foreach ($this->getScopes($scope) as $name) {
            if (
                $this->getFromProject(array_merge(['system', $name], $path)) !== null
                || isset($this->projectParameters[self::PARAMETER_PREFIX . $name . '.' . implode('.', $path)])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return string[] all scopes whose settings count for the scope
     */
    private function getScopes(string $scope): array
    {
        return $scope === 'default'
            ? ['default']
            : array_merge(['global', $scope], $this->groups[$scope] ?? [], ['default']);
    }

    /**
     * @param string[] $path
     *
     * @return mixed null when the project does not set it
     */
    private function getFromProject(array $path)
    {
        foreach ($this->projectConfigs as $config) {
            foreach ($path as $key) {
                $config = is_array($config) ? $config[$key] ?? null : null;
            }
            if ($config !== null && $config !== []) {
                return $config;
            }
        }

        return null;
    }

    /**
     * @return string[]
     */
    private function getProjectList(string $name): array
    {
        return array_values(array_unique(array_merge([], ...array_map(static function (array $config) use ($name): array {
            return array_filter((array)($config['siteaccess'][$name] ?? []), 'is_string');
        }, $this->projectConfigs))));
    }

    /**
     * @param array<int|string, mixed> $entries
     */
    private function describeMatcher(array $entries): string
    {
        $descriptions = [];
        foreach ($entries as $key => $entry) {
            $descriptions[] = is_array($entry)
                ? substr((string)$key, strlen('exponential/')) . ': ' . $entry['match']
                : "$key: $entry";
        }

        return implode(', ', $descriptions);
    }

    private function describeLeftOut(): string
    {
        $descriptions = [];
        foreach ($this->leftOut as $siteAccess => $reason) {
            $descriptions[] = "$siteAccess: $reason";
        }

        return $descriptions === [] ? 'AvailableSiteAccessList is empty.' : implode(' ', $descriptions);
    }
}
