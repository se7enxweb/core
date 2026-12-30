<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase\MongoDb;

use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\ContentTypeService;
use Ibexa\Contracts\Core\Repository\LocationService;
use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\Language;
use Ibexa\Core\Repository\Values\User\UserReference;
use Ibexa\Tests\Integration\Core\IO\FlysystemTestAdapterInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Exponential and the platform on one MongoDB database.
 *
 * EXPONENTIAL_DIR is an installed Exponential, and DATABASE_URL the address of its database. The tests add to that
 * database, so it has to be one that is thrown away afterwards.
 */
abstract class BaseSharedDatabaseTestCase extends KernelTestCase
{
    protected const string TYPE = 'shared_item';
    protected const string SECTION = 'shared_section';
    protected const string STATE_GROUP = 'shared_review';
    protected const int ADMINISTRATOR = 14;

    /** What Exponential gets for the fields of an item: a value of each type */
    protected const string PLACE = '1|#59.913889|#10.752222|#Oslo';
    protected const int MOMENT = 1798607489;

    private static ?ExponentialKernel $exponential = null;

    /** The location all items of the tests are below, made by Exponential */
    private static int $rootLocationId;

    /** @var array<string, int> */
    private static array $stateIds;

    public static function setUpBeforeClass(): void
    {
        $directory = (string)getenv('EXPONENTIAL_DIR');
        if ($directory === '' || !str_starts_with(self::getDatabaseUrl(), 'mongodb')) {
            self::markTestSkipped('Set EXPONENTIAL_DIR to an Exponential on MongoDB, and DATABASE_URL to its database.');
        }
        // The configuration of the test kernel looks for it here only
        $_ENV['DATABASE_URL'] = self::getDatabaseUrl();
        if (self::$exponential !== null) {
            return;
        }

        $exponential = new ExponentialKernel($directory);
        $configuration = $exponential->run('configuration');
        self::assertSame('mongo', $configuration['engine']);
        TestKernel::$exponentialDirectory = $directory;
        TestKernel::$varDirectory = $configuration['var_dir'];
        TestKernel::$dataTypes = array_values(array_unique(array_merge(
            $configuration['data_types'],
            (new StoredDocuments(self::getDatabaseUrl()))->getValues('ezcontentclass_attribute', 'data_type_string')
        )));

        foreach (['eng-US', 'ger-DE'] as $locale) {
            $exponential->runStep('Language', ['mode' => 'ensure', 'locale' => $locale]);
        }
        $exponential->runStep('Section', ['mode' => 'ensure', 'identifier' => self::SECTION, 'name' => 'Shared section']);
        $group = $exponential->runStep('ObjectStateGroup', [
            'mode' => 'ensure',
            'language' => 'eng-US',
            'identifier' => self::STATE_GROUP,
            'name' => 'Review',
            'names' => ['ger-DE' => 'Prüfung'],
            'states' => [
                ['identifier' => 'open', 'name' => 'Open', 'names' => ['ger-DE' => 'Offen']],
                ['identifier' => 'approved', 'name' => 'Approved', 'names' => ['ger-DE' => 'Freigegeben']],
            ],
        ]);
        self::$stateIds = $group['state_ids'];
        $exponential->runStep('ContentClass', [
            'mode' => 'ensure',
            'language' => 'eng-US',
            'identifier' => self::TYPE,
            'name' => 'Shared item',
            'names' => ['ger-DE' => 'Gemeinsames Objekt'],
            'container' => true,
            'attributes' => array_map(
                static fn (string $identifier, string $type): array => [
                    'identifier' => $identifier,
                    'type' => $type,
                    'name' => ucfirst($identifier),
                    'searchable' => in_array($type, ['ezstring', 'eztext', 'ezkeyword'], true),
                    'translatable' => true,
                ],
                ['title', 'body', 'related', 'picture', 'document', 'keywords', 'link', 'place', 'number', 'ratio', 'flag', 'day', 'moment'],
                ['ezstring', 'eztext', 'ezobjectrelationlist', 'ezimage', 'ezbinaryfile', 'ezkeyword', 'ezurl', 'ezgmaplocation', 'ezinteger', 'ezfloat', 'ezboolean', 'ezdate', 'ezdatetime']
            ),
        ]);
        self::$rootLocationId = $exponential->runStep('Content', [
            'mode' => 'ensure',
            'language' => 'eng-US',
            'class' => self::TYPE,
            'parent' => 2,
            'remote_id' => 'shared-root',
            'fields' => ['title' => 'Shared root'],
        ])['node_id'];
        self::$exponential = $exponential;
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $files = self::getContainer()->get(FlysystemTestAdapterInterface::class);
        self::assertInstanceOf(FlysystemTestAdapterInterface::class, $files);
        $files->useRealFileSystem(true);
        $this->useUser(self::ADMINISTRATOR);
    }

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    protected static function getDatabaseUrl(): string
    {
        return (string)getenv('DATABASE_URL');
    }

    protected static function getExponential(): ExponentialKernel
    {
        self::assertNotNull(self::$exponential);

        return self::$exponential;
    }

    protected static function getRootLocationId(): int
    {
        return self::$rootLocationId;
    }

    protected static function getStateId(string $identifier): int
    {
        return self::$stateIds[$identifier];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected function getService(string $class): object
    {
        $service = self::getContainer()->get('test.' . $class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    protected function useUser(int $id): void
    {
        $this->getService(PermissionResolver::class)->setCurrentUserReference(new UserReference($id));
    }

    protected static function getFile(string $name): string
    {
        $source = dirname(__DIR__, 2) . '/Core/Repository/FieldType/_fixtures/' . $name;
        // Exponential imports files from its own directory and the directory for temporary files only
        $copy = sys_get_temp_dir() . '/shared-database-' . $name;
        self::assertTrue(copy($source, $copy));

        return $copy;
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array{object_id: int, node_id: int}
     */
    protected function publishInExponential(
        array $fields,
        ?int $parentLocationId = null,
        string $type = self::TYPE
    ): array {
        $values = self::getExponential()->runStep('Content', [
            'mode' => 'create',
            'language' => 'eng-US',
            'class' => $type,
            'parent' => $parentLocationId ?? self::$rootLocationId,
            'fields' => $fields,
        ]);

        return ['object_id' => (int)$values['object_id'], 'node_id' => (int)$values['node_id']];
    }

    /**
     * @param array<string, mixed> $fields
     */
    protected function publishOnPlatform(
        array $fields,
        ?int $parentLocationId = null,
        string $type = self::TYPE
    ): Content {
        $contentService = $this->getService(ContentService::class);
        $struct = $contentService->newContentCreateStruct(
            $this->getService(ContentTypeService::class)->loadContentTypeByIdentifier($type),
            'eng-US'
        );
        foreach ($fields as $identifier => $value) {
            $struct->setField($identifier, $value);
        }
        $location = $this->getService(LocationService::class)
            ->newLocationCreateStruct($parentLocationId ?? self::$rootLocationId);

        return $contentService->publishVersion($contentService->createContent($struct, [$location])->versionInfo);
    }

    protected function loadContent(
        int $id,
        ?int $version = null
    ): Content {
        return $this->getService(ContentService::class)->loadContent($id, Language::ALL, $version);
    }

    /**
     * @return array<string, mixed>
     */
    protected function readInExponential(int $contentId): array
    {
        return self::getExponential()->run('read', [$contentId]);
    }
}
