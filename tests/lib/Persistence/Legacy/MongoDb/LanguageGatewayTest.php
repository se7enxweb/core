<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Contracts\Core\Persistence\Content\Language;
use Ibexa\Core\Persistence\Legacy\Content\Language\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\Gateway\DoctrineDatabase;
use Ibexa\Core\Persistence\Legacy\Content\Language\Gateway\MongoDb;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(MongoDb::class)]
final class LanguageGatewayTest extends BaseGatewayComparisonTestCase
{
    /**
     * @param callable(Gateway): mixed $call
     */
    #[DataProvider('provideCalls')]
    public function testSameAsSql(callable $call): void
    {
        $sql = new DoctrineDatabase($this->getDatabaseConnection());
        $mongoDb = new MongoDb($this->storage);

        $this->assertSameBehavior(
            static fn (): mixed => $call($sql),
            static fn (): mixed => $call($mongoDb),
            [Gateway::CONTENT_LANGUAGE_TABLE]
        );
    }

    /**
     * @return iterable<string, array{callable(Gateway): mixed}>
     */
    public static function provideCalls(): iterable
    {
        yield 'load all' => [static fn (Gateway $g): array => $g->loadAllLanguagesData()];
        yield 'load by ids' => [static fn (Gateway $g): iterable => $g->loadLanguageListData([2, 8, 4711])];
        yield 'load by codes' => [
            static fn (Gateway $g): iterable => $g->loadLanguageListDataByLanguageCode(['ger-DE', 'xxx-XX']),
        ];
        yield 'insert' => [static fn (Gateway $g): array => [
            $g->insertLanguage(self::createLanguage('fre-FR', true)),
            $g->insertLanguage(self::createLanguage('nor-NO', false)),
        ]];
        yield 'insert into an empty table' => [static function (Gateway $g): int {
            foreach ([2, 4, 8] as $id) {
                $g->deleteLanguage($id);
            }

            return $g->insertLanguage(self::createLanguage('fre-FR', true));
        }];
        yield 'update' => [static function (Gateway $g): void {
            $language = self::createLanguage('fre-FR', false);
            $language->id = 4;
            $g->updateLanguage($language);
        }];
        yield 'delete' => [static fn (Gateway $g) => $g->deleteLanguage(4)];
        yield 'can be deleted' => [static fn (Gateway $g): string => implode(' ', array_map(
            static fn (int $id): string => $id . ($g->canDeleteLanguage($id) ? ' yes' : ' no'),
            [2, 4, 8, 16]
        ))];
    }

    private static function createLanguage(
        string $code,
        bool $isEnabled
    ): Language {
        $language = new Language();
        $language->languageCode = $code;
        $language->name = 'Language ' . $code;
        $language->isEnabled = $isEnabled;

        return $language;
    }
}
