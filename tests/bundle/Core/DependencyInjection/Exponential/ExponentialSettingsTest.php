<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\DependencyInjection\Exponential;

use Doctrine\DBAL\DriverManager;
use Ibexa\Bundle\Core\Command\ShowExponentialSettingsCommand;
use Ibexa\Bundle\Core\DependencyInjection\Compiler\ExponentialNamesPass;
use Ibexa\Bundle\Core\DependencyInjection\Compiler\OpaqueFieldTypesPass;
use Ibexa\Bundle\Core\DependencyInjection\Configuration\ComplexSettings\ComplexSettingParser;
use Ibexa\Bundle\Core\DependencyInjection\Configuration\Parser;
use Ibexa\Bundle\Core\DependencyInjection\Exponential\LanguageAdvice;
use Ibexa\Bundle\Core\DependencyInjection\Exponential\SettingsMapper;
use Ibexa\Bundle\Core\DependencyInjection\Exponential\StorageAdvice;
use Ibexa\Bundle\Core\DependencyInjection\IbexaCoreExtension;
use Ibexa\Bundle\Core\EventListener\ChangeNoticeSubscriber;
use Ibexa\Bundle\Core\EventListener\ExponentialChangeListener;
use Ibexa\Core\IO\Flysystem\Adapter\SharedDirectoryFilesystemAdapter;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ChangeNotice;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\ConfigCache;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

#[CoversClass(SettingsMapper::class)]
#[CoversClass(IbexaCoreExtension::class)]
#[CoversClass(ShowExponentialSettingsCommand::class)]
#[CoversClass(LanguageAdvice::class)]
final class ExponentialSettingsTest extends TestCase
{
    private const string PREFIX = 'ibexa.site_access.config.';
    private const string STORAGE_ADAPTER = 'ibexa.core.io.flysystem.adapter.site_access_aware';

    /** @var ExponentialInstallation */
    private $installation;

    protected function setUp(): void
    {
        $this->installation = new ExponentialInstallation();
    }

    protected function tearDown(): void
    {
        $this->installation->remove();
    }

    public function testSiteAccessesAreTaken(): void
    {
        $container = $this->build();

        self::assertSame(['eng', 'ger', 'shop__fre'], $container->getParameter('ibexa.site_access.list'));
        self::assertSame('eng', $container->getParameter('ibexa.site_access.default'));
        self::assertSame(['exponential' => ['eng', 'ger', 'shop__fre']], $container->getParameter('ibexa.site_access.groups'));
        self::assertSame(
            [
                'Compound\LogicalAnd' => [
                    'exponential/shop.example.com/fr' => [
                        'matchers' => [
                            'Map\URI' => ['fr' => 'shop__fre'],
                            'Map\Host' => ['shop.example.com' => 'shop__fre'],
                        ],
                        'match' => 'shop__fre',
                    ],
                ],
                'Map\Host' => ['www.example.com' => 'eng', 'www.example.de' => 'ger'],
                'Map\URI' => ['ger' => 'ger', 'eng' => 'eng'],
                'Map\Port' => [8080 => 'ger'],
            ],
            $container->getParameter('ibexa.site_access.match_config')
        );
    }

    public function testProtectedSiteAccessesAreLeftOut(): void
    {
        $report = $this->getArray($this->build(), 'ibexa.shared_database.exponential_settings');

        self::assertSame(['intranet', 'editors', 'forgotten', 'admin'], array_keys($report['left_out']));
        self::assertStringContainsString('RequireUserLogin', $report['left_out']['intranet']);
        self::assertStringContainsString('administration', $report['left_out']['editors']);
        self::assertStringContainsString('No request reaches it', $report['left_out']['forgotten']);
        self::assertStringContainsString('RequireUserLogin', $report['left_out']['admin']);
    }

