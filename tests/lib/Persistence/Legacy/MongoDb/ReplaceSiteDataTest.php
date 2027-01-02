<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy\MongoDb;

use Ibexa\Core\Persistence\Legacy\SharedDatabase\SiteData\MongoDb;
use Ibexa\DoctrineSchema\MongoDb\ConnectionSettings;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(MongoDb::class)]
final class ReplaceSiteDataTest extends BaseGatewayComparisonTestCase
{
    public function testWritesOneDocument(): void
    {
        $siteData = new MongoDb($this->storage, ConnectionSettings::fromUrl((string)MongoDbDatabase::getUrl()));
        foreach (['first', 'second'] as $value) {
            $siteData->replaceValue('exp-platform-changes', $value);
            $rows = $this->storage->find('ibexa_site_data', ['name' => 'exp-platform-changes']);
            self::assertSame([$value], array_column($rows, 'value'));
            self::assertSame($value, $siteData->getValue('exp-platform-changes'));
        }
    }
}
