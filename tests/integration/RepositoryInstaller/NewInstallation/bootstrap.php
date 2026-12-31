<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

use Ibexa\Contracts\Test\Core\Bootstrapper\Bootstrapper;
use Ibexa\Contracts\Test\Core\Bootstrapper\FixtureHook;
use Ibexa\Contracts\Test\Core\Bootstrapper\SchemaInstallPath;

require_once dirname(__DIR__, 4) . '/bootstrap.php';

// The migrations create the tables and import the data. No fixtures take the place of that data afterwards.
(new Bootstrapper())->bootstrap(null, [
    ...SchemaInstallPath::getBootstrapperOptions(true),
    FixtureHook::class => [FixtureHook::OPTION_LOAD_FIXTURES => false],
]);
