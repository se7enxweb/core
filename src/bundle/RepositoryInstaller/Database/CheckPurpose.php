<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Database;

enum CheckPurpose
{
    /** Before an installation: the database may be empty, or not exist yet. */
    case Installation;

    /** For a site that uses the database: every table has to be there. */
    case Use;
}
