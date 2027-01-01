<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DBALException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Ibexa\Contracts\Core\Persistence\Content\Language\Handler as LanguageHandler;
use Ibexa\Contracts\Core\Persistence\Content\Type\Handler as ContentTypeHandler;
use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\Exceptions\NotImplementedException;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\LanguageSet;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\LanguageIds;

/**
 * Base criterion handler for field criteria.
 */
abstract class FieldBase extends CriterionHandler
{
    /**
     * Content type handler.
     *
     * @var ContentTypeHandler
     */
    protected $contentTypeHandler;

    /**
     * Language handler.
     *
     * @var LanguageHandler
     */
    protected $languageHandler;

    /**
     * @throws DBALException
     */
    public function __construct(
        Connection $connection,
        ContentTypeHandler $contentTypeHandler,
        LanguageHandler $languageHandler
    ) {
        parent::__construct($connection);

        $this->contentTypeHandler = $contentTypeHandler;
        $this->languageHandler = $languageHandler;
    }

    /**
     * Returns a field language join condition for the given $languageSettings.
     *
     * @param array $languageSettings
     *
     * @throws NotFoundException
     */
    protected function getFieldCondition(
        QueryBuilder $query,
        array $languageSettings
    ): string {
        // 1. Use main language(s) by default
        $expr = $query->expr();
        if (empty($languageSettings['languages'])) {
            return $expr->gt(
                $this->dbPlatform->getBitAndComparisonExpression(
                    'c.initial_language_id',
                    'f_def.language_id'
                ),
                $query->createNamedParameter(0, ParameterType::INTEGER)
            );
        }

        // 2. Otherwise use prioritized languages
        $languageIds = LanguageIds::get($this->languageHandler, $languageSettings['languages']);
        $leftSide = $this->dbPlatform->getBitAndComparisonExpression(
            sprintf(
                'c.language_mask - %s',
                $this->dbPlatform->getBitAndComparisonExpression(
                    'c.language_mask',
                    'f_def.language_id'
                )
            ),
            $query->createNamedParameter(1, ParameterType::INTEGER)
        );
        $rightSide = $this->dbPlatform->getBitAndComparisonExpression(
            'f_def.language_id',
            $query->createNamedParameter(1, ParameterType::INTEGER)
        );

        for (
            $index = count($languageIds) - 1,
            $multiplier = 2;
            $index >= 0;
            --$index
        ) {
            $languageId = $languageIds[$index];
            // It has no bit that could be compared, and takes no place in the order of those that have one
            if (LanguageSet::isExtraId($languageId)) {
                continue;
            }

            $addToLeftSide = $this->dbPlatform->getBitAndComparisonExpression(
                sprintf(
                    'c.language_mask - %s',
                    $this->dbPlatform->getBitAndComparisonExpression(
                        'c.language_mask',
                        'f_def.language_id'
                    )
                ),
                $languageId
            );
            $addToRightSide = $this->dbPlatform->getBitAndComparisonExpression(
                'f_def.language_id',
                $languageId
            );

            if ($multiplier > $languageId) {
                $factor = $multiplier / $languageId;
                for ($shift = 0; $factor > 1; $factor = $factor / 2, $shift++);
                $factorTerm = ' << ' . $shift;
                $addToLeftSide .= $factorTerm;
                $addToRightSide .= $factorTerm;
            } elseif ($multiplier < $languageId) {
                $factor = $languageId / $multiplier;
                for ($shift = 0; $factor > 1; $factor = $factor / 2, $shift++);
                $factorTerm = ' >> ' . $shift;
                $addToLeftSide .= $factorTerm;
                $addToRightSide .= $factorTerm;
            }

            $leftSide = "$leftSide + ($addToLeftSide)";
            $rightSide = "$rightSide + ($addToRightSide)";
            $multiplier *= 2;
        }

        return $expr->andX(
            $expr->gt(
                $this->dbPlatform->getBitAndComparisonExpression(
                    'c.language_mask',
                    'f_def.language_id'
                ),
                $query->createNamedParameter(0, ParameterType::INTEGER)
            ),
            $expr->lt($leftSide, $rightSide)
        );
    }

    /**
     * @param array $languageSettings
     * @param array $fieldWhereExpressions
     * @param array $fieldsInformation
     *
     * @return string
     *
     * @throws NotFoundException
     * @throws NotImplementedException
     */
    protected function getInExpressionWithFieldConditions(
        QueryBuilder $query,
        QueryBuilder $subSelect,
        array $languageSettings,
        array $fieldWhereExpressions,
        array $fieldsInformation
    ): string {
        if (empty($fieldWhereExpressions)) {
            throw new NotImplementedException(
                sprintf(
                    'The following Field Types are not searchable in the Legacy search engine: %s',
                    implode(', ', array_keys($fieldsInformation))
                )
            );
        }

        $expr = $subSelect->expr();
        $subSelect->where(
            $expr->andX(
                'f_def.version = c.current_version',
                $expr->orX(...$fieldWhereExpressions),
                // pass main Query Builder to set query parameters
                $this->getFieldCondition($query, $languageSettings)
            )
        );

        return $query->expr()->in(
            'c.id',
            $subSelect->getSQL()
        );
    }
}

class_alias(FieldBase::class, 'eZ\Publish\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler\FieldBase');
