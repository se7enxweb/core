<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Core\Search\Legacy\Content\WordIndexer\Gateway;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\ServerInfoAwareConnection;
use Doctrine\DBAL\Exception as DoctrineException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\MySqlPlatform;
use Ibexa\Contracts\Core\Persistence\Content\Type\Handler as SPITypeHandler;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use Ibexa\Core\Persistence\TransformationProcessor;
use Ibexa\Core\Search\Legacy\Content\FullTextData;
use Ibexa\Core\Search\Legacy\Content\FullTextValue;
use Ibexa\Core\Search\Legacy\Content\WordIndexer\Gateway;
use Ibexa\Core\Search\Legacy\Content\WordIndexer\Repository\SearchIndex;
use Throwable;

/**
 * WordIndexer gateway implementation using the Doctrine database.
 */
class DoctrineDatabase extends Gateway
{
    /**
     * Max acceptable by any DBMS INT value.
     *
     * Note: 2^31-1 seems to be the most reasonable value that should work in any setup.
     */
    public const DB_INT_MAX = 2147483647;

    /** How often an item is written when the database keeps choosing this process to give up */
    private const MAX_ATTEMPTS = 5;

    /**
     * ER_CHECKREAD of MariaDB: another process has changed the row since this transaction began to read. The whole
     * transaction is ended, as after a deadlock. See switchSnapshotIsolationOff().
     */
    private const RECORD_HAS_CHANGED = 1020;

    private const SAVEPOINT = 'SEARCH_INDEX';

    /** @var bool|null Null: this connection was not asked yet */
    private ?bool $hasSnapshotIsolation = null;

    /** @var Connection */
    protected $connection;

    /**
     * Persistence content type handler.
     *
     * Need this for being able to pick fields that are searchable.
     *
     * @var SPITypeHandler
     */
    protected $typeHandler;

    /**
     * Transformation processor.
     *
     * Need this for being able to transform text to searchable value
     *
     * @var TransformationProcessor
     */
    protected $transformationProcessor;

    /**
     * LegacySearchService.
     *
     * Need this for queries on ezsearch* tables
     *
     * @var SearchIndex
     */
    protected $searchIndex;

    /** @var MaskGenerator */
    private $languageMaskGenerator;

    /**
     * Full text search configuration options.
     *
     * @var array
     */
    protected $fullTextSearchConfiguration;

    public function __construct(
        Connection $connection,
        SPITypeHandler $typeHandler,
        TransformationProcessor $transformationProcessor,
        SearchIndex $searchIndex,
        MaskGenerator $languageMaskGenerator,
        array $fullTextSearchConfiguration
    ) {
        $this->connection = $connection;
        $this->typeHandler = $typeHandler;
        $this->transformationProcessor = $transformationProcessor;
        $this->searchIndex = $searchIndex;
        $this->fullTextSearchConfiguration = $fullTextSearchConfiguration;
        $this->languageMaskGenerator = $languageMaskGenerator;
    }

