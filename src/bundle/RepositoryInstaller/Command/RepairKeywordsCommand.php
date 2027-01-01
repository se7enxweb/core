<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\RepositoryInstaller\Command;

use Doctrine\DBAL\Connection;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\Doctrine\NamesMiddleware;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\LostKeywords;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'exponential:database:repair-keywords',
    description: 'Gives versions made in Exponential the keywords back they lost on a shared database'
)]
final class RepairKeywordsCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        private readonly CacheItemPoolInterface $cachePool
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'apply',
                null,
                InputOption::VALUE_NONE,
                'Repair the versions. Without this option the command only lists them.'
            )
            ->setHelp(
                <<<'HELP'
                Exponential made new versions of content without the keywords the platform had linked to the version before.
                This command finds such versions and links the keywords of the version before to them.

                Run it <info>once, straight after changing to an Exponential that keeps the keywords</info>, and before
                editors remove keywords there. In the database, a field that was emptied in Exponential on purpose looks the
                same as one that lost its keywords, and would get them back.

                Versions that were saved without keywords in the platform after the loss are only listed. Check them and
                enter the keywords again where they are missing.

                Back up the database before you add <info>--apply</info>. With this option the command also clears the whole
                content cache of the platform, so the first pages after it take longer.
                HELP
            );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $io = new SymfonyStyle($input, $output);
        if (!NamesMiddleware::isUsedBy($this->connection)) {
            $io->success('Nothing to do: the platform does not share this database with Exponential.');

            return self::SUCCESS;
        }

        $lostKeywords = new LostKeywords($this->connection);
        $certain = $uncertain = [];
        foreach ($lostKeywords->find() as $version) {
            if ($version['isCertain']) {
                $certain[] = $version;
            } else {
                $uncertain[] = $version;
            }
        }
        if ($certain === [] && $uncertain === []) {
            $io->success('Nothing to do: no version has lost its keywords.');

            return self::SUCCESS;
        }

        $apply = $input->getOption('apply') && $certain !== [];
        if ($apply) {
            $this->connection->transactional(static function () use ($lostKeywords, $certain): void {
                foreach ($certain as $version) {
                    $lostKeywords->restore($version['fieldId'], $version['versionNo'], $version['keywords']);
                }
            });
            $this->cachePool->clear();
        }

        $this->list($io, $apply ? 'Repaired' : 'Lost their keywords', $certain);
        $this->list($io, 'Saved without keywords in the platform afterwards, to be checked by you', $uncertain);
        if ($apply) {
            $io->success(sprintf('Versions that have their keywords again: %d. Run "exponential:reindex" to find them by keyword.', count($certain)));
        } else {
            $io->note($certain === [] ? 'Nothing was changed.' : 'Nothing was changed. Back up the database, then run the command again with --apply.');
        }

        return self::SUCCESS;
    }

    /**
     * @param list<array{contentId: int, fieldId: int, versionNo: int, language: string, keywords: array<int, string>, isCertain: bool}> $versions
     */
    private function list(
        SymfonyStyle $io,
        string $title,
        array $versions
    ): void {
        if ($versions === []) {
            return;
        }

        $io->section($title);
        $io->table(['Content', 'Version', 'Language', 'Keywords'], array_map(
            static fn (array $version): array => [
                $version['contentId'],
                $version['versionNo'],
                $version['language'],
                implode(', ', $version['keywords']),
            ],
            $versions
        ));
    }
}
