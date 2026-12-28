<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Imagine\VariationPurger;

use Ibexa\Core\FieldType\Image\ImageStorage\Gateway\DoctrineStorage;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use LogicException;

/**
 * @internal
 */
final class MongoDbImageFileRowReader implements ImageFileRowReader
{
    /** @var string[]|null */
    private ?array $paths = null;

    private int $position = 0;

    public function __construct(private readonly Storage $storage) {}

    public function init(): void
    {
        $this->paths = $this->storage->findColumn(
            DoctrineStorage::IMAGE_FILE_TABLE,
            'filepath',
            ['filepath' => ['not' => '']]
        );
        $this->position = 0;
    }

    public function getRow(): ?string
    {
        return $this->getPaths()[$this->position++] ?? null;
    }

    public function getCount(): int
    {
        return count($this->getPaths());
    }

    /**
     * @return string[]
     */
    private function getPaths(): array
    {
        return $this->paths ?? throw new LogicException('Uninitialized reader. You must call init() first');
    }
}
