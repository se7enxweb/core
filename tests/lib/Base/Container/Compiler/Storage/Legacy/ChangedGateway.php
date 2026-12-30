<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Base\Container\Compiler\Storage\Legacy;

use ArrayObject;

/**
 * Stands for the class a project uses in the place of a service for SQL.
 *
 * @extends ArrayObject<int, string>
 */
final class ChangedGateway extends ArrayObject {}
