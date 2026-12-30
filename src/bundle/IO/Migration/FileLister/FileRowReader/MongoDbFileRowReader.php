<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\IO\Migration\FileLister\FileRowReader;

use Ibexa\Bundle\IO\Migration\FileLister\FileRowReaderInterface;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use LogicException;

/**
 * @internal
 */
final class MongoDbFileRowReader implements FileRowReaderInterface
{
    /** @var array<int, array<string, mixed>>|null */
    private ?array $rows = null;

    private int $position = 0;

    /**
     * @param string $table ibexa_binary_file or ibexa_media
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly string $table
    ) {}

    public function init(): void
    {
        $this->rows = $this->storage->findColumns($this->table, ['filename', 'mime_type']);
        $this->position = 0;
    }

    public function getRow(): ?string
    {
        $row = $this->getRows()[$this->position++] ?? null;

        // "application/pdf" and "abc.pdf" are the file "application/abc.pdf"
        return $row === null ? null : explode('/', $row['mime_type'])[0] . '/' . $row['filename'];
    }

    public function getCount(): int
    {
        return count($this->getRows());
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getRows(): array
    {
        return $this->rows ?? throw new LogicException('Uninitialized reader. You must call init() first');
    }
}
