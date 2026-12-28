<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Bundle\Core\Command;

use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\VersionInfo;
use Ibexa\Core\Base\Exceptions\InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Throwable;

/**
 * Console Command which deletes a given Translation from all the Versions of a given Content Item.
 */
class DeleteContentTranslationCommand extends Command implements BackwardCompatibleCommand
{
    /** @var Repository */
    private $repository;

    /** @var ContentService */
    private $contentService;

    /** @var InputInterface */
    private $input;

    /** @var OutputInterface */
    private $output;

    /** @var QuestionHelper */
    private $questionHelper;

    public function __construct(Repository $repository)
    {
        parent::__construct(null);
        $this->repository = $repository;
    }

    /**
     * {@inheritdoc}
     */
    protected function configure()
    {
        $this
            ->setName('exponential:delete-content-translation')
            ->setAliases($this->getDeprecatedAliases())
            ->addArgument('content-id', InputArgument::REQUIRED, 'Content Object Id')
            ->addArgument(
                'language-code',
                InputArgument::REQUIRED,
                'Language code of the translation to be deleted'
            )
            ->addOption(
                'user',
                'u',
                InputOption::VALUE_OPTIONAL,
                'Ibexa username (with Role containing at least content Policies: read, versionread, edit, remove, versionremove)',
                'admin'
            )
            ->setDescription('Deletes a translation from all versions of a Content item');
    }

    protected function initialize(
        InputInterface $input,
        OutputInterface $output
    ) {
        parent::initialize($input, $output);
        $this->input = $input;
        $this->output = $output;
        $this->questionHelper = $this->getHelper('question');
        $this->contentService = $this->repository->getContentService();

        $this->repository->getPermissionResolver()->setCurrentUserReference(
            $this->repository->getUserService()->loadUserByLogin($input->getOption('user'))
        );
    }

    /**
     * {@inheritdoc}
     */
    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $contentId = (int) ($input->getArgument('content-id'));
        $languageCode = $input->getArgument('language-code');

        if ($contentId === 0) {
            throw new InvalidArgumentException(
                'content-id',
                'Content ID must be an integer'
            );
        }

        $this->output->writeln(
            '<comment>**NOTE**: Make sure to run this command using the same SYMFONY_ENV setting as your Ibexa installation</comment>'
        );

        $versionInfo = $this->contentService->loadVersionInfoById($contentId);
        $contentInfo = $versionInfo->contentInfo;

        // All questions come before the transaction: an open one could keep everybody else from saving
        $newMainLanguageCode = null;
        if ($contentInfo->mainLanguageCode === $languageCode) {
            $newMainLanguageCode = $this->askForNewMainLanguage(
                $contentInfo,
                $languageCode,
                // allow to change Main Translation to only those existing in the last Version
                $versionInfo->languageCodes
            );
        }

        // Confirm operation
        $contentName = "#{$contentInfo->id} ($contentInfo->name)";
        $question = new ConfirmationQuestion(
            "Are you sure you want to delete the {$languageCode} translation from Content item {$contentName}? This operation is permanent. [y/N] ",
            false
        );
        if (!$this->questionHelper->ask($this->input, $this->output, $question)) {
            $this->output->writeln('Aborting. Nothing has been changed.');

            return 0;
        }

        $this->repository->beginTransaction();
        try {
            $contentInfo = $this->loadUnchangedContentInfo($versionInfo);
            if ($newMainLanguageCode !== null) {
                $contentInfo = $this->updateMainLanguage($contentInfo, $newMainLanguageCode);
            }

            // Delete Translation
            $output->writeln(
                "<info>Deleting the {$languageCode} translation of Content item {$contentName}</info>"
            );
            $this->contentService->deleteTranslation($contentInfo, $languageCode);

            $this->repository->commit();
        } catch (Throwable $e) {
            $this->repository->rollback();
            throw $e;
        }

        $output->writeln('<info>Translation deleted</info>');

        return 0;
    }

    /**
     * Ask the user for the new main Language of a Content Object. Changes nothing yet.
     *
     * @param ContentInfo $contentInfo
     * @param string $languageCode language code of the Translation to be deleted
     * @param string[] $lastVersionLanguageCodes all Translations last Version has.
     */
    private function askForNewMainLanguage(
        ContentInfo $contentInfo,
        string $languageCode,
        array $lastVersionLanguageCodes
    ): string {
        $contentName = "#{$contentInfo->id} ($contentInfo->name)";
        $this->output->writeln(
            "<comment>The specified translation '{$languageCode}' is the main translation of Content item {$contentName}. It needs to be changed before removal.</comment>"
        );

        // get main Translation candidates w/o Translation being removed
        $mainTranslationCandidates = array_filter(
            $lastVersionLanguageCodes,
            static function ($versionLanguageCode) use ($languageCode) {
                return $versionLanguageCode !== $languageCode;
            }
        );
        if (empty($mainTranslationCandidates)) {
            throw new InvalidArgumentException(
                'language-code',
                "The last version of Content item {$contentName} has no other translations beside the main one"
            );
        }
        $question = new ChoiceQuestion(
            "Set the Main Translation of the Content {$contentName} to:",
            array_values($mainTranslationCandidates)
        );

        $newMainLanguageCode = $this->questionHelper->ask($this->input, $this->output, $question);
        if (!is_string($newMainLanguageCode)) {
            // without interaction nobody has chosen one
            throw new InvalidArgumentException(
                'language-code',
                "The main translation of Content item {$contentName} cannot be deleted before another one is chosen"
            );
        }

        return $newMainLanguageCode;
    }

    /**
     * Somebody else may have worked on the Content item while the questions were open.
     */
    private function loadUnchangedContentInfo(VersionInfo $askedAbout): ContentInfo
    {
        $versionInfo = $this->contentService->loadVersionInfoById($askedAbout->contentInfo->id);
        $contentInfo = $versionInfo->contentInfo;
        if (
            $contentInfo->mainLanguageCode !== $askedAbout->contentInfo->mainLanguageCode
            || $versionInfo->versionNo !== $askedAbout->versionNo
            || $versionInfo->languageCodes !== $askedAbout->languageCodes
        ) {
            throw new RuntimeException(sprintf(
                'Content item #%d has been changed in the meantime. Nothing has been deleted, please run the command again.',
                $contentInfo->id
            ));
        }

        return $contentInfo;
    }

    private function updateMainLanguage(
        ContentInfo $contentInfo,
        string $newMainLanguageCode
    ): ContentInfo {
        $this->output->writeln(
            "<info>Updating main translation of Content item #{$contentInfo->id} ({$contentInfo->name}) to {$newMainLanguageCode}</info>"
        );

        $contentMetadataUpdateStruct = $this->contentService->newContentMetadataUpdateStruct();
        $contentMetadataUpdateStruct->mainLanguageCode = $newMainLanguageCode;

        return $this->contentService->updateContentMetadata(
            $contentInfo,
            $contentMetadataUpdateStruct
        )->contentInfo;
    }

    public function getDeprecatedAliases(): array
    {
        return ['ibexa:delete-content-translation', 'ezplatform:delete-content-translation'];
    }
}

class_alias(DeleteContentTranslationCommand::class, 'eZ\Bundle\EzPublishCoreBundle\Command\DeleteContentTranslationCommand');
