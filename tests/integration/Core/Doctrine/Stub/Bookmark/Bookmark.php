<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Doctrine\Stub\Bookmark;

use Doctrine\ORM\Mapping as ORM;

/**
 * An entity of a project that describes a table of the platform, and only a part of it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ibexa_content_bookmark')]
class Bookmark
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    public int $id;
}
