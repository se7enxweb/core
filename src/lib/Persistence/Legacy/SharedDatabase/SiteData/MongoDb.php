<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData;

use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use Ibexa\DoctrineSchema\MongoDb\Exception\MongoDbException;

/**
 * @internal
 */
final class MongoDb implements SiteData
{
    private const TABLE = 'ibexa_site_data';

    /** @var Storage */
    private $storage;

    /** @var ConnectionSettings */
    private $settings;

    public function __construct(
        Storage $storage,
        ConnectionSettings $settings
    ) {
        $this->storage = $storage;
        $this->settings = $settings;
    }

    public function getValue(string $name): ?string
    {
        $row = $this->storage->findOne(self::TABLE, ['name' => $name]);

        return isset($row['value']) ? (string)$row['value'] : null;
    }

    public function setValue(
        string $name,
        string $value
    ): void {
        if ($this->getValue($name) === null) {
            $this->storage->delete(self::TABLE, ['name' => $name]);
            $this->storage->insert(self::TABLE, ['name' => $name, 'value' => $value]);

            return;
        }

        $this->storage->update(self::TABLE, ['name' => $name], ['value' => $value]);
    }

    public function replaceValue(
        string $name,
        string $value
    ): void {
        if ($this->storage->update(self::TABLE, ['name' => $name], ['value' => $value]) > 0) {
            return;
        }

        try {
            $this->storage->getConnection()->upsert(
                $this->storage->getCollection(self::TABLE),
                $this->storage->toDocument(self::TABLE, ['name' => $name]),
                $this->storage->toDocument(self::TABLE, ['value' => $value])
            );
        } catch (MongoDbException $e) {
            // Another process was faster, unless there is still none
            if ($this->storage->update(self::TABLE, ['name' => $name], ['value' => $value]) === 0) {
                throw $e;
            }
        }
    }

    public function getDatabaseId(): string
    {
        // User, password and options are left out; everything before the last "@" is user and password
        $servers = preg_replace('#^[^:]+://(?:[^/?]*@)?([^/?@]*).*$#s', '$1', $this->settings->getUri());

        return md5('mongodb|' . strtolower((string)$servers) . '|' . $this->settings->getDatabase());
    }
}