    /**
     * Index search engine full text data corresponding to content object field values.
     *
     * Ported from the legacy code
     *
     * @see https://github.com/ezsystems/ezpublish-legacy/blob/master/kernel/search/plugins/ezsearchengine/ezsearchengine.php#L45
     *
     * @param FullTextData $fullTextData
     */
    public function index(FullTextData $fullTextData)
    {
        $this->inTransaction(function () use ($fullTextData): void {
            $indexArray = [];
            $indexArrayOnlyWords = [];
            $wordCount = 0;
            $placement = 0;

            // Remove previously indexed content if exists to avoid keeping in index removed field values
            $this->removeWords($fullTextData->id);
            foreach ($fullTextData->values as $fullTextValue) {
                /** @var FullTextValue $fullTextValue */
                if (is_numeric(trim($fullTextValue->value))) {
                    $integerValue = (int)$fullTextValue->value;
                    if ($integerValue > self::DB_INT_MAX) {
                        $integerValue = 0;
                    }
                } else {
                    $integerValue = 0;
                }
                $text = $this->transformationProcessor->transform(
                    $fullTextValue->value,
                    !empty($fullTextValue->transformationRules)
                        ? $fullTextValue->transformationRules
                        : $this->fullTextSearchConfiguration['commands']
                );
                // split by non-words
                $wordArray = $fullTextValue->splitFlag ? preg_split('/\W/u', $text, -1, PREG_SPLIT_NO_EMPTY) : [$text];
                foreach ($wordArray as $word) {
                    if (trim($word) === '') {
                        continue;
                    }
                    // words stored in search index are limited to 150 characters
                    if (mb_strlen($word) > 150) {
                        $word = mb_substr($word, 0, 150);
                    }
                    $indexArray[] = [
                        'Word' => $word,
                        'ContentClassAttributeID' => $fullTextValue->fieldDefinitionId,
                        'identifier' => $fullTextValue->fieldDefinitionIdentifier,
                        'integer_value' => $integerValue,
                        'language_code' => $fullTextValue->languageCode,
                        'is_main_and_always_available' => $fullTextValue->isMainAndAlwaysAvailable,
                    ];
                    $indexArrayOnlyWords[$word] = 1;
                    ++$wordCount;
                    // if we have "www." before word than
                    // treat it as url and add additional entry to the index
                    if (mb_strtolower(mb_substr($word, 0, 4)) === 'www.') {
                        $additionalUrlWord = substr($word, 4);
                        $indexArray[] = [
                            'Word' => $additionalUrlWord,
                            'ContentClassAttributeID' => $fullTextValue->fieldDefinitionId,
                            'identifier' => $fullTextValue->fieldDefinitionIdentifier,
                            'integer_value' => $integerValue,
                            'language_code' => $fullTextValue->languageCode,
                            'is_main_and_always_available' => $fullTextValue->isMainAndAlwaysAvailable,
                        ];
                        $indexArrayOnlyWords[$additionalUrlWord] = 1;
                        ++$wordCount;
                    }
                }
            }

            $wordIDArray = $this->buildWordIDArray(array_keys($indexArrayOnlyWords));
            for ($arrayCount = 0; $arrayCount < $wordCount; $arrayCount += 1000) {
                $placement = $this->indexWords(
                    $fullTextData,
                    array_slice($indexArray, $arrayCount, 1000),
                    $wordIDArray,
                    $placement
                );
            }
        });
    }

    /**
     * Indexes an array of FullTextData objects.
     *
     * Note: on large amounts of data make sure to iterate with several calls to this function with
     * a limited set of FullTextData objects. Amount you have memory for depends on server, size
     * of FullTextData objects & PHP version.
     *
     * @param FullTextData[] $fullTextBulkData
     */
    public function bulkIndex(array $fullTextBulkData)
    {
        foreach ($fullTextBulkData as $fullTextData) {
            $this->index($fullTextData);
        }
    }

    /**
     * Remove whole content or a specific version from index.
     *
     * Ported from the legacy code
     *
     * @see https://github.com/ezsystems/ezpublish-legacy/blob/master/kernel/search/plugins/ezsearchengine/ezsearchengine.php#L386
     *
     * @param mixed $contentId
     * @param mixed|null $versionId
     *
     * @return bool
     */
    public function remove(
        $contentId,
        $versionId = null
    ) {
        $this->inTransaction(function () use ($contentId): void {
            $this->removeWords((int)$contentId);
        });

        return true;
    }

    private function removeWords(int $contentId): void
    {
        // fetch all the words and decrease the object count on all the words
        $wordIDList = $this->searchIndex->getContentObjectWords($contentId);
        if (count($wordIDList) === 0) {
            return;
        }

        $this->searchIndex->decrementWordObjectCount($wordIDList);
        $this->searchIndex->deleteWordsWithoutObjects();
        $this->searchIndex->deleteObjectWordsLink($contentId);
    }

    /**
     * Remove entire search index.
     */
    public function purgeIndex()
    {
        $this->searchIndex->purge();
    }

