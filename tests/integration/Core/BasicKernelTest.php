<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core;

use Ibexa\Contracts\Core\Persistence\Content\Type;
use Ibexa\Contracts\Core\Persistence\Handler as PersistenceHandler;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Test\Core\IbexaKernelTestCase;
use Ibexa\Core\Persistence\UncachedFieldDefinitionLoader;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * Schema and fixtures are imported once, before the suite runs, by tests/integration/bootstrap.php —
 * this test only needs to boot the kernel.
 */
#[CoversNothing]
final class BasicKernelTest extends IbexaKernelTestCase
{
    public function testBasicKernelCompiles(): void
    {
        $this->getIbexaTestCore()->getServiceByClassName(Repository::class);
        $this->expectNotToPerformAssertions();
    }

    public function testRouterIsAvailable(): void
    {
        $router = self::getContainer()->get('router');
        $router->match('/');
        $this->expectNotToPerformAssertions();
    }

    public function testFieldDefinitionsCanBeReadPastEveryCache(): void
    {
        $handler = $this->getIbexaTestCore()
            ->getServiceByClassName(PersistenceHandler::class)
            ->contentTypeHandler();
        self::assertInstanceOf(UncachedFieldDefinitionLoader::class, $handler);

        $folderId = $handler->loadByIdentifier('folder')->id;

        self::assertNotEmpty($handler->loadFieldDefinitionsUncached($folderId, Type::STATUS_DEFINED));
    }
}
