<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Imagine\VariationPurger;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Result;
use Ibexa\Core\FieldType\Image\ImageStorage\Gateway\DoctrineStorage;
use LogicException;

class LegacyStorageImageFileRowReader implements ImageFileRowReader
{
    private Connection $connection;

    private ?Result $result;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
        $this->result = null;
    }

    /**
     * @throws Exception
     */
    public function init(): void
    {
        $selectQuery = $this->connection->createQueryBuilder();
        $selectQuery->select('filepath')->from(DoctrineStorage::IMAGE_FILE_TABLE);
        $this->result = $selectQuery->executeQuery();
    }

    /**
     * @throws Exception
     */
    public function getRow(): ?string
    {
        if ($this->result === null) {
            throw new LogicException('Uninitialized reader. You must call init() before getRow()');
        }

        $filePath = $this->result->fetchOne();

        return $filePath ?: null;
    }

    /**
     * @throws Exception
     */
    public function getCount(): int
    {
        if ($this->result === null) {
            throw new LogicException('Uninitialized reader. You must call init() before getRow()');
        }

        // Not rowCount(): for a SELECT it is only defined on some databases, on SQLite it is always 0
        $countQuery = $this->connection->createQueryBuilder();
        $countQuery->select('COUNT(*)')->from(DoctrineStorage::IMAGE_FILE_TABLE);

        /** @phpstan-var int<0, max> */
        return (int)$countQuery->executeQuery()->fetchOne();
    }
}
