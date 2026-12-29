<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\DependencyInjection\Exponential;

use Symfony\Component\Filesystem\Filesystem;

/**
 * A directory with the settings files of an Exponential installation that uses every way to override a setting.
 */
final class ExponentialInstallation
{
    public const string SECRET = 'do-not-tell';

    private const array DEFAULTS = [
        'settings/site.ini' => <<<'INI'
            #?ini charset="utf-8"?
            [ExtensionSettings]
            ExtensionDirectory=extension
            AdditionalExtensionDirectories[]
            ExtensionOrdering=enabled
            RequiredExtensions[]
            ActiveExtensions[]
            ActiveAccessExtensions[]

            [DatabaseSettings]
            User=root
            Password=do-not-tell

            [SiteSettings]
            DefaultAccess=admin
            IndexPage=/content/view/full/2/

            [SiteAccessSettings]
            RequireUserLogin=true
            AvailableSiteAccessList[]
            MatchOrder=uri;host;port
            URIMatchType=map
            URIMatchMapItems[]
            HostMatchType=map
            HostMatchMapItems[]
            HostUriMatchMapItems[]
            HostUriMatchMethodDefault=strict
            PathPrefix=
            PathPrefixExclude[]

            [PortAccessSettings]

            [DesignSettings]
            SiteDesign=standard
            AdditionalSiteDesignList[]

            [RegionalSettings]
            ContentObjectLocale=eng-US
            SiteLanguageList[]

            [FileSettings]
            StorageDir=storage
            StorageDirPermissions=0777
            StorageFilePermissions=0666
            VarDir=var
            INI,
        'settings/content.ini' => <<<'INI'
            [NodeSettings]
            RootNode=2

            [DataTypeSettings]
            AvailableDataTypes[]
            AvailableDataTypes[]=ezstring
            INI,
        'settings/image.ini' => <<<'INI'
            [AliasSettings]
            AliasList[]
            AliasList[]=reference
            AliasList[]=small

            [reference]
            Filters[]
            Filters[]=geometry/scaledownonly=600;600

            [small]
            Reference=reference
            Filters[]=geometry/scaledownonly=100;100
            INI,
    ];

