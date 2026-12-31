<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy;

use Closure;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Ibexa\Contracts\Core\Persistence\Content\Language\Handler as LanguageHandler;
use Ibexa\Contracts\Core\Repository\Values\Content\URLWildcard\Query\Criterion\MatchAll;
use Ibexa\Contracts\Core\Repository\Values\Content\URLWildcard\Query\SortClause\DestinationUrl;
use Ibexa\Core\FieldType\Image\ImageStorage\Gateway\DoctrineStorage;
use Ibexa\Core\IO\UrlRedecoratorInterface;
use Ibexa\Core\Persistence\Legacy\Content\Language\MaskGenerator;
use Ibexa\Core\Persistence\Legacy\Content\ObjectState\Gateway\DoctrineDatabase as ObjectStateGateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\Gateway\DoctrineDatabase as UrlAliasGateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Gateway\DoctrineDatabase as UrlWildcardGateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Query\CriteriaConverter;
use Ibexa\Core\Persistence\Legacy\Content\UrlWildcard\Query\CriterionHandler\MatchAll as MatchAllHandler;
use Ibexa\Core\Persistence\Legacy\User\Role\Gateway\DoctrineDatabase as RoleGateway;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Lists that are read in pages have an order, so that no entry is on two pages and another one on none.
 */
#[CoversClass(UrlAliasGateway::class)]
#[CoversClass(UrlWildcardGateway::class)]
#[CoversClass(RoleGateway::class)]
#[CoversClass(ObjectStateGateway::class)]
#[CoversClass(DoctrineStorage::class)]
final class ReadingInPagesTest extends TestCase
{
    public function testGlobalUrlAliases(): void
    {
        $connection = $this->getDatabaseConnection();
        foreach ([[2, 'a'], [1, 'b'], [1, 'a']] as $i => [$parent, $text]) {
            $connection->insert(UrlAliasGateway::TABLE, [
                'parent' => $parent,
                'text_md5' => $text,
                'text' => $text,
                'id' => $i + 1,
                'link' => $i + 1,
                'action' => 'module:content/search',
                'action_type' => 'module',
                'is_alias' => 1,
                'is_original' => 1,
                'lang_mask' => 3,
            ]);
        }
        $gateway = new UrlAliasGateway($connection, $this->createMaskGenerator());

        self::assertSame(
            [['1', 'a'], ['1', 'b'], ['2', 'a']],
            $this->readPages(['parent', 'text_md5'], static function (int $offset) use ($gateway): array {
                return $gateway->listGlobalEntries(null, $offset, 1);
            })
        );
    }

    public function testUrlWildcards(): void
    {
        $gateway = $this->createUrlWildcardGateway();

        self::assertSame(
            [['1'], ['2'], ['3']],
            $this->readPages(['id'], static function (int $offset) use ($gateway): array {
                return $gateway->loadUrlWildcardsData($offset, 1);
            })
        );
    }

    public function testFoundUrlWildcardsWithTheSameDestination(): void
    {
        $gateway = $this->createUrlWildcardGateway();

        self::assertSame(
            [['1'], ['2'], ['3']],
            $this->readPages(['id'], static function (int $offset) use ($gateway): array {
                return $gateway->find(new MatchAll(), $offset, 1, [new DestinationUrl()])['rows'];
            })
        );
    }

    public function testRoleAssignments(): void
    {
        $this->insertSharedDatabaseFixture();
        $gateway = new RoleGateway($this->getDatabaseConnection());

        self::assertSame(
            [['28'], ['31'], ['37']],
            $this->readPages(['id'], static function (int $offset) use ($gateway): array {
                return $gateway->loadRoleAssignmentsByRoleIdWithOffsetAndLimit(1, $offset, 1);
            })
        );
    }

