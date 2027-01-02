<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

/**
 * Installer for the Exponential Platform OSS installation type.
 *
 * The core schema and data of CoreInstaller ("ibexa-oss"), plus the tables of the Exponential
 * legacy kernel when the project has one (ezpublish_legacy), so the legacy siteaccesses of an
 * Exponential Platform Legacy project work after the install, as on the 5.1 line.
 *
 * Usage:
 *   bin/console exponential:install exponential-oss
 */
#[KeepsExistingContent]
class ExponentialOssInstaller extends CoreInstaller
{
    use LayoutsSchemaImportTrait;
    use LegacySchemaImportTrait;

    public function importSchema(): void
    {
        // stops here if the kernel has no schema for this database
        $this->getLegacySchemaFile();

        parent::importSchema();

        $this->importLayoutsSchemaIfInstalled();
        $this->importLegacySchema();
    }
}
