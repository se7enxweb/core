<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\DependencyInjection\Exponential;

/**
 * What the siteaccess matching of an Exponential installation means for the platform.
 *
 * @internal
 */
final class SiteAccessMatching
{
    /** @var array<string, array<int|string, mixed>> configuration for "ibexa.siteaccess.match", in matching order */
    private $matchers = [];

    /** @var array<string, true> siteaccesses a request can reach */
    private $reachable = [];

    /** @var string[] matching that has no counterpart */
    private $notes = [];

    /** @var SettingsReader */
    private $settings;

    /** @var string[] */
    private $available;

    public function __construct(SettingsReader $settings)
    {
        $this->settings = $settings;
        $this->available = array_values(array_unique(array_filter(
            $settings->getArray(SettingsReader::GLOBAL_CONTEXT, 'site.ini', 'SiteAccessSettings', 'AvailableSiteAccessList'),
            static function (string $name): bool {
                return preg_match('/^[A-Za-z0-9_-]+$/', $name) === 1;
            }
        )));

        $static = $this->get('StaticMatch');
        if ($static !== '') {
            $this->reach($static);

            return;
        }
        $this->reach($this->getDefault());
        $order = $this->get('MatchOrder');
        foreach ($order === 'none' ? [] : array_unique(array_filter(array_map('trim', explode(';', $order)))) as $probe) {
            $this->addProbe($probe);
        }
    }

    /**
     * @return string[]
     */
    public function getAvailable(): array
    {
        return $this->available;
    }

    public function getDefault(): string
    {
        $static = $this->get('StaticMatch');

        return $static !== ''
            ? $static
            : $this->settings->getString(SettingsReader::GLOBAL_CONTEXT, 'site.ini', 'SiteSettings', 'DefaultAccess');
    }

    public function isReachable(string $siteAccess): bool
    {
        return isset($this->reachable[$siteAccess]);
    }

    /**
     * @param string[] $siteAccesses the ones the platform knows
     *
     * @return array<string, array<int|string, mixed>>
     */
    public function getMatchers(array $siteAccesses): array
    {
        $matchers = [];
        foreach ($this->matchers as $class => $configuration) {
            if ($class === 'Compound\LogicalAnd') {
                $configuration = array_filter($configuration, static function (array $rule) use ($siteAccesses): bool {
                    return in_array($rule['match'], $siteAccesses, true);
                });
            } elseif (strpos($class, 'Map\\') === 0) {
                $configuration = array_intersect($configuration, $siteAccesses);
            }
            if ($configuration !== []) {
                $matchers[$class] = $configuration;
            }
        }

        return $matchers;
    }

    /**
     * @return string[]
     */
    public function getNotes(): array
    {
        return $this->notes;
    }

    private function addProbe(string $probe): void
    {
        switch ($probe) {
            case 'uri':
                $this->addProbeOfType('URI', $this->get('URIMatchType'));
                break;
            case 'host':
                $this->addProbeOfType('Host', $this->get('HostMatchType'));
                break;
            case 'host_uri':
                $this->addHostUriMap();
                break;
            case 'port':
                $ports = $this->settings->getGroup(SettingsReader::GLOBAL_CONTEXT, 'site.ini', 'PortAccessSettings');
                foreach ($ports as $port => $siteAccess) {
                    $this->addToMap('Map\Port', (string)$port, trim($siteAccess));
                }
                break;
            default:
                $this->notes[] = sprintf('MatchOrder: "%s" has no counterpart.', $probe);
        }
    }

    private function addProbeOfType(
        string $subject,
        string $type
    ): void {
        if ($type === 'map') {
            $subject === 'URI' ? $this->addUriMap() : $this->addHostMap();

            return;
        }

        // The other types take the name out of the request: every siteaccess can be reached
        if ($type === 'element') {
            // Exponential counts the elements of the host from 0
            $number = (int)$this->get($subject . 'MatchElement') + ($subject === 'Host' ? 1 : 0);
            $matcher = [$subject . 'Element', ['value' => $number]];
        } elseif ($type === 'text') {
            $prefix = $this->get($subject . 'MatchSubtextPre');
            $suffix = $this->get($subject . 'MatchSubtextPost');
            if ($prefix === '' && $suffix === '') {
                return;
            }
            $matcher = [$subject . 'Text', ['prefix' => $prefix, 'suffix' => $suffix]];
        } elseif ($type === 'regexp') {
            $regex = str_replace('@', '\\@', $this->get($subject . 'MatchRegexp'));
            if ($subject === 'URI') {
                // The path starts with a slash here
                $regex = preg_replace('/^\^/', '^/', $regex);
            }
            $matcher = ['Regex\\' . $subject, [
                'regex' => $regex,
                'itemNumber' => (int)$this->get($subject . 'MatchRegexpItem'),
            ]];
        } else {
            return;
        }
        $this->matchers[$matcher[0]] = $matcher[1];
        array_map([$this, 'reach'], $this->available);
    }

