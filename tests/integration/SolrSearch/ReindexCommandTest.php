<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SolrSearch;

use DateTime;
use Ibexa\Bundle\Core\Command\ReindexCommand;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentMetadataUpdateStruct;
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Query\Criterion;
use Ibexa\Contracts\Core\Repository\Values\Content\Search\SearchHit;
use Ibexa\Contracts\Core\Repository\Values\ValueObject;
use Ibexa\Contracts\Core\Search\Handler as SearchHandler;
use Ibexa\Contracts\Core\Test\IbexaKernelTestCase;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Fills the index of a search server with the command. Needs Solr and the configuration
 * phpunit-integration-legacy-solr.xml, which names the kernel.
 */
final class ReindexCommandTest extends IbexaKernelTestCase
{
    private const int CONTENT_PUBLISHED = 1;

    protected function setUp(): void
    {
        self::bootKernel();
        self::loadSchema();
        self::loadFixtures();
        self::setAdministratorUser();
        // The data was written without the repository, so the index knows nothing of it
        $handler = self::getServiceByClassName(SearchHandler::class, 'Ibexa\Solr\Handler');
        $handler->purgeIndex();
        self::assertSame([], $this->findIndexedIds());
    }

    public function testWholeIndex(): void
    {
        $published = $this->getPublishedIds();
        self::assertGreaterThan(5, count($published));

        // Portions smaller than the whole, so that the list is read in several steps
        $this->reindex(['--iteration-count' => '3']);
        self::assertSame($published, $this->findIndexedIds());
    }

    /**
     * The command starts itself for every portion.
     */
    public function testSeveralProcesses(): void
    {
        $output = $this->reindex(['--processes' => '2', '--iteration-count' => '5']);

        self::assertStringContainsString('using 2 parallel child processes', $output);
        self::assertSame($this->getPublishedIds(), $this->findIndexedIds());
    }

    public function testListedContent(): void
    {
        $ids = array_slice($this->getPublishedIds(), 0, 2);

        $this->reindex(['--content-ids' => implode(',', $ids)]);
        self::assertSame($ids, $this->findIndexedIds());
    }

    public function testSubtree(): void
    {
        $location = self::getLocationService()->loadLocation(5);
        $expected = [];
        foreach (self::getLocationService()->loadLocationChildren($location) as $child) {
            $expected[] = $child->contentId;
        }
        self::assertNotEmpty($expected);

        $this->reindex(['--subtree' => (string)$location->id]);
        $found = $this->findIndexedIds();
        self::assertContains($location->contentId, $found);
        self::assertSame([], array_diff($expected, $found));
        self::assertLessThan(count($this->getPublishedIds()), count($found));
    }

    public function testChangesSinceATime(): void
    {
        $contentService = self::getContentService();
        $changed = $this->getPublishedIds()[0];
        $contentService->updateContentMetadata(
            $contentService->loadContentInfo($changed),
            $this->createMetadataUpdate()
        );
        self::getServiceByClassName(SearchHandler::class, 'Ibexa\Solr\Handler')->purgeIndex();

        $this->reindex(['--since' => '2040-01-01']);
        self::assertSame([$changed], $this->findIndexedIds());
    }

    private function createMetadataUpdate(): ContentMetadataUpdateStruct
    {
        $update = self::getContentService()->newContentMetadataUpdateStruct();
        $update->modificationDate = new DateTime('2040-01-02');

        return $update;
    }

    /**
     * @param array<string, string> $options
     */
    private function reindex(array $options): string
    {
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $command = $application->find('ibexa:reindex');
        if ($command instanceof LazyCommand) {
            $command = $command->getCommand();
        }
        // Another process needs a console, which only a project has
        (new ReflectionProperty(ReindexCommand::class, 'projectDir'))->setValue($command, __DIR__ . '/_fixtures/project');
        $tester = new ApplicationTester($application);
        $status = $tester->run(
            ['command' => 'ibexa:reindex'] + $options + ['--processes' => '1'],
            ['interactive' => false]
        );
        self::assertSame(0, $status, $tester->getDisplay());

        return $tester->getDisplay();
    }

    /**
     * @return int[]
     */
    private function getPublishedIds(): array
    {
        $ids = [];
        foreach (self::getFixtures() as $fixture) {
            foreach ($fixture->load()['ibexa_content'] ?? [] as $row) {
                if ((int)$row['status'] === self::CONTENT_PUBLISHED) {
                    $ids[] = (int)$row['id'];
                }
            }
        }
        sort($ids);

        return $ids;
    }

    /**
     * @return int[]
     */
    private function findIndexedIds(): array
    {
        $result = self::getSearchService()->findContentInfo(
            new Query(['filter' => new Criterion\MatchAll(), 'limit' => 1000]),
            [],
            false
        );
        $ids = array_map(
            static fn (SearchHit $hit): int => self::getContentId($hit->valueObject),
            $result->searchHits
        );
        sort($ids);

        return $ids;
    }

    private static function getContentId(ValueObject $content): int
    {
        self::assertInstanceOf(ContentInfo::class, $content);

        return $content->id;
    }
}
