<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database;

enum CheckStatus: string
{
    case Ok = 'ok';

    /** The platform works, with a limit the administrator should know. */
    case Warning = 'warning';

    /** The platform cannot work with the database, or cannot be installed in it. */
    case Error = 'error';
}
