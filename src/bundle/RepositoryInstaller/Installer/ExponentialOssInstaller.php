<?php

/**
 * @copyright Copyright (C) Exponential Platform Contributors. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

/**
 * Installer for the Exponential Platform OSS installation type.
 *
 * Extends CoreInstaller to provide the "exponential-oss" install type
 * while sharing identical schema and data import logic.
 *
 * Usage:
 *   bin/console exponential:install exponential-oss
 */
class ExponentialOssInstaller extends CoreInstaller
{
}
