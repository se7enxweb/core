<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\MongoDb\Search\CriterionHandler;

use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\CriterionInterface;
use Ibexa\Core\Base\Exceptions\InvalidArgumentException;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Condition;
use Ibexa\Core\Persistence\Legacy\MongoDb\Search\Context;
use Ibexa\Core\Persistence\TransformationProcessor;
use Ibexa\Core\Search\Legacy\Content\WordIndexer\Repository\SearchIndex;

/**
 * Looks for words in the index that Exponential uses too.
 *
 * @internal
 */
final class FullTextHandler extends BaseHandler
{
    /** @var TransformationProcessor */
    private $transformationProcessor;

    /** @var MaskGenerator */
    private $languageMaskGenerator;

    /** @var array{stopWordThresholdFactor: float|int, enableWildcards: bool, commands: string[]} */
    private $configuration;

    /**
     * @param array{stopWordThresholdFactor: float|int, enableWildcards: bool, commands: string[]} $configuration
     */
    public function __construct(
        TransformationProcessor $transformationProcessor,
        MaskGenerator $languageMaskGenerator,
        array $configuration
    ) {
        $factor = $configuration['stopWordThresholdFactor'];
        if ($factor < 0 || $factor > 1) {
            throw new InvalidArgumentException(
                "\$configuration['stopWordThresholdFactor']",
                'Stop Word Threshold Factor needs to be between 0 and 1, got: ' . $factor
            );
        }
        $this->transformationProcessor = $transformationProcessor;
        $this->languageMaskGenerator = $languageMaskGenerator;
        $this->configuration = $configuration;
    }

    public function getCondition(
        CriterionInterface $criterion,
        Context $context
    ): ?Condition {
        if (!$criterion instanceof Criterion\FullText) {
            return null;
        }
        if (!is_string($criterion->value)) {
            throw new InvalidArgumentException('$criterion->value', 'must be a string');
        }

        $filter = ['word_id' => ['in' => $this->findWords($criterion->value, $context)]];
        $languageSettings = $context->getLanguageSettings();
        if (!empty($languageSettings['languages'])) {
            $languageMask = $this->languageMaskGenerator->generateLanguageMaskOfExistingLanguages(
                $languageSettings['languages'],
                $languageSettings['useAlwaysAvailable'] ?? true
            );
            $filter['or'] = [
                ['language_mask' => ['bits' => $languageMask]],
                // Words indexed by the Exponential kernel sharing the database, which does not store the language
                ['language_mask' => 0],
            ];
        }

        return Condition::contentIn($context->findIds(
            SearchIndex::SEARCH_OBJECT_WORD_LINK_TABLE,
            'contentobject_id',
            $filter,
            'contentobject_id'
        ));
    }

    /**
     * @return int[]
     */
    private function findWords(
        string $text,
        Context $context
    ): array {
        $transformed = $this->transformationProcessor->transform($text, $this->configuration['commands']);
        $words = preg_split('/[^\w|*]/u', $transformed, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words[] = $text;

        $filters = [];
        foreach (array_unique($words) as $word) {
            $filters[] = ['word' => $this->getWordFilter((string)$word)];
        }
        $filter = ['or' => $filters];

        $factor = $this->configuration['stopWordThresholdFactor'];
        if ($factor < 1) {
            // Words that most contents have say nothing
            $contents = $context->getStorage()->count(ContentGateway::CONTENT_ITEM_TABLE);
            $filter['object_count'] = ['lt' => (int)($contents * $factor)];
        }

        return $context->getStorage()->findColumn(SearchIndex::SEARCH_WORD_TABLE, 'id', $filter);
    }

    /**
     * @return array<string, mixed>
     */
    private function getWordFilter(string $word): array
    {
        if ($this->configuration['enableWildcards'] && $word !== '') {
            if ($word[0] === '*') {
                return ['like' => ['', substr($word, 1)]];
            }
            if (substr($word, -1) === '*') {
                return ['prefix' => substr($word, 0, -1)];
            }
        }

        return ['in' => [$word]];
    }
}