    public function testProtectedSiteAccessIsUsedWhenNamed(): void
    {
        $container = $this->build([['siteaccess' => ['list' => ['intranet', 'forgotten', 'own']]]]);

        self::assertEqualsCanonicalizing(
            ['intranet', 'forgotten', 'own', 'eng', 'ger', 'shop__fre'],
            $container->getParameter('ibexa.site_access.list')
        );
        $matchers = $this->getArray($container, 'ibexa.site_access.match_config');
        self::assertSame('intranet', $matchers['Map\URI']['intranet']);
        self::assertSame('intranet', $matchers['Map\Host']['intranet.example.com']);
        self::assertArrayNotHasKey('editors', $matchers['Map\URI']);
        self::assertArrayNotHasKey('admin', $matchers['Map\URI']);
        $report = $this->getArray($container, 'ibexa.shared_database.exponential_settings');
        self::assertArrayNotHasKey('intranet', $report['left_out']);
        self::assertStringContainsString('protects the siteaccess "intranet"', implode("\n", $report['notes']));
        // The project has it, Exponential never reaches it: its settings are not taken
        self::assertArrayHasKey('forgotten', $report['left_out']);
        self::assertSame('var/site', $container->getParameter(self::PREFIX . 'default.var_dir'));
        self::assertFalse($container->hasParameter(self::PREFIX . 'forgotten.var_dir'));
        self::assertSame(['eng-US', 'ger-DE', 'fre-FR'], $container->getParameter(self::PREFIX . 'own.languages'));
    }

    public function testSettingsAreTaken(): void
    {
        $container = $this->build();
        $root = $this->installation->getRoot();

        self::assertSame(['eng-US', 'ger-DE'], $container->getParameter(self::PREFIX . 'eng.languages'));
        self::assertSame(['ger-DE'], $container->getParameter(self::PREFIX . 'ger.languages'));
        self::assertSame(['fre-FR'], $container->getParameter(self::PREFIX . 'shop__fre.languages'));

        self::assertFalse($container->hasParameter(self::PREFIX . 'eng.content.tree_root.location_id'));
        self::assertSame(60, $container->getParameter(self::PREFIX . 'ger.content.tree_root.location_id'));
        self::assertSame(
            ['/Media', '/Users'],
            $container->getParameter(self::PREFIX . 'ger.content.tree_root.excluded_uri_prefixes')
        );
        self::assertSame(90, $container->getParameter(self::PREFIX . 'shop__fre.content.tree_root.location_id'));

        $storage = ['default' => ['var/site', 'storage'], 'ger' => ['var/site', 'ger_only']];
        foreach ($storage as $scope => [$varDir, $storageDir]) {
            self::assertSame($varDir, $container->getParameter(self::PREFIX . $scope . '.var_dir'));
            self::assertSame($storageDir, $container->getParameter(self::PREFIX . $scope . '.storage_dir'));
            self::assertSame($root . '/$var_dir$/$storage_dir$', $container->getParameter(self::PREFIX . $scope . '.io.root_dir'));
            self::assertSame(0664, $container->getParameter(self::PREFIX . $scope . '.io.permissions.files'));
            self::assertSame(0775, $container->getParameter(self::PREFIX . $scope . '.io.permissions.directories'));
            self::assertTrue($container->getParameter(self::PREFIX . $scope . '.io.serve_original_images'));
        }

        self::assertSame(SharedDirectoryFilesystemAdapter::class, $container->getDefinition(self::STORAGE_ADAPTER)->getClass());

        self::assertTrue($container->getParameter('ibexa.shared_database.node_or_subtree_policies'));
        self::assertTrue($container->getParameter(ExponentialNamesPass::PARAMETER));
        self::assertTrue($container->getParameter('ibexa.shared_database.path_prefix_accepted'));
        self::assertSame(
            ['ezstring', 'ezcountry', 'mydatatype'],
            $container->getParameter(OpaqueFieldTypesPass::DATA_TYPES_PARAMETER)
        );
    }

    public function testImageAliasesAreTaken(): void
    {
        $variations = $this->getArray($this->build(), self::PREFIX . 'ger.image_variations');

        self::assertSame(
            ['geometry/scalewidth' => [1200], 'geometry/crop' => [1200, 400, 0, 0]],
            $variations['wide']['filters']
        );
        self::assertSame(['geometry/scale' => [900, 900]], $variations['groß']['filters']);
        self::assertArrayNotHasKey('sharp', $variations);
        self::assertArrayNotHasKey('sharper', $variations);
        $report = $this->getArray($this->build(), 'ibexa.shared_database.exponential_settings');
        self::assertStringContainsString('"sharp" has no counterpart', implode("\n", $report['notes']));
        self::assertStringContainsString('"sharper" has no counterpart', implode("\n", $report['notes']));
    }

