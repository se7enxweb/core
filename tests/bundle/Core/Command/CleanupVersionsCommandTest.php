<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Bundle\Core\Command;

use Ibexa\Bundle\Core\Command\CleanupVersionsCommand;
use Ibexa\Contracts\Core\Container\ApiLoader\RepositoryConfigurationProviderInterface;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Tests\Core\Persistence\Legacy\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionMethod;

#[CoversClass(CleanupVersionsCommand::class)]
final class CleanupVersionsCommandTest extends TestCase
{
    public function testContentWithMoreVersionsThanKeptIsFound(): void
    {
        $this->insertSharedDatabaseFixture();

        self::assertSame([11, 14], $this->findContent(0));
        self::assertSame([], $this->findContent(1000));
    }

    /**
     * @return int[]
     */
    private function findContent(int $keep): array
    {
        $command = new CleanupVersionsCommand(
            self::createStub(Repository::class),
            self::createStub(RepositoryConfigurationProviderInterface::class),
            $this->getDatabaseConnection()
        );
        $ids = array_map('intval', (new ReflectionMethod($command, 'getObjectsIds'))->invoke(
            $command,
            $keep,
            CleanupVersionsCommand::VERSION_ARCHIVED
        ));
        sort($ids);

        return $ids;
    }
}