    /** The settings of the sites, on top of the defaults. */
    public const array SETTINGS = [
        'settings/override/site.ini.append.php' => <<<'INI'
            <?php /* #?ini charset="utf-8"?

            [ExtensionSettings]
            AdditionalExtensionDirectories[]=more_extensions
            RequiredExtensions[]
            RequiredExtensions[]=base
            RequiredExtensions[]=not_installed
            ActiveExtensions[]
            ActiveExtensions[]=late
            ActiveExtensions[]=Early
            ActiveExtensions[]=sites

            [SiteSettings]
            DefaultAccess=eng

            [DatabaseSettings]
            Password=do-not-tell
            SecretKey=do-not-tell

            [SiteAccessSettings]
            AvailableSiteAccessList[]
            AvailableSiteAccessList[]=eng
            AvailableSiteAccessList[]=ger
            AvailableSiteAccessList[]=shop__fre
            AvailableSiteAccessList[]=intranet
            AvailableSiteAccessList[]=editors
            AvailableSiteAccessList[]=forgotten
            AvailableSiteAccessList[]=admin
            MatchOrder=host_uri;host;uri;port
            URIMatchMapItems[]=ger;ger
            URIMatchMapItems[]=eng;eng
            URIMatchMapItems[]=intranet;intranet
            URIMatchMapItems[]=editors;editors
            URIMatchMapItems[]=admin;admin
            URIMatchMapItems[]=unknown;not_available
            HostMatchMapItems[]=WWW.example.com;eng
            HostMatchMapItems[]=www.example.de;ger
            HostMatchMapItems[]=intranet.example.com;intranet
            HostMatchMapItems[]=example.;ger;start
            HostUriMatchMapItems[]=shop.example.com;fr;shop__fre
            HostUriMatchMapItems[]=shop.example.com;fr/deep;shop__fre

            [PortAccessSettings]
            8080=ger

            [FileSettings]
            VarDir=var/site
            StorageFilePermissions=0664
            StorageDirPermissions=0775
            */ ?>
            INI,
        // Only used in the environment "dev"
        'settings/override/content.ini.append.dev.php' => "[NodeSettings]\nRootNode=33\n",
        'settings/override/content.ini.append.php' => <<<'INI'
            [DataTypeSettings]
            AvailableDataTypes[]=ezcountry
            AvailableDataTypes[]=mydatatype
            INI,
        'settings/siteaccess/eng/site.ini.append.php' => <<<'INI'
            [SiteAccessSettings]
            RequireUserLogin=false
            [RegionalSettings]
            SiteLanguageList[]=eng-US
            SiteLanguageList[]=ger-DE
            INI,
        'settings/siteaccess/ger/site.ini.append.php' => <<<'INI'
            [ExtensionSettings]
            ActiveAccessExtensions[]=ger_only
            [SiteSettings]
            IndexPage=/content/view/full/60/
            [SiteAccessSettings]
            RequireUserLogin=false
            PathPrefix=Germany
            PathPrefixExclude[]=Media
            PathPrefixExclude[]=Users
            [RegionalSettings]
            ContentObjectLocale=ger-DE
            SiteLanguageList[]
            INI,
        // A comment, a windows line end and an old charset
        'settings/siteaccess/ger/image.ini.append' => "#?ini charset=\"iso-8859-1\"?\n[AliasSettings]\r\n"
            . "AliasList[]=gro\xdf\nAliasList[]=wide ##the widest\nAliasList[]=sharp\nAliasList[]=sharper\n"
            . "[wide]\nReference=\nFilters[]=geometry/scalewidth=1200\nFilters[]=geometry/crop=1200;400;0;0\n"
            . "[gro\xdf]\nFilters[]=geometry/scale=900;900\n[sharp]\nFilters[]=filter/sharpen=1\n"
            . "[sharper]\nReference=sharp\nFilters[]=geometry/scale=10;10\n",
        'settings/siteaccess/shop__fre/site.ini.append.php' => <<<'INI'
            [SiteAccessSettings]
            RequireUserLogin=false
            ExtensionSettingsSiteAccess=shop_base
            [Include shared/*.ini]
            [SiteSettings]
            IndexPage=/shop/start
            [RegionalSettings]
            SiteLanguageList[]=fre-FR
            INI,
        'settings/siteaccess/shop__fre/shared/a.ini' => "[FileSettings]\nVarDir=var/from_a\n",
        'settings/siteaccess/shop__fre/shared/b.ini' => "[FileSettings]\nVarDir=var/shop\n[Include *.ini]\n",
        'settings/siteaccess/shop__fre/content.ini.append.php' => "[NodeSettings]\nRootNode=90\n",
        'settings/siteaccess/editors/site.ini.append.php' => <<<'INI'
            [SiteAccessSettings]
            RequireUserLogin=false
            [DesignSettings]
            AdditionalSiteDesignList[]=myeditor
            INI,
        'settings/siteaccess/admin/site.ini.append.php' => "[DesignSettings]\nSiteDesign=admin4\n",

        // Loaded before "late", which requires it and is named first in the setting
        'extension/early/settings/site.ini.append.php' => "[DesignSettings]\nSiteDesign=early\nAdditionalSiteDesignList[]=early\n",
        'extension/late/extension.xml' => <<<'XML'
            <?xml version="1.0"?>
            <software><dependencies>
                <requires><extension name="early"/></requires>
                <uses><extension name="missing"/></uses>
                <extends><extension name="sites"/></extends>
            </dependencies></software>
            XML,
        'extension/late/settings/site.ini.append.php' => "[DesignSettings]\nSiteDesign=late\nAdditionalSiteDesignList[]=late\n",
        'extension/late/settings/image.ini' => "[small]\nFilters[]\nFilters[]=geometry/scaledownonly=120;120\n",
        'extension/base/settings/site.ini.append.php' => "[DesignSettings]\nSiteDesign=lower_root\n",
        'more_extensions/base/settings/site.ini.append.php' => "[DesignSettings]\nAdditionalSiteDesignList[]=base\n",
        'extension/sites/settings/site.ini.append.php' => "[DesignSettings]\nAdditionalSiteDesignList[]=sites\n",
        'extension/sites/settings/siteaccess/shop__fre/site.ini.append.php' => "[DesignSettings]\nSiteDesign=shop\n",
        'extension/sites/settings/siteaccess/shop_base/site.ini.append.php' => "[DesignSettings]\nAdditionalSiteDesignList[]=shop_base\n",
        'extension/sites/settings/override/site.ini.append.php' => "[DesignSettings]\nAdditionalSiteDesignList[]=sites_override\nSiteDesign=over\n",
        'extension/sites/settings/override__shop/site.ini.append.php' => "[DesignSettings]\nAdditionalSiteDesignList[]=shop_group\n",
        'extension/ger_only/settings/site.ini.append.php' => "[DesignSettings]\nSiteDesign=ger\n[FileSettings]\nStorageDir=ger_only\n",
        'extension/ger_only/settings/siteaccess/ger/content.ini.append.php' => "[DataTypeSettings]\nAvailableDataTypes[]=gertype\n",
        'extension/not_active/settings/site.ini.append.php' => "[DesignSettings]\nSiteDesign=wrong\n",
    ];

    /** @var string */
    private $root;

    /**
     * @param array<string, string> $settings on top of the defaults
     */
    public function __construct(array $settings = self::SETTINGS)
    {
        $this->root = sys_get_temp_dir() . '/' . uniqid('exponential', true);
        foreach (array_merge(self::DEFAULTS, $settings) as $path => $contents) {
            $this->write($path, $contents);
        }
    }

    public function getRoot(): string
    {
        return $this->root;
    }

    public function write(
        string $path,
        string $contents
    ): void {
        (new Filesystem())->dumpFile($this->root . '/' . $path, $contents);
    }

    public function rename(
        string $path,
        string $newPath
    ): void {
        (new Filesystem())->rename($this->root . '/' . $path, $this->root . '/' . $newPath);
    }

    /**
     * Makes Exponential's own classes run in the installation, with all its default settings.
     */
    public function addKernel(string $kernel): void
    {
        $files = new Filesystem();
        foreach (glob($kernel . '/settings/*.ini') ?: [] as $file) {
            $files->copy($file, $this->root . '/settings/' . basename($file), true);
        }
        $files->copy($kernel . '/autoload.php', $this->root . '/autoload.php');
        foreach (['autoload', 'kernel', 'lib', 'share'] as $directory) {
            $files->symlink($kernel . '/' . $directory, $this->root . '/' . $directory);
        }
    }

    /**
     * Files and their contents, to see that nothing was changed.
     */
    public function getState(): string
    {
        $state = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $path => $file) {
            $state[$path] = $file->isFile() ? md5_file($path) . $file->getMTime() : '';
        }
        ksort($state);

        return serialize($state);
    }

    public function remove(): void
    {
        (new Filesystem())->remove($this->root);
    }
}
