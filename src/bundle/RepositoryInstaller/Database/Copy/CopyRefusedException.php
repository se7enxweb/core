<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database\Copy;

use RuntimeException;

/**
 * The copy cannot be made, or not go on. The message is for an administrator and holds no value of a row.
 */
final class CopyRefusedException extends RuntimeException {}
