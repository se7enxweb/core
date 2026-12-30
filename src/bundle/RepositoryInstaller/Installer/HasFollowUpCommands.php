<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

/**
 * An installer with work that needs a container of its own, for example because the installation wrote settings.
 */
interface HasFollowUpCommands
{
    /**
     * Console commands that run after everything else, each in a new process which reads the present settings.
     *
     * @return string[] with their arguments, escaped for the shell
     */
    public function getFollowUpCommands(): array;
}
