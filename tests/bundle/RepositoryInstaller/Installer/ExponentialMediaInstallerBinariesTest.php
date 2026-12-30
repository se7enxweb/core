<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\RepositoryInstaller\Installer;

use Ibexa\Bundle\RepositoryInstaller\Installer\ExponentialMediaInstaller;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(ExponentialMediaInstaller::class)]
final class ExponentialMediaInstallerBinariesTest extends TestCase
{
    private const string STORAGE = 'public/var/site/storage';

    private string $projectDir;

    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->projectDir = sys_get_temp_dir() . '/media-installer-' . bin2hex(random_bytes(6));
        $this->filesystem->dumpFile(
            $this->projectDir . '/vendor/se7enxweb/media-site-data/netgen-media/storage/images/1/photo.jpg',
            'demo'
        );
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->projectDir);
    }

    public function testCopiesTheDemoFilesIntoANewProject(): void
    {
        self::assertStringContainsString('Copying storage directory', $this->importBinaries());
        self::assertSame('demo', $this->read(self::STORAGE . '/images/1/photo.jpg'));
    }

    public function testCopiesTheDemoFilesOfTheOtherPackage(): void
    {
        $this->filesystem->rename($this->projectDir . '/vendor/se7enxweb', $this->projectDir . '/vendor/netgen');

        $this->importBinaries();

        self::assertSame('demo', $this->read(self::STORAGE . '/images/1/photo.jpg'));
    }

    public function testSaysWhenNoPackageHasTheDemoFiles(): void
    {
        $this->filesystem->remove($this->projectDir . '/vendor');

        self::assertStringContainsString('Demo storage not copied', $this->importBinaries());
    }

    public function testAPlaceholderIsNoContent(): void
    {
        $this->filesystem->dumpFile($this->projectDir . '/' . self::STORAGE . '/.gitkeep', '');

        $this->importBinaries();

        self::assertSame('demo', $this->read(self::STORAGE . '/images/1/photo.jpg'));
        self::assertFileExists($this->projectDir . '/' . self::STORAGE . '/.gitkeep');
    }

    public function testFilesOfTheProjectStay(): void
    {
        $this->filesystem->dumpFile($this->projectDir . '/' . self::STORAGE . '/images/1/photo.jpg', 'own');

        self::assertStringContainsString('is not empty', $this->importBinaries());
        self::assertSame('own', $this->read(self::STORAGE . '/images/1/photo.jpg'));
    }

    public function testALinkedStorageDirectoryStaysALink(): void
    {
        $this->filesystem->mkdir($this->projectDir . '/src/storage');
        $this->linkStorage();

        $this->importBinaries();

        self::assertTrue(is_link($this->projectDir . '/' . self::STORAGE));
        self::assertSame('demo', $this->read('src/storage/images/1/photo.jpg'));
    }

    public function testTheTargetOfTheLinkIsCreated(): void
    {
        $this->linkStorage();

        $this->importBinaries();

        self::assertTrue(is_link($this->projectDir . '/' . self::STORAGE));
        self::assertSame('demo', $this->read('src/storage/images/1/photo.jpg'));
    }

    private function linkStorage(): void
    {
        $this->filesystem->mkdir($this->projectDir . '/public/var/site');
        symlink('../../../src/storage', $this->projectDir . '/' . self::STORAGE);
    }

    private function importBinaries(): string
    {
        // The files need neither a database nor the schema
        $installer = (new ReflectionClass(ExponentialMediaInstaller::class))->newInstanceWithoutConstructor();
        $output = new BufferedOutput();
        $installer->setOutput($output);
        $installer->setProjectDir($this->projectDir);
        $installer->setStoragePath(self::STORAGE);
        $installer->importBinaries();

        return $output->fetch();
    }

    private function read(string $file): string
    {
        return (string)file_get_contents($this->projectDir . '/' . $file);
    }
}