    public function testProjectWins(): void
    {
        $container = $this->build(
            [
                [
                    'siteaccess' => [
                        'default_siteaccess' => 'own',
                        'list' => ['own'],
                        'groups' => ['german' => ['ger']],
                        'match' => ['Map\URI' => ['eng' => 'own']],
                    ],
                    'shared_database' => ['names' => 'platform', 'node_or_subtree_policies' => false],
                ],
                [
                    'system' => [
                        'german' => ['languages' => ['fre-FR'], 'content' => ['tree_root' => ['location_id' => 7]]],
                        'shop__fre' => ['var_dir' => 'var/mine', 'image_variations' => ['wide' => ['reference' => null, 'filters' => []]]],
                    ],
                ],
            ],
            [self::PREFIX . 'eng.languages' => ['eng-GB']]
        );

        self::assertSame('own', $container->getParameter('ibexa.site_access.default'));
        self::assertSame(
            ['eng' => 'own', 'ger' => 'ger'],
            $this->getArray($container, 'ibexa.site_access.match_config')['Map\URI']
        );
        self::assertSame('Map\URI', array_keys($this->getArray($container, 'ibexa.site_access.match_config'))[0]);
        self::assertFalse($container->getParameter('ibexa.shared_database.node_or_subtree_policies'));
        self::assertFalse($container->getParameter(ExponentialNamesPass::PARAMETER));
        self::assertSame(['fre-FR'], $container->getParameter(self::PREFIX . 'german.languages'));
        self::assertSame(['fre-FR'], $container->getParameter(self::PREFIX . 'ger.languages'));
        self::assertFalse($container->hasParameter(self::PREFIX . 'ger.content.tree_root.location_id'));
        self::assertSame(['eng-GB'], $container->getParameter(self::PREFIX . 'eng.languages'));
        self::assertSame('var/mine', $container->getParameter(self::PREFIX . 'shop__fre.var_dir'));
        self::assertSame(
            '%webroot_dir%/$var_dir$/$storage_dir$',
            $container->getParameter(self::PREFIX . 'shop__fre.io.root_dir')
        );
        self::assertSame(0644, $container->getParameter(self::PREFIX . 'shop__fre.io.permissions.files'));
        self::assertSame(0664, $container->getParameter(self::PREFIX . 'eng.io.permissions.files'));
        self::assertFalse($container->getParameter(self::PREFIX . 'shop__fre.io.serve_original_images'));
        self::assertTrue($container->getParameter(self::PREFIX . 'eng.io.serve_original_images'));
        self::assertSame([], $this->getArray($container, self::PREFIX . 'shop__fre.image_variations')['wide']['filters']);
    }

    public function testDirectoryOfAClusterIsNotTaken(): void
    {
        $this->installation->write(
            'settings/override/file.ini.append.php',
            "[ClusteringSettings]\nFileHandler=eZDFSFileHandler\n[eZDFSClusteringSettings]\nDBPassword=do-not-tell\n"
        );
        $container = $this->build();

        self::assertSame('var/site', $container->getParameter(self::PREFIX . 'eng.var_dir'));
        self::assertSame('%webroot_dir%/$var_dir$/$storage_dir$', $container->getParameter(self::PREFIX . 'default.io.root_dir'));
        self::assertSame(0644, $container->getParameter(self::PREFIX . 'default.io.permissions.files'));
        self::assertFalse($container->getParameter(self::PREFIX . 'default.io.serve_original_images'));
        $display = $this->show($container)->getDisplay();
        self::assertStringContainsString('io.binarydata_handler', $display);
        self::assertStringNotContainsString('are stored in the Exponential installation', $display);
        self::assertStringNotContainsString(ExponentialInstallation::SECRET, $display);
    }

    public function testNothingChangesWithoutTheSetting(): void
    {
        $config = [['siteaccess' => ['default_siteaccess' => 'own', 'list' => ['own'], 'match' => null]]];
        $container = $this->build($config, [], null);

        self::assertSame(['own'], $container->getParameter('ibexa.site_access.list'));
        self::assertNull($container->getParameter('ibexa.shared_database.exponential_settings'));
        self::assertFalse($container->hasDefinition(ExponentialChangeListener::class));
        self::assertSame(LocalFilesystemAdapter::class, $container->getDefinition(self::STORAGE_ADAPTER)->getClass());
        self::assertFalse($container->hasParameter(OpaqueFieldTypesPass::DATA_TYPES_PARAMETER));
        self::assertStringNotContainsString($this->installation->getRoot(), serialize($container->getParameterBag()->all()));
        foreach ($container->getResources() as $resource) {
            self::assertStringNotContainsString($this->installation->getRoot(), (string)$resource);
        }
    }