    /**
     * Offset and limit count groups: a page has one group with all its translations.
     */
    public function testObjectStateGroups(): void
    {
        $connection = $this->getDatabaseConnection();
        foreach ([2 => [2], 1 => [4, 2]] as $groupId => $languageIds) {
            $connection->insert(ObjectStateGateway::OBJECT_STATE_GROUP_TABLE, [
                'id' => $groupId,
                'identifier' => 'group' . $groupId,
                'default_language_id' => 2,
                'language_mask' => 6,
            ]);
            foreach ($languageIds as $languageId) {
                $connection->insert(ObjectStateGateway::OBJECT_STATE_GROUP_LANGUAGE_TABLE, [
                    'contentobject_state_group_id' => $groupId,
                    'real_language_id' => $languageId,
                    'language_id' => $languageId,
                    'name' => 'Group',
                    'description' => 'In language ' . $languageId,
                ]);
            }
        }
        $gateway = new ObjectStateGateway($connection, $this->createMaskGenerator());

        self::assertSame(
            [['1', '2'], ['1', '4'], ['2', '2']],
            $this->readPages(
                ['ibexa_object_state_group_id', 'ibexa_object_state_group_language_real_language_id'],
                static function (int $offset) use ($gateway): array {
                    return array_merge([], ...$gateway->loadObjectStateGroupListData($offset, 1));
                },
                'ibexa_object_state_group_id'
            )
        );
    }

    public function testImages(): void
    {
        $connection = $this->getDatabaseConnection();
        // the last one is there for two versions
        foreach ([[2, 'a.jpg'], [1, 'b.jpg'], [1, 'a.jpg'], [1, 'a.jpg']] as [$fieldId, $path]) {
            $connection->insert(DoctrineStorage::IMAGE_FILE_TABLE, [
                'contentobject_attribute_id' => $fieldId,
                'filepath' => $path,
            ]);
        }
        $gateway = new DoctrineStorage($this->createMock(UrlRedecoratorInterface::class), $connection);

        self::assertSame(
            [['1', 'a.jpg'], ['1', 'b.jpg'], ['2', 'a.jpg']],
            $this->readPages(
                ['contentobject_attribute_id', 'filepath'],
                static function (int $offset) use ($gateway): array {
                    return $gateway->getImagesData($offset, 1);
                }
            )
        );
    }

    private function createUrlWildcardGateway(): UrlWildcardGateway
    {
        $connection = $this->getDatabaseConnection();
        foreach ([3, 1, 2] as $id) {
            $connection->insert(UrlWildcardGateway::URL_WILDCARD_TABLE, [
                'id' => $id,
                'source_url' => 'source' . $id . '/*',
                'destination_url' => 'destination/{1}',
                'type' => 1,
            ]);
        }

        return new UrlWildcardGateway($connection, new CriteriaConverter([new MatchAllHandler()]));
    }

    private function createMaskGenerator(): MaskGenerator
    {
        return new MaskGenerator($this->createMock(LanguageHandler::class));
    }

    /**
     * @param list<string> $columns
     * @param Closure(int): array<array<string, mixed>> $readPage
     * @param string|null $entryColumn the id of an entry that has several rows, all of them on its page. Without it,
     *        each row is an entry.
     *
     * @return list<list<string>>
     */
    private function readPages(
        array $columns,
        Closure $readPage,
        ?string $entryColumn = null
    ): array {
        $connection = $this->getDatabaseConnection();
        $isSqlite = $connection->getDatabasePlatform() instanceof SQLitePlatform;
        if ($isSqlite) {
            // made for finding queries that need an order and have none: these get their rows backwards
            $connection->executeStatement('PRAGMA reverse_unordered_selects = ON');
        }

        try {
            $entries = [];
            $earlierIds = [];
            for ($offset = 0; ($rows = $readPage($offset)) !== []; ++$offset) {
                if ($entryColumn === null) {
                    self::assertCount(1, $rows);
                } else {
                    $ids = array_values(array_unique(array_map('strval', array_column($rows, $entryColumn))));
                    self::assertCount(1, $ids, 'A page has more than one entry.');
                    self::assertNotContains($ids[0], $earlierIds, 'The rows of an entry are on two pages.');
                    $earlierIds[] = $ids[0];
                }
                foreach ($rows as $row) {
                    $entries[] = array_map(static function (string $column) use ($row): string {
                        return (string)$row[$column];
                    }, $columns);
                }
            }
        } finally {
            if ($isSqlite) {
                // the tests after this one have the same connection
                $connection->executeStatement('PRAGMA reverse_unordered_selects = OFF');
            }
        }

        return $entries;
    }
}
