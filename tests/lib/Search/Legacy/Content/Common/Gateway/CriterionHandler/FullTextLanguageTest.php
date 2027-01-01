<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler;

use Doctrine\DBAL\DriverManager;
use Ibexa\Contracts\Core\Persistence\Content\Language;
use Ibexa\Contracts\Core\Persistence\Content\Language\Handler as LanguageHandler;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Core\Persistence\Doctrine\JoinedTablesTracker;
use Ibexa\Core\Persistence\Legacy\Content\Language\ExtraLanguage\LanguageSet;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use Ibexa\Core\Persistence\TransformationProcessor;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\CriteriaConverter;
use Ibexa\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler\FullText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Words that Exponential indexed have no language (0). A search in any language finds them.
 */
final class FullTextLanguageTest extends TestCase
{
    /** Content ID => language mask of its word; English is 2, German 4, always available 1 */
    private const array MASKS = [1 => 0, 2 => 2, 3 => 4, 4 => 5];

    /**
     * @param list<string> $languages
     * @param list<int> $expectedIds
     */
    #[DataProvider('provideLanguages')]
    public function testLanguages(
        array $languages,
        bool $useAlwaysAvailable,
        array $expectedIds
    ): void {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE ibexa_content (id INTEGER)');
        $connection->executeStatement('CREATE TABLE ibexa_search_word (id INTEGER, word VARCHAR(150), object_count INTEGER)');
        $connection->executeStatement(
            'CREATE TABLE ibexa_search_object_word_link (contentobject_id INTEGER, word_id INTEGER, language_mask INTEGER)'
        );
        $connection->insert('ibexa_search_word', ['id' => 1, 'word' => 'apple', 'object_count' => 4]);
        foreach (self::MASKS as $id => $mask) {
            $connection->insert('ibexa_content', ['id' => $id]);
            $connection->insert(
                'ibexa_search_object_word_link',
                ['contentobject_id' => $id, 'word_id' => 1, 'language_mask' => $mask]
            );
        }

        $processor = self::createStub(TransformationProcessor::class);
        $processor->method('transform')->willReturnArgument(0);
        $handler = new FullText(
            $connection,
            $processor,
            new MaskGenerator($this->createLanguageHandler()),
            new JoinedTablesTracker(),
            ['stopWordThresholdFactor' => 1]
        );

        $query = $connection->createQueryBuilder();
        $query
            ->select('c.id')
            ->from('ibexa_content', 'c')
            ->where(
                $handler->handle(
                    self::createStub(CriteriaConverter::class),
                    $query,
                    new Criterion\FullText('apple'),
                    ['languages' => $languages, 'useAlwaysAvailable' => $useAlwaysAvailable]
                )
            )
            ->orderBy('c.id');
        $ids = $connection->fetchFirstColumn($query->getSQL(), $query->getParameters(), $query->getParameterTypes());

        self::assertSame($expectedIds, array_map('intval', $ids));
    }

    /**
     * @return iterable<string, array{list<string>, bool, list<int>}>
     */
    public static function provideLanguages(): iterable
    {
        yield 'no language asked for' => [[], true, [1, 2, 3, 4]];
        yield 'one language' => [['eng-GB'], false, [1, 2]];
        yield 'one language, and what is always available' => [['eng-GB'], true, [1, 2, 4]];
        yield 'two languages' => [['eng-GB', 'ger-DE'], false, [1, 2, 3, 4]];
        yield 'a language beyond the 62 of the mask' => [['tlh-KL'], false, [1]];
    }

    private function createLanguageHandler(): LanguageHandler
    {
        $ids = ['eng-GB' => 2, 'ger-DE' => 4, 'tlh-KL' => LanguageSet::FIRST_EXTRA_ID];
        $handler = self::createStub(LanguageHandler::class);
        $handler->method('loadListByLanguageCodes')->willReturnCallback(
            static function (array $codes) use ($ids): array {
                $languages = [];
                foreach ($codes as $code) {
                    $languages[$code] = new Language(['id' => $ids[$code], 'languageCode' => $code]);
                }

                return $languages;
            }
        );

        return $handler;
    }
}
