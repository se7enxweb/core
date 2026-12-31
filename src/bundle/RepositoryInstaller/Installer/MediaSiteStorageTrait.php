<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

/**
 * Copies the images and files of the media site demo. The class has the properties $projectDir and $output.
 */
trait MediaSiteStorageTrait
{
    private const array MEDIA_SITE_DATA_PACKAGES = [
        'netgen/media-site-data',
        'se7enxweb/media-site-data',
    ];

    private string $storagePath = 'public/var/site/storage';

    public function setStoragePath(string $storagePath): void
    {
        $this->storagePath = $storagePath;
    }

    /**
     * Copies the demo storage directory (images, files) from netgen/media-site-data to the
     * project's public storage path. Skipped when the package is missing, or when the target
     * already holds files.
     */
    public function importBinaries(): void
    {
        $source = null;
        foreach (self::MEDIA_SITE_DATA_PACKAGES as $package) {
            $candidate = $this->projectDir . '/vendor/' . $package . '/netgen-media/storage';
            if (is_dir($candidate)) {
                $source = $candidate;
                break;
            }
        }

        if ($source === null) {
            $this->output->writeln(
                '<comment>Demo storage not copied: netgen/media-site-data is not installed.</comment>'
            );

            return;
        }

        $target = $this->projectDir . '/' . ltrim($this->storagePath, '/');
        $fs = new Filesystem();
        $this->createDirectory($fs, $target);

        if ($this->holdsFiles($target)) {
            $this->output->writeln(
                sprintf(
                    '<comment>Storage directory <info>%s</info> already exists and is not empty, skipping creation...</comment>',
                    $target
                )
            );

            return;
        }

        $this->output->writeln(sprintf('Copying storage directory to <info>%s</info>', $target));

        $fs->mirror($source, $target);
    }

    /**
     * A project may ship the empty directory with a placeholder, as Git keeps no empty directories.
     */
    private function holdsFiles(string $directory): bool
    {
        $files = (new Finder())
            ->files()
            ->ignoreDotFiles(false)
            ->ignoreVCS(false)
            ->ignoreVCSIgnored(false)
            ->notName(['.gitkeep', '.gitignore'])
            ->in($directory);

        return $files->hasResults();
    }

    /**
     * Creates a directory, also where a link on the way leads to one that does not exist yet: a project with the
     * Exponential legacy kernel keeps its files elsewhere and links the storage directory there.
     */
    private function createDirectory(
        Filesystem $filesystem,
        string $directory
    ): void {
        if (is_dir($directory)) {
            return;
        }

        $parent = dirname($directory);
        $this->createDirectory($filesystem, $parent);

        if (!is_link($directory)) {
            $filesystem->mkdir($directory);

            return;
        }

        $target = (string)readlink($directory);
        $this->createDirectory(
            $filesystem,
            $filesystem->isAbsolutePath($target) ? $target : realpath($parent) . '/' . $target
        );
    }
}
