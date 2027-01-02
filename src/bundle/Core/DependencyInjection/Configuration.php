<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Bundle\Core\DependencyInjection;

use Ibexa\Bundle\Core\DependencyInjection\Configuration\ParserInterface;
use Ibexa\Bundle\Core\DependencyInjection\Configuration\RepositoryConfigParserInterface;
use Ibexa\Bundle\Core\DependencyInjection\Configuration\SiteAccessAware\Configuration as SiteAccessConfiguration;
use Ibexa\Bundle\Core\SiteAccess\SiteAccessConfigurationFilter;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

/**
 * @phpstan-import-type TRootNode from SiteAccessConfiguration
 */
class Configuration extends SiteAccessConfiguration
{
    public const array CUSTOM_TAG_ATTRIBUTE_TYPES = ['number', 'string', 'boolean', 'choice'];

    /** @var SiteAccessConfigurationFilter[] */
    private array $siteAccessConfigurationFilters;

    public function __construct(
        private readonly ParserInterface $mainSiteAccessConfigParser,
        private readonly RepositoryConfigParserInterface $mainRepositoryConfigParser
    ) {}

    /**
     * @param SiteAccessConfigurationFilter[] $filters
     */
    public function setSiteAccessConfigurationFilters(array $filters): void
    {
        $this->siteAccessConfigurationFilters = $filters;
    }

    /**
     * Generates the configuration tree builder.
     *
     * @phpstan-return TreeBuilder<'array'> The tree builder
     */
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('ibexa');

        $rootNode = $treeBuilder->getRootNode();

        $this->addRepositoriesSection($rootNode);
        $this->addSiteAccessSection($rootNode);
        $this->addHttpCacheSection($rootNode);
        $this->addRouterSection($rootNode);
        $this->addUrlAliasSection($rootNode);
        $this->addImagePlaceholderSection($rootNode);
        $this->addUrlWildcardsSection($rootNode);
        $this->addOrmSection($rootNode);
        $this->addUITranslationsSection($rootNode);
        $this->addInstallerSection($rootNode);
        $this->addSharedDatabaseSection($rootNode);

        // Delegate SiteAccess config to configuration parsers
        $this->mainSiteAccessConfigParser->addSemanticConfig($this->generateScopeBaseNode($rootNode));

