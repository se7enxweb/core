<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Search\Legacy\Content\WordIndexer\Gateway;

use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\Core\Persistence\TransformationProcessor;
use Ibexa\Core\Search\Legacy\Content\FullTextData;
use Ibexa\Core\Search\Legacy\Content\FullTextValue;
use Ibexa\Core\Search\Legacy\Content\WordIndexer\Gateway;
use Ibexa\Core\Search\Legacy\Content\WordIndexer\Repository\SearchIndex;
use Ibexa\DoctrineSchema\MongoDb\Exception\TransactionConflictException;
use Throwable;

/**
 * Writes the word index that Exponential uses too.
 *
 * @internal
 */
final class MongoDb extends Gateway
{
    private const string WORDS = SearchIndex::SEARCH_WORD_TABLE;
    private const string LINKS = SearchIndex::SEARCH_OBJECT_WORD_LINK_TABLE;

    private const int LONGEST_WORD = 150;

    private const int ATTEMPTS = 10;

    /**
     * @param array{commands: string[]} $fullTextSearchConfiguration
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly TransformationProcessor $transformationProcessor,
        private readonly MaskGenerator $languageMaskGenerator,
        private readonly array $fullTextSearchConfiguration
    ) {}

    public function index(FullTextData $fullTextData): void
    {
        $links = [];
        foreach ($fullTextData->values as $value) {
            array_push($links, ...$this->getLinks($fullTextData, $value));
        }

        $this->runInTransaction(function () use ($fullTextData, $links): void {
            $this->removeWords((int)$fullTextData->id);
            if ($links === []) {
                return;
            }
            $wordIds = $this->countWords(array_column($links, 'word'));
            foreach ($links as $i => &$link) {
                $link['word_id'] = $wordIds[$link['word']];
                $link['prev_word_id'] = $i > 0 ? $wordIds[$links[$i - 1]['word']] : 0;
                $link['next_word_id'] = isset($links[$i + 1]) ? $wordIds[$links[$i + 1]['word']] : 0;
                $link['placement'] = $i;
            }
            unset($link);
            $this->storage->insertAll(self::LINKS, array_map(
                static fn (array $link): array => array_diff_key($link, ['word' => true]),
                $links
            ));
        });
    }

    public function bulkIndex(array $fullTextBulkData): void
    {
        foreach ($fullTextBulkData as $fullTextData) {
            $this->index($fullTextData);
        }
    }

    public function remove(
        $contentId,
        $versionId = null
    ): bool {
        $this->runInTransaction(function () use ($contentId): void {
            $this->removeWords((int)$contentId);
        });

        return true;
    }

    public function purgeIndex(): void
    {
        // Not in one transaction: that would have to finish within a minute, however large the index is
        $this->storage->deleteAll(self::LINKS);
        $this->storage->deleteAll(self::WORDS);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getLinks(
        FullTextData $data,
        FullTextValue $value
    ): array {
        $number = is_numeric(trim((string)$value->value)) ? (int)$value->value : 0;
        $text = $this->transformationProcessor->transform(
            $value->value,
            $value->transformationRules ?: $this->fullTextSearchConfiguration['commands']
        );
        $words = [];
        foreach ($value->splitFlag ? preg_split('/\W/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] : [$text] as $word) {
            if (trim($word) === '') {
                continue;
            }
            $word = mb_substr($word, 0, self::LONGEST_WORD);
            $words[] = $word;
            if (mb_strtolower(mb_substr($word, 0, 4)) === 'www.') {
                $words[] = substr($word, 4);
            }
        }
        $languageMask = $this->languageMaskGenerator->generateLanguageMaskFromLanguageCodes(
            [$value->languageCode],
            $value->isMainAndAlwaysAvailable
        );

        return array_map(fn (string $word): array => [
            'word' => $this->transformationProcessor->transformByGroup($word, 'lowercase'),
            'contentobject_id' => $data->id,
            'content_type_id' => $data->contentTypeId,
            'content_type_field_definition_id' => $value->fieldDefinitionId,
            'published' => $data->published,
            'section_id' => $data->sectionId,
            'identifier' => $value->fieldDefinitionIdentifier,
            'integer_value' => $number > DoctrineDatabase::DB_INT_MAX ? 0 : $number,
            'language_mask' => $languageMask,
            'frequency' => 0,
        ], $words);
    }

    /**
     * Counts the content for each of its words, and adds the words that are new.
     *
     * @param string[] $words
     *
     * @return array<string|int, int> word => id
     */
    private function countWords(array $words): array
    {
        $words = array_values(array_unique($words));
        $ids = $this->findWords($words);
        $this->storage->increment(self::WORDS, ['id' => ['ids' => array_values($ids)]], 'object_count', 1);

        $new = array_values(array_filter($words, static fn (string $word): bool => !isset($ids[$word])));
        $this->storage->insertAll(self::WORDS, array_map(
            static fn (string $word): array => ['word' => $word, 'object_count' => 1],
            $new
        ));

        return $new === [] ? $ids : $ids + $this->findWords($new);
    }

    /**
     * @param string[] $words
     *
     * @return array<string|int, int> word => id
     */
    private function findWords(array $words): array
    {
        return array_column(
            $this->storage->findColumns(self::WORDS, ['id', 'word'], ['word' => ['in' => $words]]),
            'id',
            'word'
        );
    }

    private function removeWords(int $contentId): void
    {
        $wordIds = array_values(array_unique(
            $this->storage->findColumn(self::LINKS, 'word_id', ['contentobject_id' => $contentId])
        ));
        if ($wordIds === []) {
            return;
        }
        $this->storage->increment(self::WORDS, ['id' => ['ids' => $wordIds]], 'object_count', -1);
        $this->storage->delete(self::WORDS, ['id' => ['ids' => $wordIds], 'object_count' => 0]);
        $this->storage->delete(self::LINKS, ['contentobject_id' => $contentId]);
    }

    /**
     * Contents that are saved at the same time share many words, so one of them often has to try again.
     *
     * @param callable(): void $write
     */
    private function runInTransaction(callable $write): void
    {
        $connection = $this->storage->getConnection();
        $isOutermost = !$connection->isTransactionActive();
        for ($attempt = 1;; ++$attempt) {
            $connection->beginTransaction();
            try {
                $write();
                $connection->commit();

                return;
            } catch (Throwable $e) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
                // Inside another transaction everything that belongs to it would have to be repeated
                if (!$isOutermost || !$e instanceof TransactionConflictException || $attempt === self::ATTEMPTS) {
                    throw $e;
                }
            }
            usleep(random_int(1, 10) * 1000 * $attempt);
        }
    }
}
