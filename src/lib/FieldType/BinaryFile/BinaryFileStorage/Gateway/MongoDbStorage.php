<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\FieldType\BinaryFile\BinaryFileStorage\Gateway;

use Ibexa\Core\FieldType\BinaryBase\BinaryBaseStorage\Gateway\MongoDbStorage as BaseMongoDbStorage;

/**
 * @internal
 */
final class MongoDbStorage extends BaseMongoDbStorage
{
    protected function getStorageTable(): string
    {
        return 'ibexa_binary_file';
    }

    protected function getAdditionalData(array $row): array
    {
        return ['downloadCount' => $row['download_count']];
    }

    protected function getAdditionalColumns(
        array $data,
        bool $isNew
    ): array {
        // Downloads are counted elsewhere, so a change of the file leaves their number alone
        return $isNew ? ['download_count' => $data['downloadCount']] : [];
    }
}
