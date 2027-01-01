<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\RepositoryInstaller\Installer;

use Doctrine\DBAL\Connection;
use Ibexa\Bundle\RepositoryInstaller\Installer\CoreInstaller;
use Ibexa\Tests\Integration\RepositoryInstaller\TestCase;
use Symfony\Component\Console\Output\NullOutput;

final class InstalledNamesTest extends TestCase
{
    /**
     * Exponential finds no name for a site without the language of the content otherwise, and stops at addresses below it.
     */
    public function testNamesAreAlwaysAvailableLikeTheirContent(): void
    {
        self::bootKernel();
        $installer = self::getServiceByClassName(CoreInstaller::class);
        $installer->setOutput(new NullOutput());
        $installer->importSchema();
        $installer->importData();

        $contents = self::getServiceByClassName(Connection::class)->fetchAllAssociative(
            'SELECT c.id, c.language_mask, c.initial_language_id, n.language_id FROM ezcontentobject c'
            . ' INNER JOIN ezcontentobject_name n ON n.contentobject_id = c.id AND n.content_version = c.current_version ORDER BY c.id'
        );

        self::assertNotEmpty($contents);
        foreach ($contents as $content) {
            self::assertSame(
                (int)$content['initial_language_id'] | ((int)$content['language_mask'] & 1),
                (int)$content['language_id'],
                'content ' . $content['id']
            );
        }
    }
}