        return $treeBuilder;
    }

    /**
     * @phpstan-param TRootNode $rootNode
     */
    public function addRepositoriesSection(ArrayNodeDefinition $rootNode): void
    {
        $repositoriesNode = $rootNode
            ->children()
                ->arrayNode('repositories')
                    ->info('Content repositories configuration')
                    ->example(
                        [
                            'main' => [
                                'storage' => [
                                    'engine' => 'legacy',
                                    'connection' => 'my_doctrine_connection_name',
                                ],
                            ],
                        ]
                    )
                    ->useAttributeAsKey('alias')
                    ->prototype('array')
                        ->beforeNormalization()
                            ->always(
                                // Setting default values
                                static function ($v): mixed {
                                    if ($v === null) {
                                        $v = [];
                                    }

                                    if (!isset($v['storage'])) {
                                        $v['storage'] = [];
                                    }

                                    if (!isset($v['search'])) {
                                        $v['search'] = [];
                                    }

                                    if (!isset($v['fields_groups']['list'])) {
                                        $v['fields_groups']['list'] = [];
                                    }

                                    if (!isset($v['options'])) {
                                        $v['options'] = [];
                                    }

                                    return $v;
                                }
                            )
                        ->end()
                        ->children();

        $this->mainRepositoryConfigParser->addSemanticConfig(
            $repositoriesNode
        );
    }

    /**
     * @phpstan-param TRootNode $rootNode
     */
    public function addSiteAccessSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('siteaccess')
                    ->info('SiteAccess configuration')
                    ->children()
                        ->arrayNode('list')
                            ->info('Available SiteAccess list')
                            ->example(['ibexa_demo_site', 'ibexa_demo_site_admin'])
                            ->isRequired()
                            ->requiresAtLeastOneElement()
                            ->prototype('scalar')->end()
                        ->end()
                        ->arrayNode('groups')
                            ->useAttributeAsKey('key')
                            ->info('SiteAccess groups. Useful to share settings between Siteaccess')
                            ->example(['ibexa_demo_group' => ['ibexa_demo_site', 'ibexa_demo_site_admin']])
                            ->prototype('array')
                                ->prototype('scalar')->end()
                            ->end()
                        ->end()
                        ->scalarNode('default_siteaccess')->isRequired()->info('Name of the default siteaccess')->end()
                        ->arrayNode('match')
                            ->info('Siteaccess match configuration. First key is the matcher class, value is passed to the matcher. Key can be a service identifier (prepended by "@"), or a FQ class name (prepended by "\\")')
                            ->example(
                                [
                                    'Map\\URI' => [
                                        'foo' => 'ibexa_demo_site',
                                        'ibexa_demo_site' => 'ibexa_demo_site',
                                        'ibexa_demo_site_admin' => 'ibexa_demo_site_admin',
                                    ],
                                    'Map\\Host' => [
                                        'ezpublish.dev' => 'ibexa_demo_site',
                                        'admin.ezpublish.dev' => 'ibexa_demo_site_admin',
                                    ],
                                    '\\My\\Custom\\Matcher' => [
                                        'some' => 'configuration',
                                    ],
                                    '@my.custom.matcher' => [
                                        'some' => 'other_configuration',
                                    ],
                                ]
                            )
                            ->isRequired()
                            ->useAttributeAsKey('key')
                            ->normalizeKeys(false)
                            ->prototype('array')
                                ->useAttributeAsKey('key')
                                ->beforeNormalization()
                                    ->always(
                                        static function ($v): mixed {
                                            // Value passed to the matcher should always be an array.
                                            // If value is not an array, we transform it to a hash, with 'value' as key.
                                            if (!is_array($v)) {
                                                return ['value' => $v];
                                            }

                                            // If passed value is a numerically indexed array, we must convert it into a hash.
                                            // See https://issues.ibexa.co/browse/EZP-21876
                                            if (array_keys($v) === range(0, count($v) - 1)) {
                                                $final = [];
                                                foreach ($v as $i => $val) {
                                                    $final["i$i"] = $val;
                                                }

                                                return $final;
                                            }

                                            return $v;
                                        }
                                    )
                                ->end()
                                ->normalizeKeys(false)
                                ->prototype('variable')->end()
                            ->end()
                        ->end()
                    ->end()
                    ->beforeNormalization()
                        ->always()->then(function ($v): mixed {
                            if (isset($this->siteAccessConfigurationFilters)) {
                                foreach ($this->siteAccessConfigurationFilters as $filter) {
                                    $v = $filter->filter($v);
                                }
                            }

                            return $v;
                        })
                    ->end()
                ->end()
                ->arrayNode('locale_conversion')
                    ->info('Locale conversion map between Cohesivo format (i.e. fre-FR) to POSIX (i.e. fr_FR). The key is the Cohesivo locale. Check locale.yml in IbexaCoreBundle to see natively supported locales.')
                    ->example(['fre-FR' => 'fr_FR'])
                    ->useAttributeAsKey('key')
                    ->normalizeKeys(false)
                    ->prototype('scalar')->end()
                ->end()
            ->end();
    }

    /**
     * @phpstan-param TRootNode $rootNode
     */
    private function addHttpCacheSection(ArrayNodeDefinition $rootNode): void
    {
        $purgeTypeInfo = <<<EOT
Http cache purge type.

Cache purge for content/locations is triggered when needed (e.g. on publish) and will result in one or several Http PURGE requests.
Can be "local", "http" or a valid symfony service id:
- If "local" is used, an Http PURGE request will be emulated when needed (e.g. when using Symfony internal reverse proxy).
- If "http" is used, a full HTTP PURGE/BAN is done to a real reverse proxy (Varnish, ..) depending on your config
- If custom symfony service id is used, then check documentation on that service for how it behaves and how you need to configure your system for it.

Response tagging, purging and custom purge types are provided by the ibexa/http-cache package, see its documentation.
EOT;

        $rootNode
            ->children()
                ->arrayNode('http_cache')
                    ->children()
                        ->scalarNode('purge_type')
                            ->info($purgeTypeInfo)
                            ->defaultValue('local')
                            ->beforeNormalization()
                                ->ifTrue(
                                    static function ($v): bool {
                                        $http = ['multiple_http' => true, 'single_http' => true];

                                        return isset($http[$v]);
                                    }
                                )
                                ->then(
                                    static function (): string {
                                        return 'http';
                                    }
                                )
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * @phpstan-param TRootNode $rootNode
     */
    private function addRouterSection(ArrayNodeDefinition $rootNode): void
    {
        $nonSAAwareInfo = <<<EOT
Route names that are not supposed to be SiteAccess aware, i.e. Routes pointing to asset generation (like assetic).
Note that you can just specify a prefix to match a selection of routes.
e.g. "_assetic_" will match "_assetic_*"
Defaults to ['_assetic_', '_wdt', '_profiler', '_configurator_']
EOT;
        $rootNode
            ->children()
                ->arrayNode('router')
                    ->children()
                        ->arrayNode('default_router')
                            ->children()
                                ->arrayNode('non_siteaccess_aware_routes')
                                    ->prototype('scalar')->end()
                                    ->info($nonSAAwareInfo)
                                    ->example(['my_route_name', 'some_prefix_'])
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                    ->info('Router related settings')
                ->end()
            ->end();
    }

    /**
     * Defines configuration the images placeholder generation.
     *
     * @phpstan-param TRootNode $rootNode
     */
    private function addImagePlaceholderSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('image_placeholder')
                    ->info('Configuration for strategy of replacing missing images')
                    ->useAttributeAsKey('name')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('provider')
                            ->end()
                            ->variableNode('options')
                                ->defaultValue([])
                            ->end()
                            ->booleanNode('verify_binary_data_availability')
                                ->info('Enable additional binary data availability check for source image. Will cause additional IO operation.')
                                ->defaultFalse()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Define Url Alias Slug converter Semantic Configuration.
     *
     * The configuration is available at:
     * <code>
     * ibexa:
     *     url_alias:
     *         slug_converter:
     *             transformation: name_of_transformation_group_to_use
     *             separator:  name_of_separator_to_use
     *             transformation_groups:
     *                 transformation_group_name: name of existing or new transformation group
     *                     commands : [] array of commands which will be added to group
     *                     cleanup_method: name_of_cleanup_method
     * </code>
     *
     * @phpstan-param TRootNode $rootNode
     */
    private function addUrlAliasSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('url_alias')
                    ->children()
                        ->arrayNode('slug_converter')
                            ->children()
                                ->scalarNode('transformation')->end()
                                ->scalarNode('separator')->end()
                                ->arrayNode('transformation_groups')
                                    ->arrayPrototype()
                                        ->children()
                                            ->arrayNode('commands')
                                                ->scalarPrototype()->end()
                                            ->end()
                                            ->scalarNode('cleanup_method')->end()
                                        ->end()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Defines configuration for Url Wildcards.
     *
     * The configuration is available at:
     * <code>
     * ibexa:
     *     url_wildcards:
     *         enabled: true
     * </code>
     *
     * @phpstan-param TRootNode $rootNode
     */
    private function addUrlWildcardsSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('url_wildcards')
                    ->children()
                        ->booleanNode('enabled')
                            ->info('Enable UrlWildcards support')
                            ->defaultFalse()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Defines configuration for Doctrine ORM.
     *
     * The configuration is available at:
     * <code>
     * ibexa:
     *     orm:
     *         entity_mappings:
     *              IbexaCoreBundle:
     *                  is_bundle: true
     *                  type: attribute
     *                  dir: Entity
     *                  prefix: Ibexa\Bundle\Core\Entity
     *
     * </code>
     *
     * @phpstan-param TRootNode $rootNode
     */
    private function addOrmSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('orm')
                    ->children()
                        ->arrayNode('entity_mappings')
                            ->info('Entity Mapping configuration compatible with Doctrine ORM bundle')
                            ->useAttributeAsKey('name')
                            ->defaultValue([])
                            ->arrayPrototype()
                                ->children()
                                    ->booleanNode('is_bundle')->defaultTrue()->end()
                                    ->booleanNode('mapping')->defaultTrue()->end()
                                    ->enumNode('type')
                                        ->values(['attribute', 'xml'])
                                        ->isRequired()
                                    ->end()
                                    ->scalarNode('dir')
                                        ->isRequired()
                                    ->end()
                                    ->scalarNode('prefix')
                                        ->isRequired()
                                    ->end()
                                ->end()
                            ->end()
                        ->end()
                        ->booleanNode('hide_platform_tables')
                            ->info(
                                'Whether "doctrine:migrations:diff", "doctrine:schema:update" and "doctrine:schema:validate" leave ' .
                                'out the tables of the platform. No entity describes these tables, so the commands would drop or ' .
                                'rebuild them. Recommended for new projects.'
                            )
                            ->defaultFalse()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Defines configuration for UI Translations.
     *
     * The configuration is available at:
     * <code>
     * ibexa:
     *     ui:
     *         translations:
     *              enabled: true
     *
     * </code>
     *
     * @phpstan-param TRootNode $rootNode
     */
    private function addUITranslationsSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('ui')
                    ->children()
                        ->arrayNode('translations')
                            ->children()
                                ->booleanNode('enabled')
                                    ->defaultFalse()
                                    ->info('When enabled UI will be translated based on translations from i18n package')
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Defines how the platform works on the database of an Exponential installation:
     *
     * ```yaml
     * ibexa:
     *     shared_database:
     *         names: exponential
     *         opaque_field_types: [ezprice, ezsrrating]
     *         currency: EUR
     *         node_or_subtree_policies: true
     * ```
     */
    private function addSharedDatabaseSection(ArrayNodeDefinition $rootNode): void
    {
        $rootNode
            ->children()
                ->arrayNode('shared_database')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->enumNode('names')
                            ->info(
                                'Whose names the tables, columns and field types have in the databases of the repositories. ' .
                                'With "exponential" the platform works on the tables of Exponential ("ezcontentobject") ' .
                                'without renaming them, so both can use the database. This covers the connections of the ' .
                                'repositories and of the file cluster. A connection the project defines for itself is not ' .
                                'translated; to switch it on for one, define a service of the class ' .
                                '"Ibexa\\Core\\Persistence\\Legacy\\SharedDatabase\\Doctrine\\NamesMiddleware" with the argument ' .
                                '"@Ibexa\\Core\\Persistence\\Legacy\\SharedDatabase\\ExponentialNames" and the tag ' .
                                '{name: doctrine.middleware, connection: <its name>, priority: -1000}.'
                            )
                            ->values(['platform', 'exponential'])
                            ->defaultValue('platform')
                        ->end()
                        ->scalarNode('exponential_root')
                            ->info(
                                'Root directory of the Exponential installation sharing the database. Its settings are read when the ' .
                                'container is built: siteaccesses, languages, tree root, storage and image aliases. ' .
                                'What is configured here for the same purpose wins. Run exponential:settings:show to see the result.'
                            )
                            ->example('/var/www/exponential')
                            ->defaultNull()
                        ->end()
                        ->booleanNode('used_by_exponential')
                            ->info(
                                'Whether an Exponential outside the project uses the database as well. Commands and migrations ' .
                                'that would change or remove its tables then stop. Nothing else changes: "names" says whose tables the ' .
                                'platform works on. "exponential_root" implies it.'
                            )
                            ->defaultFalse()
                        ->end()
                        ->arrayNode('opaque_field_types')
                            ->info(
                                'Identifiers of field types that only the Exponential kernel sharing the database implements. ' .
                                'Content with such fields can be loaded and edited; the stored data of the fields is kept. ' .
                                'Only ezprice, ezoption, ezmultioption, ezsrrating and ezmatrix are shown, read only.'
                            )
                            ->scalarPrototype()->end()
                        ->end()
                        ->scalarNode('currency')
                            ->info(
                                'ISO code of the currency of the prices, which Exponential does not store. ' .
                                'By default that of the country in the locale of the site.'
                            )
                            ->defaultNull()
                        ->end()
                        ->booleanNode('node_or_subtree_policies')
                            ->info(
                                'Whether a policy with both a Node and a Subtree limitation gives access to content that matches ' .
                                'either of them, as in Exponential. By default content has to match both.'
                            )
                            ->defaultFalse()
                        ->end()
                        ->integerNode('change_check_interval')
                            ->info(
                                'Seconds between two looks for changes made in Exponential, with "exponential_root". Users are ' .
                                'cached as long. 0 switches it off.'
                            )
                            ->defaultValue(2)
                            ->min(0)
                        ->end()
                        ->integerNode('content_check_interval')
                            ->info(
                                'Seconds between two looks for content that got another section, object state or main location in ' .
                                'Exponential, which reads whole tables. Longer on large sites, to take 1% of the time at most. ' .
                                '0 switches it off.'
                            )
                            ->defaultValue(30)
                            ->min(0)
                        ->end()
                        ->booleanNode('announce_changes')
                            ->info(
                                'Whether an Exponential with its own installation is told in the database about changes made in ' .
                                'the platform, so that it does not go on showing what it has cached. It needs ' .
                                '"SharedWithPlatform=enabled" in the block [ContentSettings] of its site.ini.'
                            )
                            ->defaultFalse()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * Defines configuration for the "ibexa:install" installer.
     */
    private function addInstallerSection(ArrayNodeDefinition $rootNode): ArrayNodeDefinition
    {
        return $rootNode
            ->children()
                ->arrayNode('installer')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('doctrine_migrations')
                            ->setDeprecated(
                                'ibexa/core',
                                '6.0',
                                'The "%path%.%node%" option is deprecated and has no effect, as "ibexa:install" always ' .
                                'runs the Doctrine Migrations. Remove it from your configuration.'
                            )
                            ->treatNullLike(['enabled' => true])
                            ->treatTrueLike(['enabled' => true])
                            ->treatFalseLike(['enabled' => false])
                            ->children()
                                ->booleanNode('enabled')->defaultTrue()->end()
                            ->end()
                            ->validate()
                                ->ifTrue(static fn (array $value): bool => $value['enabled'] === false)
                                ->thenInvalid(
                                    'Disabling "ibexa.installer.doctrine_migrations" is no longer supported, as "ibexa:install" ' .
                                    'always installs the database schema and the core bootstrap data by running the Doctrine Migrations.'
                                )
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }
}
