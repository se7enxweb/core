<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase\MongoDb;

use Ibexa\Core\Persistence\Legacy\SharedDatabase\ExtraLanguagesGuard;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

/**
 * More than 62 languages: the platform reads next to them and does not save.
 *
 * Nothing switches them off again, so this has a run of its own after the other tests.
 */
#[Group('extra-languages')]
final class ExtraLanguagesTest extends BaseSharedDatabaseTestCase
{
    public function testReadingAndSaving(): void
    {
        $id = $this->publishInExponential(['title' => 'Before'])['object_id'];
        self::assertSame('enabled', self::getExponential()->run('enable_extra_languages'));
        self::assertGreaterThan(62, self::getExponential()->run('add_extra_language', ['nor-NO']));
        $exponential = self::getExponential();
        $exponential->runStep('Content', ['mode' => 'update', 'object' => $id, 'language' => 'nor-NO', 'fields' => ['title' => 'Norsk']]);
        self::assertSame('Norsk', $this->readInExponential($id)['names']['nor-NO'] ?? null);

        self::ensureKernelShutdown();
        $this->setUp();
        self::assertSame('Before', (string)$this->loadContent($id)->getFieldValue('title', 'eng-US'));
        try {
            $this->publishOnPlatform(['title' => 'Refused']);
            self::fail('It was saved');
        } catch (RuntimeException $e) {
            self::assertSame(ExtraLanguagesGuard::MESSAGE, $e->getMessage());
        }

        $exponential->runStep('Content', ['mode' => 'update', 'object' => $id, 'language' => 'eng-US', 'fields' => ['title' => 'After']]);
        self::assertSame('After', (string)$this->loadContent($id)->getFieldValue('title', 'eng-US'));
        self::assertSame('Norsk', $this->readInExponential($id)['names']['nor-NO'] ?? null);
    }
}
