<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase;

use Composer\InstalledVersions;
use Ibexa\Contracts\Core\Ibexa;

/**
 * Says in the database that this version can save in more than 62 languages. Without it Exponential does not switch them
 * on next to a platform.
 *
 * Only for a database that has all tables of these languages.
 *
 * @internal
 */
final class ExtraLanguagesSupport
{
    /** The release in the database does not tell the lines apart */
    private const LINE = '4.6';
    private const PACKAGE = 'se7enxweb/exponential-platform-dxp-core';

    private SiteData $siteData;

    public function __construct(SiteData $siteData)
    {
        $this->siteData = $siteData;
    }

    /**
     * @return string line and version, such as "4.6 4.6.33", the form Exponential accepts
     */
    public static function getEntry(): string
    {
        $version = InstalledVersions::isInstalled(self::PACKAGE)
            ? (string)InstalledVersions::getPrettyVersion(self::PACKAGE)
            : '';

        // A branch has a name instead of a version
        return self::LINE . ' ' . (preg_match('/^v?\d+\.\d\S*$/D', $version) === 1 ? $version : Ibexa::VERSION);
    }

    public function isRegistered(): bool
    {
        return strpos((string)$this->siteData->getValue(ExtraLanguagesGuard::PLATFORM_NAME), self::LINE . ' ') === 0;
    }

    public function register(): void
    {
        if (!$this->isRegistered()) {
            $this->siteData->setValue(ExtraLanguagesGuard::PLATFORM_NAME, self::getEntry());
        }
    }
}
