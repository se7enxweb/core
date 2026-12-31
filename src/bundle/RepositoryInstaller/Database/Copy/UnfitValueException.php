<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database\Copy;

use RuntimeException;

/**
 * A value the column of the new database cannot hold. The message says why, and never what the value is.
 */
final class UnfitValueException extends RuntimeException {}
