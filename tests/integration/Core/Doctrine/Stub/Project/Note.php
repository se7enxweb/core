<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Doctrine\Stub\Project;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;

/**
 * An entity of a project, with a table of its own and one that joins.
 */
class Note
{
    public int $id;

    /** @var Collection<int, Note> */
    public Collection $links;

    public function __construct()
    {
        $this->links = new ArrayCollection();
    }
}