    /**
     * Index wordIndex.
     *
     * Ported from the legacy code
     *
     * @see https://github.com/ezsystems/ezpublish-legacy/blob/master/kernel/search/plugins/ezsearchengine/ezsearchengine.php#L255
     *
     * @param FullTextData $fullTextData
     * @param array $indexArray
     * @param array $wordIDArray
     * @param int $placement
     *
     * @return int last placement
     */
    private function indexWords(
        FullTextData $fullTextData,
        array $indexArray,
        array $wordIDArray,
        $placement = 0
    ) {
        $contentId = $fullTextData->id;

        $prevWordId = 0;

        for ($i = 0; $i < count($indexArray); ++$i) {
            $indexWord = $indexArray[$i]['Word'];
            $indexWord = $this->transformationProcessor->transformByGroup($indexWord, 'lowercase');
            $contentFieldId = $indexArray[$i]['ContentClassAttributeID'];
            $identifier = $indexArray[$i]['identifier'];
            $integerValue = $indexArray[$i]['integer_value'];
            $languageCode = $indexArray[$i]['language_code'];
            $wordId = $wordIDArray[$indexWord];
            $isMainAndAlwaysAvailable = $indexArray[$i]['is_main_and_always_available'];
            $languageMask = $this->languageMaskGenerator->generateLanguageMaskFromLanguageCodes(
                [$languageCode],
                $isMainAndAlwaysAvailable
            );

            if (isset($indexArray[$i + 1])) {
                $nextIndexWord = $indexArray[$i + 1]['Word'];
                $nextIndexWord = $this->transformationProcessor->transformByGroup($nextIndexWord, 'lowercase');
                $nextWordId = $wordIDArray[$nextIndexWord];
            } else {
                $nextWordId = 0;
            }
            $frequency = 0;
            $this->searchIndex->addObjectWordLink(
                $wordId,
                $contentId,
                $frequency,
                $placement,
                $nextWordId,
                $prevWordId,
                $fullTextData->contentTypeId,
                $contentFieldId,
                $fullTextData->published,
                $fullTextData->sectionId,
                $identifier,
                $integerValue,
                $languageMask
            );
            $prevWordId = $wordId;
            ++$placement;
        }

        return $placement;
    }

    /**
     * Build WordIDArray and update ezsearch_word table.
     *
     * Ported from the legacy code
     *
     * @see https://github.com/ezsystems/ezpublish-legacy/blob/master/kernel/search/plugins/ezsearchengine/ezsearchengine.php#L155
     *
     * @param array $indexArrayOnlyWords words for object to add
     *
     * @return array wordIDArray
     */
    private function buildWordIDArray(array $indexArrayOnlyWords)
    {
        $wordCount = count($indexArrayOnlyWords);
        $wordIDArray = [];
        $wordArray = [];

        // store the words in the index and remember the ID
        for ($arrayCount = 0; $arrayCount < $wordCount; $arrayCount += 500) {
            // Fetch already indexed words from database
            $wordArrayChuck = array_slice($indexArrayOnlyWords, $arrayCount, 500);
            $wordRes = $this->searchIndex->getWords($wordArrayChuck);

            // Build a has of the existing words
            $wordResCount = count($wordRes);
            $existingWordArray = [];
            for ($i = 0; $i < $wordResCount; ++$i) {
                $wordIDArray[] = $wordRes[$i]['id'];
                $existingWordArray[] = $wordRes[$i]['word'];
                $wordArray[$wordRes[$i]['word']] = $wordRes[$i]['id'];
            }

            // Update the object count of existing words by one
            if (count($wordIDArray) > 0) {
                $this->searchIndex->incrementWordObjectCount($wordIDArray);
            }

            // Insert if there is any news words
            $newWordArray = array_diff($wordArrayChuck, $existingWordArray);
            if (count($newWordArray) > 0) {
                $this->searchIndex->addWords($newWordArray);
                $newWordRes = $this->searchIndex->getWords($newWordArray);
                $newWordCount = count($newWordRes);
                for ($i = 0; $i < $newWordCount; ++$i) {
                    $wordLowercase = $this->transformationProcessor->transformByGroup($newWordRes[$i]['word'], 'lowercase');
                    $wordArray[$wordLowercase] = $newWordRes[$i]['id'];
                }
            }
        }

        return $wordArray;
    }

    /**
     * Two processes that write to the index at the same time can wait for each other, or change the same word, and the
     * database makes one of them give up. Everything since the beginning of the transaction is undone then, so the change
     * runs again. It does not when the transaction is the one of the caller: only the caller knows what else has to be
     * repeated.
     */
    private function inTransaction(Closure $change): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->inTransactionOfCaller($change);