    private function addUriMap(): void
    {
        foreach ($this->getItems('URIMatchMapItems', 2) as [$uri, $siteAccess]) {
            $this->addToMap('Map\URI', $uri, $siteAccess);
        }
    }

    private function addHostMap(): void
    {
        $default = $this->get('HostMatchMethod') ?: 'strict';
        foreach ($this->getItems('HostMatchMapItems', 2) as $item) {
            $method = ($item[2] ?? '') ?: $default;
            if ($this->isHostSupported('HostMatchMapItems', $item[0], $method)) {
                $this->addToMap('Map\Host', $this->normalizeHost($item[0]), $item[1]);
            }
        }
    }

    private function addHostUriMap(): void
    {
        $default = $this->get('HostUriMatchMethodDefault') ?: 'strict';
        foreach ($this->getItems('HostUriMatchMapItems', 3) as $item) {
            [$host, $uri, $siteAccess] = $item;
            $uri = trim($uri, '/');
            $method = ($item[3] ?? '') ?: $default;
            if (!$this->isHostSupported('HostUriMatchMapItems', $host, $method)) {
                continue;
            }
            if (strpos($uri, '/') !== false) {
                $this->notes[] = sprintf(
                    'HostUriMatchMapItems: "%s" is more than one element of the path, which has no counterpart.',
                    $uri
                );
                continue;
            }
            if (!in_array($siteAccess, $this->available, true)) {
                continue;
            }
            $host = $this->normalizeHost($host);
            $key = "exponential/$host/$uri";
            if (!isset($this->matchers['Compound\LogicalAnd'][$key])) {
                $matchers = $uri === '' ? [] : ['Map\URI' => [$uri => $siteAccess]];
                $matchers['Map\Host'] = [$host => $siteAccess];
                $this->matchers['Compound\LogicalAnd'][$key] = ['matchers' => $matchers, 'match' => $siteAccess];
            }
            $this->reach($siteAccess);
        }
    }

    private function isHostSupported(
        string $setting,
        string $host,
        string $method
    ): bool {
        if ($method !== 'strict') {
            $this->notes[] = sprintf('%s: "%s" is matched by "%s", which has no counterpart.', $setting, $host, $method);

            return false;
        }
        if (preg_match('/:\d+$/', $host) === 1) {
            $this->notes[] = sprintf('%s: "%s" is matched with its port, which has no counterpart.', $setting, $host);

            return false;
        }

        return true;
    }

    private function addToMap(
        string $class,
        string $key,
        string $siteAccess
    ): void {
        if ($key === '' || !in_array($siteAccess, $this->available, true)) {
            return;
        }
        // The first item that matches decides
        $this->matchers[$class][$key] = $this->matchers[$class][$key] ?? $siteAccess;
        $this->reach($siteAccess);
    }

    private function reach(string $siteAccess): void
    {
        if (in_array($siteAccess, $this->available, true)) {
            $this->reachable[$siteAccess] = true;
        }
    }

    private function get(string $name): string
    {
        return $this->settings->getString(SettingsReader::GLOBAL_CONTEXT, 'site.ini', 'SiteAccessSettings', $name);
    }

    /**
     * @return list<string[]> the parts of the items that have at least $count
     */
    private function getItems(
        string $name,
        int $count
    ): array {
        $items = [];
        $values = $this->settings->getArray(SettingsReader::GLOBAL_CONTEXT, 'site.ini', 'SiteAccessSettings', $name);
        foreach ($values as $value) {
            $item = array_map('trim', explode(';', $value));
            if (count($item) >= $count) {
                $items[] = $item;
            }
        }

        return $items;
    }

    private function normalizeHost(string $host): string
    {
        $host = strtolower(rtrim($host, '.'));
        if (preg_match('/[\x80-\xff]/', $host) === 1 && function_exists('idn_to_ascii')) {
            $host = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $host;
        }

        return $host;
    }
}
