<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use Attribute;

/**
 * Marks an installer that deletes no content of a database that has some already. "exponential:install" tells so before
 * it does anything.
 *
 * An attribute and not a method, because a class does not inherit it: an installer of a project that extends one of
 * these may well delete content, and has to say for itself that it does not.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class KeepsExistingContent {}
