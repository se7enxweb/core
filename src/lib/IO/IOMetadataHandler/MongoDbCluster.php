<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\IO\IOMetadataHandler;

use DateTime;
use Ibexa\Contracts\Core\IO\BinaryFile;
use Ibexa\Contracts\Core\IO\BinaryFileCreateStruct;
use Ibexa\Core\IO\Exception\BinaryFileNotFoundException;
use Ibexa\Core\IO\IOMetadataHandler;
use Ibexa\Core\IO\UrlDecorator;
use Ibexa\DoctrineSchema\MongoDb\Connection;

/**
 * The files of a cluster in the collection that Exponential uses for them.
 *
 * Exponential finds a file by _id, the hash of its path, so documents are always written with it.
 *
 * @internal
 */
final class MongoDbCluster implements IOMetadataHandler
{
    private const string COLLECTION = 'ezdfsfile';

    private const array SCOPES = ['images' => 'image', 'original' => 'binaryfile'];

    public function __construct(
        private readonly Connection $connection,
        private readonly ?UrlDecorator $urlDecorator = null
    ) {}

    public function create(BinaryFileCreateStruct $spiBinaryFileCreateStruct): BinaryFile
    {
        $id = $spiBinaryFileCreateStruct->id;
        $path = $this->addPrefix($id);
        $hash = md5($path);
        $this->connection->upsert(self::COLLECTION, ['_id' => $hash], [
            'name' => $path,
            'name_trunk' => $path,
            'name_hash' => $hash,
            'datatype' => (string)$spiBinaryFileCreateStruct->mimeType,
            'scope' => self::SCOPES[explode('/', $id)[0]] ?? 'UNKNOWN_SCOPE',
            'size' => (int)$spiBinaryFileCreateStruct->size,
            'mtime' => $spiBinaryFileCreateStruct->mtime->getTimestamp(),
            // Exponential keeps deleted files as expired; one that is written again is there again
            'expired' => 0,
        ]);

        $file = new BinaryFile();
        $file->id = $id;
        $file->mtime = $spiBinaryFileCreateStruct->mtime;
        $file->size = $spiBinaryFileCreateStruct->size;

        return $file;
    }

    public function delete(string $binaryFileId): void
    {
        $path = $this->addPrefix($binaryFileId);
        if ($this->connection->delete(self::COLLECTION, ['_id' => md5($path)]) === 0) {
            throw new BinaryFileNotFoundException($path);
        }
    }

    public function load(string $spiBinaryFileId): BinaryFile
    {
        $document = $this->find($spiBinaryFileId);
        if ($document === null) {
            throw new BinaryFileNotFoundException($this->addPrefix($spiBinaryFileId));
        }

        $file = new BinaryFile();
        $file->id = $spiBinaryFileId;
        $file->size = (int)$document['size'];
        $file->mtime = new DateTime('@' . $document['mtime']);

        return $file;
    }

    public function exists(string $spiBinaryFileId): bool
    {
        return $this->find($spiBinaryFileId) !== null;
    }

    public function getMimeType(string $spiBinaryFileId): string
    {
        $document = $this->find($spiBinaryFileId);
        if ($document === null) {
            throw new BinaryFileNotFoundException($spiBinaryFileId);
        }

        return (string)$document['datatype'];
    }

    public function deleteDirectory(string $path): void
    {
        $directory = $this->addPrefix(rtrim($path, '/')) . '/';
        $this->connection->delete(self::COLLECTION, ['name' => ['$regex' => '^' . preg_quote($directory)]]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function find(string $id): ?array
    {
        return $this->connection->findOne(self::COLLECTION, [
            '_id' => md5($this->addPrefix($id)),
            'expired' => ['$ne' => 1],
            'mtime' => ['$gt' => 0],
        ]);
    }

    private function addPrefix(string $id): string
    {
        return $this->urlDecorator !== null ? $this->urlDecorator->decorate($id) : $id;
    }
}
