<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The media site is built with layouts, so it cannot be installed on MongoDB yet.
 *
 * @internal
 */
final class MongoDbMediaInstaller implements Installer
{
    public function setOutput(OutputInterface $output): void {}

    public function importSchema(): void
    {
        throw new RuntimeException(
            'The type "exponential-media" needs Exponential Platform Layouts, which are not available on MongoDB yet. '
            . 'Use the type "exponential-oss".'
        );
    }

    public function importData(): void {}

    public function importBinaries(): void {}
}
