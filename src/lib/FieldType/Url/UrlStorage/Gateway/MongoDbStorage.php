<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\FieldType\Url\UrlStorage\Gateway;

use Ibexa\Core\FieldType\Url\UrlStorage\Gateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

/**
 * @internal
 */
final class MongoDbStorage extends Gateway
{
    private const string URLS = DoctrineStorage::URL_TABLE;
    private const string LINKS = DoctrineStorage::URL_LINK_TABLE;

    public function __construct(private readonly Storage $storage) {}

    /**
     * @return array<int, string>
     */
    public function getIdUrlMap(array $ids): array
    {
        return $ids === [] ? [] : array_column(
            $this->storage->findColumns(self::URLS, ['id', 'url'], ['id' => ['in' => array_values($ids)]]),
            'url',
            'id'
        );
    }

    /**
     * @return array<string, int>
     */
    public function getUrlIdMap(array $urls): array
    {
        return $urls === [] ? [] : array_column(
            $this->storage->findColumns(
                self::URLS,
                ['id', 'url'],
                ['url' => ['in' => array_values($urls)]],
                ['id' => 1]
            ),
            'id',
            'url'
        );
    }

    public function insertUrl($url): int
    {
        $time = time();

        return (int)$this->storage->insert(self::URLS, [
            'created' => $time,
            'modified' => $time,
            'original_url_md5' => md5((string)$url),
            'url' => $url,
        ]);
    }

    public function linkUrl(
        $urlId,
        $fieldId,
        $versionNo
    ): void {
        $this->storage->insert(self::LINKS, [
            'contentobject_attribute_id' => $fieldId,
            'contentobject_attribute_version' => $versionNo,
            'url_id' => $urlId,
        ]);
    }

    public function unlinkUrl(
        $fieldId,
        $versionNo,
        array $excludeUrlIds = []
    ): void {
        $links = [
            'contentobject_attribute_id' => (int)$fieldId,
            'contentobject_attribute_version' => (int)$versionNo,
        ];
        $urlIds = array_values(array_unique($this->storage->findColumn(self::LINKS, 'url_id', $links)));
        if ($urlIds === []) {
            return;
        }
        if ($excludeUrlIds !== []) {
            $links['url_id'] = ['notIn' => array_values($excludeUrlIds)];
        }
        $this->storage->delete(self::LINKS, $links);

        $usedIds = $this->storage->findColumn(self::LINKS, 'url_id', ['url_id' => ['ids' => $urlIds]]);
        $unusedIds = array_values(array_diff($urlIds, $usedIds));
        if ($unusedIds !== []) {
            $this->storage->delete(self::URLS, ['id' => ['ids' => $unusedIds]]);
        }
    }
}
