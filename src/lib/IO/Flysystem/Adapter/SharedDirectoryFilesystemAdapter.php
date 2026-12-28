<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\IO\Flysystem\Adapter;

use League\Flysystem\Local\LocalFilesystemAdapter;

/**
 * Gives new directories exactly the configured permissions, whatever the umask of the process is, so that an
 * application running as another user of the same group can use them as well.
 *
 * @internal
 */
final class SharedDirectoryFilesystemAdapter extends LocalFilesystemAdapter
{
    protected function ensureDirectoryExists(
        string $dirname,
        int $visibility
    ): void {
        $missing = [];
        for ($path = $dirname; !is_dir($path) && dirname($path) !== $path; $path = dirname($path)) {
            $missing[] = $path;
        }

        parent::ensureDirectoryExists($dirname, $visibility);

        foreach ($missing as $path) {
            // Fails when another process with another user was faster, which sets its own permissions
            @chmod($path, $visibility);
        }
    }
}