    #[DataProvider('provideWrongRoots')]
    public function testWrongRootIsOneClearError(
        string $root,
        string $message
    ): void {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageMatches('/ibexa\.shared_database\.exponential_root.*' . $message . '/s');

        $this->build([], [], str_replace('{root}', $this->installation->getRoot(), $root));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideWrongRoots(): iterable
    {
        yield 'empty' => ['', 'is empty'];
        yield 'missing' => ['{root}/missing', 'exists and can be read'];
        yield 'a file' => ['{root}/settings/site.ini', 'exists and can be read'];
        yield 'another directory' => ['{root}/extension', 'site\.ini" is missing'];
    }

    public function testNoUsableSiteAccessIsAnError(): void
    {
        $this->installation->write('settings/override/site.ini.append.php', <<<'INI'
            [SiteSettings]
            DefaultAccess=admin
            [SiteAccessSettings]
            AvailableSiteAccessList[]=admin
            INI);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageMatches('/exponential_root.*admin.*RequireUserLogin.*ibexa\.siteaccess\.list/s');

        $this->build();
    }

    public function testSecretsAreNeitherInTheContainerNorShown(): void
    {
        $container = $this->build();
        $tester = $this->show($container);

        self::assertStringNotContainsString(ExponentialInstallation::SECRET, serialize($container->getParameterBag()->all()));
        self::assertStringNotContainsString(ExponentialInstallation::SECRET, serialize($container->getExtensionConfig('ibexa')));
        self::assertStringNotContainsString(ExponentialInstallation::SECRET, serialize($container->getResources()));
        self::assertStringNotContainsString(ExponentialInstallation::SECRET, $tester->getDisplay());
    }

    public function testInstallationIsNotChanged(): void
    {
        $state = $this->installation->getState();

        $this->show($this->build());

        self::assertSame($state, $this->installation->getState());
    }

    public function testCommandTellsWhatIsUsed(): void
    {
        $tester = $this->show($this->build([['system' => ['ger' => ['languages' => ['ger-DE']]]]]));
        $display = (string)preg_replace('/\s+/', ' ', $tester->getDisplay());

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('eng, ger, shop__fre', $display);
        self::assertStringContainsString('ger languages (set by the project)', $display);
        self::assertStringContainsString('are stored in the Exponential installation', $display);
        self::assertStringContainsString('intranet Exponential protects it with a login', $display);
        self::assertStringContainsString('The container has the current settings', $display);
    }

    public function testStorageOfTheProjectIsPointedOut(): void
    {
        $container = $this->build(
            [['system' => ['default' => ['var_dir' => 'var/site'], 'ger' => ['storage_dir' => 'files']]]],
            [self::PREFIX . 'eng.storage_dir' => 'own']
        );
        $report = $this->getArray($container, 'ibexa.shared_database.exponential_settings');

        self::assertSame(
            [
                'ibexa.system.default.var_dir: var/site',
                'parameters: ' . self::PREFIX . 'eng.storage_dir',
                'ibexa.system.ger.storage_dir: files',
            ],
            $report['storage_settings']
        );
        $display = (string)preg_replace('/\s+/', ' ', $this->show($container)->getDisplay());
        self::assertStringContainsString('not shared with Exponential for: default, eng, ger, shop__fre', $display);
        self::assertStringContainsString('remove: ibexa.system.default.var_dir: var/site', $display);
        self::assertStringNotContainsString('are stored in the Exponential installation', $display);
    }

    public function testNoAdviceWhenTheStorageIsShared(): void
    {
        $report = $this->getArray($this->build(), 'ibexa.shared_database.exponential_settings');

        self::assertSame([], $report['storage_settings']);
        self::assertSame([], StorageAdvice::get($report));
        self::assertStringContainsString('"ibexa.shared_database.exponential_root"', implode(' ', StorageAdvice::get(null)));
    }

    public function testLanguagesExponentialDoesNotUseArePointedOut(): void
    {
        $container = $this->build(
            [[
                'siteaccess' => ['list' => ['own'], 'groups' => ['own_group' => ['own']]],
                'system' => [
                    'own_group' => ['languages' => ['eng-GB', 'ger-DE']],
                    'ger' => ['languages' => ['ger-DE']],
                ],
            ]],
            [self::PREFIX . 'eng.languages' => ['pol-PL']]
        );

        self::assertEquals(
            [
                'ibexa.system.own_group.languages' => ['eng-GB'],
                'parameters: ' . self::PREFIX . 'eng.languages' => ['pol-PL'],
            ],
            $this->getArray($container, 'ibexa.shared_database.exponential_settings')['language_settings']
        );
        $display = (string)preg_replace('/\s+/', ' ', $this->show($container)->getDisplay());
        self::assertStringContainsString('ibexa.system.own_group.languages: eng-GB', $display);
        self::assertStringNotContainsString('ibexa.system.ger.languages', $display);
    }

    public function testNoAdviceWhenExponentialUsesTheLanguages(): void
    {
        $display = (string)preg_replace('/\s+/', ' ', $this->show($this->build())->getDisplay());

        self::assertStringNotContainsString('names languages that no siteaccess', $display);
    }

    public function testLanguagesTheProjectLeavesOutArePointedOut(): void
    {
        // Exponential: eng has eng-US and ger-DE, ger has ger-DE, shop__fre has fre-FR
        $container = $this->build(
            [[
                'siteaccess' => ['groups' => ['german' => ['ger']]],
                'system' => ['german' => ['languages' => ['ger-DE']], 'shop__fre' => ['languages' => ['ger-DE']]],
            ]],
            [self::PREFIX . 'eng.languages' => ['ger-DE']]
        );

        self::assertSame(
            [
                'eng' => ['languages' => ['eng-US'], 'settings' => ['parameters: ' . self::PREFIX . 'eng.languages']],
                'shop__fre' => ['languages' => ['fre-FR'], 'settings' => ['ibexa.system.shop__fre.languages']],
            ],
            $this->getArray($container, 'ibexa.shared_database.exponential_settings')['missing_languages']
        );
        $tester = $this->show($container);
        $display = (string)preg_replace('/[\s!]+/', ' ', $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('that the project leaves out: eng: eng-US shop__fre: fre-FR', $display);
        self::assertStringContainsString('the status 404', $display);
        self::assertStringContainsString('remove these settings of the project, or add the languages to them: ', $display);
        self::assertStringNotContainsString('names languages that no siteaccess', $display);
    }

    public function testNoHintWhenTheProjectLeavesOutNoLanguage(): void
    {
        $configs = [
            'no setting of the project' => [],
            // The platform joins the languages of all scopes
            'a wider scope has the others' => [['system' => [
                'default' => ['languages' => ['fre-FR', 'eng-US', 'ger-DE']],
                'eng' => ['languages' => ['ger-DE']],
            ]]],
        ];
        foreach ($configs as $name => $config) {
            $container = $this->build($config);
            $report = $this->getArray($container, 'ibexa.shared_database.exponential_settings');

            self::assertSame([], $report['missing_languages'], $name);
            self::assertSame([], LanguageAdvice::getMissing($report), $name);
            self::assertStringNotContainsString('leaves out', $this->show($container)->getDisplay(), $name);
        }
        self::assertSame([], LanguageAdvice::getMissing(null));
    }

    public function testCommandTellsThatSettingsHaveChanged(): void
    {
        $container = $this->build();
        $this->installation->write('settings/siteaccess/eng/content.ini.append.php', "[NodeSettings]\nRootNode=77\n");

        self::assertStringContainsString('Run cache:clear', $this->show($container)->getDisplay());
    }

    public function testCommandWithoutTheSetting(): void
    {
        $tester = new CommandTester(new ShowExponentialSettingsCommand(null, []));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('is not set', $tester->getDisplay());
    }

    public function testCommandWithoutADatabase(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => '/dev/null/missing.db']);
        $tester = new CommandTester(new ShowExponentialSettingsCommand(null, [], $connection));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
    }

