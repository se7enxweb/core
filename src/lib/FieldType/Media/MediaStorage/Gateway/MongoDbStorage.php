<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\FieldType\Media\MediaStorage\Gateway;

use Ibexa\Core\FieldType\BinaryBase\BinaryBaseStorage\Gateway\MongoDbStorage as BaseMongoDbStorage;

/**
 * @internal
 */
final class MongoDbStorage extends BaseMongoDbStorage
{
    protected function getStorageTable(): string
    {
        return 'ibexa_media';
    }

    protected function getAdditionalData(array $row): array
    {
        return [
            'hasController' => (bool)$row['has_controller'],
            'autoplay' => (bool)$row['is_autoplay'],
            'loop' => (bool)$row['is_loop'],
            'width' => (int)$row['width'],
            'height' => (int)$row['height'],
        ];
    }

    protected function getAdditionalColumns(
        array $data,
        bool $isNew
    ): array {
        return [
            'controls' => '',
            'has_controller' => (int)$data['hasController'],
            'height' => (int)$data['height'],
            'is_autoplay' => (int)$data['autoplay'],
            'is_loop' => (int)$data['loop'],
            'pluginspage' => '',
            'quality' => 'high',
            'width' => (int)$data['width'],
        ];
    }
}
