<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\SharedDatabase\Doctrine;

use Doctrine\ORM\Mapping as ORM;

/**
 * An entity of a bundle, on a table and a column with other names in the database of Exponential.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ibexa_content')]
class Entity
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: 'integer')]
    public ?int $id = null;

    #[ORM\Column(name: 'content_type_id', type: 'integer')]
    public int $contentTypeId = 0;

    #[ORM\Column(type: 'string')]
    public string $name = '';
}