            return;
        }

        for ($attempt = 1; ; ++$attempt) {
            $isSwitchedOff = $this->switchSnapshotIsolationOff();
            try {
                $this->connection->beginTransaction();
                try {
                    $change();
                    $this->connection->commit();

                    return;
                } catch (Throwable $e) {
                    $this->endTransaction();
                    if (!$this->hadToGiveUp($e) || $attempt === self::MAX_ATTEMPTS) {
                        throw $e;
                    }
                }
            } finally {
                if ($isSwitchedOff) {
                    $this->restoreSnapshotIsolation();
                }
            }
            usleep(random_int(1000, 20000) * $attempt);
        }
    }

    /**
     * With "innodb_snapshot_isolation", the default since MariaDB 11.6.2, a change of a row that another process has changed
     * since this transaction began to read ends the transaction. Processes that fill the index change the counters of common
     * words all the time, so that an item can fail at every try. The index only adds to the counters and subtracts from
     * them, which is right with the newest value, too. So its changes wait for each other, as on the versions before.
     *
     * @return bool false when there is nothing to restore. If the server refuses the setting, the item is only repeated
     */
    private function switchSnapshotIsolationOff(): bool
    {
        try {
            $this->hasSnapshotIsolation ??= $this->readSnapshotIsolation();
            if (!$this->hasSnapshotIsolation) {
                return false;
            }
            $this->connection->executeStatement(
                'SET @search_index_isolation = @@innodb_snapshot_isolation, SESSION innodb_snapshot_isolation = OFF'
            );

            return true;
        } catch (DoctrineException $ignored) {
            return $this->hasSnapshotIsolation = false;
        }
    }

    private function readSnapshotIsolation(): bool
    {
        // The version is known without a query. The platform can be another one, it comes from the settings of the project.
        // A proxy can report a version without "MariaDB": then the item is only repeated.
        if (!$this->connection->getDatabasePlatform() instanceof MySqlPlatform
            || stripos($this->getServerVersion(), 'mariadb') === false) {
            return false;
        }
        $variable = $this->connection->fetchNumeric("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'");

        return $variable !== false && $variable[1] === 'ON';
    }

    private function getServerVersion(): string
    {
        $connection = $this->connection->getWrappedConnection();

        return $connection instanceof ServerInfoAwareConnection ? (string)$connection->getServerVersion() : '';
    }

    private function restoreSnapshotIsolation(): void
    {
        if (!$this->connection->isConnected()) {
            // The next connection begins with the setting of the server
            return;
        }
        try {
            $this->connection->executeStatement('SET SESSION innodb_snapshot_isolation = @search_index_isolation');
        } catch (DoctrineException $ignored) {
            // Must not hide why the change failed, or that it is saved
            $this->closeConnection();
        }
    }

    private function closeConnection(): void
    {
        $this->connection->close();
        $this->hasSnapshotIsolation = null;
    }

    private function hadToGiveUp(Throwable $e): bool
    {
        // Doctrine has no exception of its own for it
        return $e instanceof DeadlockException
            || ($e instanceof DriverException
                && (int)$e->getErrorCode() === self::RECORD_HAS_CHANGED
                && $this->connection->getDatabasePlatform() instanceof MySqlPlatform);
    }

    /**
     * The savepoint is not one of Doctrine, which counts its own: after a deadlock MySQL, MariaDB and SQL Server have
     * ended the whole transaction, the savepoint is gone, and Doctrine would go on counting it.
     */
    private function inTransactionOfCaller(Closure $change): void
    {
        // A setting of the connection: without savepoints nothing of the caller can be saved after an error
        $usesSavepoints = $this->connection->getNestTransactionsWithSavepoints();
        if ($usesSavepoints) {
            $this->connection->createSavepoint(self::SAVEPOINT);
        }
        try {
            $change();
            if ($usesSavepoints) {
                $this->connection->releaseSavepoint(self::SAVEPOINT);
            }
        } catch (Throwable $e) {
            if (!$usesSavepoints) {
                $this->connection->setRollbackOnly();

                throw $e;
            }
            try {
                $this->connection->rollbackSavepoint(self::SAVEPOINT);
            } catch (Throwable $ignored) {
                // What the caller changed before is gone as well, so the rest must not be saved without it
                $this->connection->setRollbackOnly();
            }

            throw $e;
        }
    }

    /**
     * Throws nothing, because that would hide why the transaction has to end.
     */
    private function endTransaction(): void
    {
        try {
            // A COMMIT that failed has ended it for Doctrine, but perhaps not for the database
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();

                return;
            }
        } catch (Throwable $ignored) {
        }

        // The database gives up what is open, and the next statement connects again
        $this->closeConnection();
    }
}

class_alias(DoctrineDatabase::class, 'eZ\Publish\Core\Search\Legacy\Content\WordIndexer\Gateway\DoctrineDatabase');
