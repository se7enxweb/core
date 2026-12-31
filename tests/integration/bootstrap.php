<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

use Ibexa\Contracts\Test\Core\Bootstrapper\Bootstrapper;
use Ibexa\Contracts\Test\Core\Bootstrapper\SchemaInstallPath;

require_once dirname(__DIR__, 2) . '/bootstrap.php';

// The database already holds the fixtures, for example as a copy of one that was filled here
if (getenv('IBEXA_TEST_KEEP_DATABASE') === '1') {
    return;
}

// The Bootstrapper works with SQL. MongoDB gets its data when a kernel boots, see TestDataTrait
if (str_starts_with((string)($_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL')), 'mongodb')) {
    return;
}

// Selects which of the two coexisting schema install paths this run exercises: the
// SchemaBuilderEvent one by default, or the Doctrine Migrations one with
// IBEXA_TEST_SCHEMA_BUILDER_EVENT_ENABLED=0.
$doctrineMigrationsEnabled = getenv('IBEXA_TEST_SCHEMA_BUILDER_EVENT_ENABLED') === '0';

// BaseFixtureHook stays on for both paths, like the test kernel's own fixtures: the tests here
// assert against test_data.yaml's content, not the clean-install content ImportDataMigration
// inserts. The fixture importer truncates the tables it fills, so the fixtures replace that
// content rather than colliding with it.
(new Bootstrapper())->bootstrap(null, SchemaInstallPath::getBootstrapperOptions($doctrineMigrationsEnabled));