    /**
     * In debug mode the container is built again when one of its resources is not fresh.
     */
    #[DataProvider('provideChanges')]
    public function testContainerIsNotFreshAfterAChange(
        string $path,
        ?string $contents,
        bool $isFresh
    ): void {
        $past = time() - 10;
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->installation->getRoot(), \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        ) as $file) {
            touch((string)$file, $past);
        }
        $cache = new ConfigCache($this->installation->getRoot() . '/../' . basename($this->installation->getRoot()) . '.php', true);
        $cache->write('', $this->build()->getResources());

        touch($cache->getPath(), $past + 5);

        try {
            $contents === null ? $this->installation->rename($path, $path . '.old') : $this->installation->write($path, $contents);
            clearstatcache();
            self::assertSame($isFresh, $cache->isFresh());
        } finally {
            foreach (['', '.meta'] as $suffix) {
                unlink($cache->getPath() . $suffix);
            }
        }
    }

    /**
     * @return iterable<string, array{string, string|null, bool}>
     */
    public static function provideChanges(): iterable
    {
        yield 'changed file' => ['settings/override/site.ini.append.php', "[SiteSettings]\n", false];
        yield 'removed file' => ['settings/siteaccess/eng/site.ini.append.php', null, false];
        yield 'new file of a siteaccess' => ['settings/siteaccess/eng/content.ini.append.php', "[NodeSettings]\n", false];
        yield 'new file of an extension' => ['extension/early/settings/content.ini.append.php', "[NodeSettings]\n", false];
        yield 'new siteaccess directory of an extension' => ['extension/early/settings/siteaccess/eng/site.ini', "[SiteSettings]\n", false];
        yield 'changed included file' => ['settings/siteaccess/shop__fre/shared/b.ini', "[FileSettings]\nVarDir=var/other\n", false];
        yield 'new included file' => ['settings/siteaccess/shop__fre/shared/c.ini', "[FileSettings]\nVarDir=var/other\n", false];
        yield 'environment' => ['config.env.php', "<?php define('EXP_ENV', 'dev');", false];
        yield 'another file' => ['settings/override/shop.ini.append.php', "[A]\n", true];
    }

    public function testChangesOfExponentialAreLookedFor(): void
    {
        $container = $this->build();
        self::assertSame(2, $container->getParameter('ibexa.shared_database.change_check_interval'));
        self::assertSame(30, $container->getParameter('ibexa.shared_database.content_check_interval'));
        self::assertTrue($container->hasDefinition(ExponentialChangeListener::class));
        $listener = $container->getDefinition(ExponentialChangeListener::class);
        self::assertTrue($listener->hasTag('kernel.event_subscriber'));

        $container = $this->build([
            ['shared_database' => ['change_check_interval' => 0, 'content_check_interval' => 5]],
        ]);
        self::assertSame(0, $container->getParameter('ibexa.shared_database.change_check_interval'));
        self::assertSame(5, $container->getParameter('ibexa.shared_database.content_check_interval'));
    }

    public function testExponentialIsOnlyToldAboutChangesWithTheSetting(): void
    {
        $container = $this->build();
        self::assertFalse($container->getParameter('ibexa.shared_database.announce_changes'));
        self::assertFalse($container->hasDefinition(ChangeNotice::class));
        self::assertFalse($container->hasDefinition(ChangeNoticeSubscriber::class));

        // It does not need the files of Exponential
        $container = $this->build([[
            'siteaccess' => ['default_siteaccess' => 'own', 'list' => ['own'], 'match' => null],
            'shared_database' => ['announce_changes' => true],
        ]], [], null);
        self::assertTrue($container->getParameter('ibexa.shared_database.announce_changes'));
        self::assertTrue($container->hasDefinition(ChangeNotice::class));
        self::assertTrue($container->getDefinition(ChangeNoticeSubscriber::class)->hasTag('kernel.event_subscriber'));
    }

    /**
     * @param array<int, array<string, mixed>> $configs
     * @param array<string, mixed> $parameters
     */
    private function build(
        array $configs = [],
        array $parameters = [],
        ?string $root = '{root}'
    ): ContainerBuilder {
        $container = new ContainerBuilder(new ParameterBag($parameters + [
            'kernel.debug' => false,
            'kernel.environment' => 'test',
            'kernel.project_dir' => '/project',
            'kernel.cache_dir' => '/project/var/cache',
            'kernel.bundles' => [],
            'kernel.bundles_metadata' => [],
            'webroot_dir' => '/project/public',
        ]));
        $container->setResourceTracking(true);
        $extension = new IbexaCoreExtension([
            new Parser\Common(),
            new Parser\Languages(),
            new Parser\IO(new ComplexSettingParser()),
            new Parser\Image(),
            new Parser\Content(),
        ]);
        $container->registerExtension($extension);
        if ($root !== null) {
            $configs[] = [
                'shared_database' => ['exponential_root' => str_replace('{root}', $this->installation->getRoot(), $root)],
            ];
        }
        foreach ($configs as $config) {
            $container->loadFromExtension('ibexa', $config);
        }
        $extension->prepend($container);
        $extension->load($container->getExtensionConfig('ibexa'), $container);

        return $container;
    }

    /**
     * @return array<string, mixed>
     */
    private function getArray(
        ContainerBuilder $container,
        string $name
    ): array {
        $value = $container->getParameter($name);
        self::assertIsArray($value);

        return $value;
    }

    private function show(ContainerBuilder $container): CommandTester
    {
        $tester = new CommandTester(new ShowExponentialSettingsCommand(
            $this->getArray($container, 'ibexa.shared_database.exponential_settings'),
            []
        ));
        $tester->execute([]);

        return $tester;
    }
}
