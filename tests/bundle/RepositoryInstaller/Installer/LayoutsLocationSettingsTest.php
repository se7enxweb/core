<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Installer;

use Ibexa\Bundle\RepositoryInstaller\Installer\LayoutsLocationSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

#[CoversClass(LayoutsLocationSettings::class)]
final class LayoutsLocationSettingsTest extends TestCase
{
    private const array SHIPPED_MAP = [190 => 'media-n-744', 939 => 'media-n-939', 619 => 619];

    private const string NEW_INI = "<?php /* #?ini charset=\"utf-8\"?\n\n[NexusNodeMap]\n190=190\n195=195\n218=218\n"
        . "721=721\n722=722\n749=749\n752=752\n911=911\n939=939\n\n*/ ?>\n";

    private string $projectDir;

    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->projectDir = sys_get_temp_dir() . '/location-settings-' . bin2hex(random_bytes(6));
        $this->filesystem->mkdir([
            $this->projectDir . '/config/packages',
            $this->projectDir . '/ezpublish_legacy/settings/override',
        ]);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->projectDir);
    }

    public function testTheLocationsOfTheDemoMeanThemselvesInBothSettings(): void
    {
        $this->useOwnLocations();

        $map = $this->readMap();
        foreach (LayoutsLocationSettings::LOCATION_IDS as $id) {
            self::assertSame($id, $map[$id] ?? null);
        }
        self::assertSame(619, $map[619] ?? null, 'The rest of the shipped map is kept');
        self::assertSame(self::NEW_INI, $this->read(LayoutsLocationSettings::INI_FILE));
    }

    public function testAProjectWithoutExponentialGetsNoFileForIt(): void
    {
        $this->filesystem->remove($this->projectDir . '/ezpublish_legacy');

        $this->useOwnLocations();

        self::assertSame(190, $this->readMap()[190] ?? null);
        self::assertDirectoryDoesNotExist($this->projectDir . '/ezpublish_legacy');
    }

    public function testASettingOfThePlatformIsKept(): void
    {
        $own = "parameters:\n    netgen_layouts.exponential.location_map:\n        190: my-remote-id\n";
        $this->write('config/services.yaml', $own);

        self::assertStringContainsString('config/services.yaml already', $this->useOwnLocations());

        self::assertSame($own, $this->read('config/services.yaml'));
        self::assertFileDoesNotExist($this->projectDir . '/' . LayoutsLocationSettings::CONFIG_FILE);
        self::assertFileDoesNotExist($this->projectDir . '/' . LayoutsLocationSettings::INI_FILE);
    }

    public function testValuesOfExponentialAreKeptAndTheOthersAdded(): void
    {
        $this->write(
            LayoutsLocationSettings::INI_FILE,
            "<?php /* #?ini charset=\"utf-8\"?\n[NexusNodeMap]\n190=my-remote-id\n[Other]\n195=x\n*/ ?>\n"
        );
        $this->write(
            'ezpublish_legacy/settings/siteaccess/site/explayouts.ini.append.php',
            "<?php /*\n[NexusNodeMap]\n939=\n*/ ?>"
        );

        self::assertStringContainsString('values for the locations 190, 939', $this->useOwnLocations());

        self::assertSame(
            "<?php /* #?ini charset=\"utf-8\"?\n[NexusNodeMap]\n195=195\n218=218\n721=721\n722=722\n749=749\n752=752\n911=911\n"
            . "190=my-remote-id\n[Other]\n195=x\n*/ ?>\n",
            $this->read(LayoutsLocationSettings::INI_FILE)
        );
        $map = $this->readMap();
        // Both sides have to agree, so the Platform does not get these either
        self::assertSame('media-n-744', $map[190] ?? null);
        self::assertSame('media-n-939', $map[939] ?? null);
        self::assertSame(195, $map[195] ?? null);
    }

    public function testOtherSettingsOfTheFileStay(): void
    {
        $this->write(
            LayoutsLocationSettings::INI_FILE,
            "<?php /* #?ini charset=\"utf-8\"?\n[MapSettings]\nGoogleMapsApiKey=\n*/ ?>\n"
        );

        $this->useOwnLocations();

        $content = $this->read(LayoutsLocationSettings::INI_FILE);
        self::assertStringStartsWith("<?php /* #?ini charset=\"utf-8\"?\n[MapSettings]\nGoogleMapsApiKey=\n\n[NexusNodeMap]\n190=190\n", $content);
        self::assertStringEndsWith("939=939\n\n*/ ?>\n", $content);
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->useOwnLocations();
        $config = $this->read(LayoutsLocationSettings::CONFIG_FILE);

        $this->useOwnLocations();

        self::assertSame($config, $this->read(LayoutsLocationSettings::CONFIG_FILE));
        self::assertSame(self::NEW_INI, $this->read(LayoutsLocationSettings::INI_FILE));
    }

    private function useOwnLocations(): string
    {
        return implode("\n", (new LayoutsLocationSettings($this->projectDir, self::SHIPPED_MAP))->useOwnLocations());
    }

    /**
     * @return array<int|string, int|string>
     */
    private function readMap(): array
    {
        $config = Yaml::parse($this->read(LayoutsLocationSettings::CONFIG_FILE));

        return $config['parameters'][LayoutsLocationSettings::PARAMETER];
    }

    private function read(string $file): string
    {
        return (string)file_get_contents($this->projectDir . '/' . $file);
    }

    private function write(
        string $file,
        string $content
    ): void {
        $this->filesystem->dumpFile($this->projectDir . '/' . $file, $content);
    }
}
