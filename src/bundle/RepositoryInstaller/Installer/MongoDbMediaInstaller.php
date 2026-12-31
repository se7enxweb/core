<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Installer;

use Ibexa\Core\Persistence\Legacy\Content\Gateway;
use Ibexa\Core\Persistence\Legacy\Content\UrlAlias\Gateway as UrlAliasGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;
use Ibexa\DoctrineSchema\MongoDb\CollectionDefinitions;
use RuntimeException;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;

/**
 * Installs the media site demo on an empty MongoDB database.
 *
 * The content is that of the other databases. The layouts are kept by Exponential Layouts there, which has collections
 * of its own, so they are imported from an export of the same demo. The command does that at the end, when the
 * settings this installer writes are in use.
 *
 * @internal
 */
final class MongoDbMediaInstaller implements Installer, HasFollowUpCommands
{
    use MediaSiteStorageTrait;

    public const string LAYOUTS_FILE = __DIR__ . '/../../../../data/mongodb/media_layouts.json';
    public const string RULES_FILE = __DIR__ . '/../../../../data/mongodb/media_rules.json';

    /** One of the collections the package for layouts brings */
    private const string LAYOUTS_COLLECTION = 'explayouts_layout';

    /** Tables of the demo that have no collection: the layouts of the Platform, and a bundle the projects do not have */
    private const string TABLES_LEFT_OUT = '/^(nglayouts_|novaseo_meta$)/';

    /** The demo has its own addresses, as in {@see ExponentialMediaInstaller::CORE_TABLES_WITHOUT_MEDIA_DATA} */
    private const string CORE_TABLE_LEFT_OUT = 'ibexa_url_alias';

    private OutputInterface $output;

    private string $projectDir = '';

    private bool $isContentCreated = false;

    public function __construct(
        private readonly MongoDbInstaller $installer,
        private readonly Storage $storage,
        private readonly CollectionDefinitions $definitions,
        private readonly ContainerBagInterface $parameters
    ) {
        $this->output = new NullOutput();
    }

    public function setProjectDir(string $projectDir): void
    {
        $this->projectDir = $projectDir;
    }

    public function setOutput(OutputInterface $output): void
    {
        $this->output = $output;
        $this->installer->setOutput($output);
    }

    public function importSchema(): void
    {
        // Before anything is written
        $this->checkDatabaseIsEmpty();
        $this->getDemoRows();

        $this->installer->importSchema();
    }

    public function importData(): void
    {
        $this->checkDatabaseIsEmpty();
        $data = array_replace(MongoDbInstaller::getCoreData(), $this->getDemoRows());
        unset($data[self::CORE_TABLE_LEFT_OUT]);
        $this->installer->insertRows($data);
        $this->isContentCreated = true;

        $map = $this->parameters->has(LayoutsLocationSettings::PARAMETER)
            ? $this->parameters->get(LayoutsLocationSettings::PARAMETER)
            : [];
        $settings = new LayoutsLocationSettings($this->projectDir, is_array($map) ? $map : []);
        foreach ($settings->useOwnLocations() as $message) {
            $this->output->writeln('<info>' . $message . '</info>');
        }
    }

    public function getFollowUpCommands(): array
    {
        if (!$this->isContentCreated) {
            return [];
        }

        return [
            sprintf('nglayouts:import %s --mode=overwrite', escapeshellarg((string)realpath(self::LAYOUTS_FILE))),
            sprintf('nglayouts:import %s --mode=copy', escapeshellarg((string)realpath(self::RULES_FILE))),
        ];
    }

    private function checkDatabaseIsEmpty(): void
    {
        $count = $this->storage->count(Gateway::CONTENT_ITEM_TABLE);
        if ($count > 0) {
            throw new RuntimeException(sprintf(
                'The type "exponential-media" needs an empty MongoDB database. This one has %d content items. Nothing was changed.',
                $count
            ));
        }
    }

    /**
     * @return array<string, array<int, array<string, mixed>>> rows by table
     */
    private function getDemoRows(): array
    {
        $rows = array_filter(
            MediaSiteData::read(),
            static fn (string $table): bool => preg_match(self::TABLES_LEFT_OUT, $table) !== 1,
            ARRAY_FILTER_USE_KEY
        );

        $needed = [self::LAYOUTS_COLLECTION];
        foreach (array_keys($rows) as $table) {
            // This table only counts, which a counter does on MongoDB
            if ($table !== UrlAliasGateway::INCR_TABLE) {
                $needed[] = $this->storage->getCollection($table);
            }
        }
        $missing = array_filter($needed, fn (string $collection): bool => !$this->definitions->has($collection));
        if ($missing !== []) {
            throw new RuntimeException(sprintf(
                'The type "exponential-media" needs versions of the packages for layouts, tags and field types that can use '
                . 'MongoDB. No package brings these collections: %s. Nothing was changed. The type "exponential-oss" does not need them.',
                implode(', ', $missing)
            ));
        }

        return $rows;
    }
}
