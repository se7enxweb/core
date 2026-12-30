<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Ibexa\Bundle\Core\DependencyInjection\Exponential\SettingsReader;
use Ibexa\Tests\Bundle\Core\DependencyInjection\Exponential\ExponentialInstallation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The settings of an installation are the ones Exponential's own classes give.
 */
final class ReadSettingsTest extends TestCase
{
    /** @var ExponentialInstallation|null */
    private $installation;

    protected function tearDown(): void
    {
        if ($this->installation !== null) {
            $this->installation->remove();
        }
    }

    #[DataProvider('provideEnvironments')]
    public function testSettingsAreTheOnesOfExponential(?string $environment): void
    {
        $kernel = getenv('EXPONENTIAL_DIR');
        if ($kernel === false || $kernel === '') {
            self::markTestSkipped('EXPONENTIAL_DIR is not set.');
        }
        $this->installation = new ExponentialInstallation();
        $this->installation->addKernel($kernel);
        if ($environment !== null) {
            $this->installation->write('config.env.php', "<?php\ndefine('EXP_ENV', '$environment');\n");
        }

        $settings = new SettingsReader($this->installation->getRoot());
        $siteAccesses = $settings->getArray('', 'site.ini', 'SiteAccessSettings', 'AvailableSiteAccessList');
        array_unshift($siteAccesses, SettingsReader::GLOBAL_CONTEXT);
        $process = new Process(
            [PHP_BINARY, '-d', 'memory_limit=1G', __DIR__ . '/_fixtures/read_settings.php', json_encode($siteAccesses, JSON_THROW_ON_ERROR)],
            $this->installation->getRoot()
        );
        $process->mustRun();
        $expected = json_decode(explode("\nRESULT", $process->getOutput())[1] ?? '', true);
        self::assertIsArray($expected, $process->getOutput());

        self::assertSame($environment, $settings->getEnvironment());
        self::assertSame(array_values($siteAccesses), array_map('strval', array_keys($expected)));
        $count = 0;
        foreach ($expected as $siteAccess => $files) {
            foreach ($files as $file => $groups) {
                foreach ($this->selectSettings($file, $groups) as [$group, $name]) {
                    $value = $groups[$group][$name] ?? null;
                    $actual = is_array($value)
                        ? $settings->getArray((string)$siteAccess, $file, $group, $name)
                        : $settings->getString((string)$siteAccess, $file, $group, $name);
                    self::assertSame(
                        is_array($value) ? array_map('trim', $value) : trim((string)$value),
                        $actual,
                        "$siteAccess: $file [$group] $name"
                    );
                    ++$count;
                }
            }
        }
        self::assertGreaterThan(100, $count);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function provideEnvironments(): iterable
    {
        yield 'no environment' => [null];
        yield 'an environment' => ['dev'];
    }

    /**
     * @param array<string, array<string, mixed>> $groups
     *
     * @return iterable<array{string, string}>
     */
    private function selectSettings(
        string $file,
        array $groups
    ): iterable {
        $names = [
            'site.ini' => [
                'DesignSettings' => ['SiteDesign', 'AdditionalSiteDesignList'],
                'FileSettings' => ['VarDir', 'StorageDir', 'StorageFilePermissions', 'StorageDirPermissions'],
                'RegionalSettings' => ['ContentObjectLocale', 'SiteLanguageList'],
                'SiteAccessSettings' => [
                    'AvailableSiteAccessList',
                    'HostMatchMapItems',
                    'HostUriMatchMapItems',
                    'MatchOrder',
                    'PathPrefix',
                    'PathPrefixExclude',
                    'RequireUserLogin',
                    'URIMatchMapItems',
                    'URIMatchType',
                ],
                'SiteSettings' => ['DefaultAccess', 'IndexPage'],
            ],
            'content.ini' => ['DataTypeSettings' => ['AvailableDataTypes'], 'NodeSettings' => ['RootNode']],
            'file.ini' => ['ClusteringSettings' => ['FileHandler']],
            'image.ini' => ['AliasSettings' => ['AliasList']],
        ][$file];
        if ($file === 'image.ini') {
            foreach ($groups['AliasSettings']['AliasList'] ?? [] as $alias) {
                $names[$alias] = ['Reference', 'Filters'];
            }
        }
        foreach ($names as $group => $settings) {
            foreach ($settings as $name) {
                yield [$group, $name];
            }
        }
    }
}
