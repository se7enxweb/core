<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\IO\Flysystem\Adapter;

use Ibexa\Core\IO\Flysystem\Adapter\SharedDirectoryFilesystemAdapter;
use League\Flysystem\Config;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use League\Flysystem\Visibility;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(SharedDirectoryFilesystemAdapter::class)]
final class SharedDirectoryFilesystemAdapterTest extends TestCase
{
    /** @var string */
    private $root;

    /** @var int */
    private $umask;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/' . uniqid('shared', true);
        mkdir($this->root . '/storage', 0700, true);
        chmod($this->root . '/storage', 0700);
        $this->umask = umask(0022);
    }

    protected function tearDown(): void
    {
        umask($this->umask);
        (new Filesystem())->remove($this->root);
    }

    public function testNewDirectoriesHaveTheConfiguredPermissions(): void
    {
        $adapter = new SharedDirectoryFilesystemAdapter(
            $this->root,
            new PortableVisibilityConverter(0664, 0600, 0775, 0700, Visibility::PUBLIC)
        );

        $adapter->write('storage/images/1/2/image.png', 'image', new Config([
            Config::OPTION_VISIBILITY => Visibility::PUBLIC,
            Config::OPTION_DIRECTORY_VISIBILITY => Visibility::PUBLIC,
        ]));

        self::assertSame('image', file_get_contents($this->root . '/storage/images/1/2/image.png'));
        self::assertSame('0664', $this->getPermissions('storage/images/1/2/image.png'));
        foreach (['storage/images', 'storage/images/1', 'storage/images/1/2'] as $directory) {
            self::assertSame('0775', $this->getPermissions($directory), $directory);
        }
        // It was there before
        self::assertSame('0700', $this->getPermissions('storage'));
        self::assertSame(0022, umask());
    }

    private function getPermissions(string $path): string
    {
        clearstatcache();

        return sprintf('%04o', fileperms($this->root . '/' . $path) & 0777);
    }
}
