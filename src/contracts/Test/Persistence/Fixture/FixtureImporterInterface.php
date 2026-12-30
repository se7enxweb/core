<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Contracts\Core\Test\Persistence\Fixture;

use Ibexa\Contracts\Core\Test\Persistence\Fixture;

/**
 * Loads the data of a fixture into a database that Doctrine cannot write to.
 *
 * @internal for tests
 */
interface FixtureImporterInterface
{
    public function import(Fixture $fixture): void;
}
