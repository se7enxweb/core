<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Command;

use Ibexa\Contracts\Core\Persistence\User\Handler;
use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\ContentTypeService;
use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentList;
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\Trash\SearchResult;
use Ibexa\Contracts\Core\Repository\Values\ContentType\ContentType;
use Ibexa\Contracts\Core\Repository\Values\ContentType\FieldDefinition;
use Ibexa\Contracts\Core\Repository\Values\Filter\Filter;
use InvalidArgumentException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class ExpireUserPasswordsCommand extends Command implements BackwardCompatibleCommand
{
    protected static $defaultName = 'exponential:user:expire-password|ibexa:user:expire-password|ezplatform:user:expire-password';

    public const REQUIRE_NEW_PASSWORD_VALUE = true;

    public const DEFAULT_BATCH_SIZE = 50;

    public const DEFAULT_PASSWORD_TTL = 90;

    public const USER_FIELDTYPE_IDENTIFIER = 'ezuser';

    public const BEFORE_RUNNING_HINTS = <<<EOT
<error>Before you continue:</error>
- Make sure to back up your database.
- Take installation offline, during the script execution the database should not be modified.
- Run this command without memory limit.
- Run this command in production environment using <info>--env=prod</info>
EOT;

    private Repository $repository;

    private ContentService $contentService;

    private ContentTypeService $contentTypeService;

    private Handler $userHandler;

    public function __construct(
        Repository $repository,
        ContentService $contentService,
        ContentTypeService $contentTypeService,
        Handler $userHandler
    ) {
        $this->repository = $repository;
        $this->contentService = $contentService;
        $this->contentTypeService = $contentTypeService;
        $this->userHandler = $userHandler;

        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setAliases($this->getDeprecatedAliases());
        $beforeRunningHints = self::BEFORE_RUNNING_HINTS;
        $this
            ->setDescription('Expire passwords for selected users.')
            ->addOption(
                'user-id',
                'u',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Expire password for specific User identified by ID'
            )
            ->addOption(
                'user-group-id',
                'ug',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Expire passwords of all users assigned to specific User Group'
            )
            ->addOption(
                'user-content-type-identifier',
                'ct',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Expire passwords of all users based on specific content type'
            )
            ->addOption(
                'force',
                'f',
                InputOption::VALUE_NONE,
                'Perform setting user passwords as expired'
            )
            ->addOption(
                'iteration-count',
                'c',
                InputOption::VALUE_REQUIRED,
                'Number of users to process at once',
                self::DEFAULT_BATCH_SIZE
            )
            ->addOption(
                'password-ttl',
                't',
                InputOption::VALUE_REQUIRED,
                'After how many days passwords expire. Set when content type needs to be updated.',
                self::DEFAULT_PASSWORD_TTL
            )
            ->setHelp(
                <<<EOT
The command <info>%command.name%</info> expires passwords of specific users. 
Use this tool wisely as next time affect users tries to log in, they will be forced to set a new password.
Note: This script can potentially run for a very long time, and in Symfony dev environment it will consume memory exponentially with size of dataset.

{$beforeRunningHints}
EOT
            );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $iterationCount = $input->getOption('iteration-count');
        $userIds = $input->getOption('user-id');
        $userGroupIds = $input->getOption('user-group-id');
        $force = $input->getOption('force');

        if (!empty($userIds) && !empty($userGroupIds)) {
            throw new InvalidArgumentException('You cannot use --user-id and --user-group-id options at once.');
        }

        $userContentTypeIdentifiers = $input->getOption('user-content-type-identifier');

        $this->supplySearchCriteria($output, $userIds, $userGroupIds, $userContentTypeIdentifiers);

        $filter = new Filter();
        // without an order, a user can be on two pages and another one on none
        $filter->withSortClause(new Query\SortClause\ContentId());
        $this->applyCriteria($filter, $userIds, $userGroupIds, $userContentTypeIdentifiers);

        $contentList = $this->repository->sudo(function () use ($filter): ContentList {
            return $this->contentService->find($filter);
        });
        $listedCount = $contentList->getTotalCount();
        $restorableUsers = $this->findRestorableUsers($userIds, $userGroupIds, $userContentTypeIdentifiers);
        $totalCount = $listedCount + count($restorableUsers);

        if ($totalCount === 0) {
            $output->writeln('<info>There are no users matching given criteria</info>');

            return Command::SUCCESS;
        }

        $output->writeln(sprintf(
            '<info>Found %d users matching given criteria</info>',
            $totalCount
        ));

        $progressBar = new ProgressBar($output, $totalCount);
        $progressBar->start();
        $output->write(PHP_EOL);

        $processedUsersCount = 0;
        $processedContentTypes = [];

        // A trial run writes nothing, so it needs no transaction
        if ($force) {
            $this->repository->beginTransaction();
        }
        try {
            do {
                $filter
                    ->withLimit((int) $iterationCount)
                    ->withOffset($processedUsersCount);

                $contentList = $this->repository->sudo(function () use ($filter): ContentList {
                    return $this->contentService->find($filter);
                });

                $this->processContentList(
                    $contentList,
                    $totalCount,
                    $processedContentTypes,
                    $processedUsersCount,
                    $input,
                    $output,
                    $progressBar
                );

                $processedUsersCount += count($contentList->getIterator());
            } while ($processedUsersCount < $listedCount);

            $this->processContentList(
                $restorableUsers,
                $totalCount,
                $processedContentTypes,
                $processedUsersCount,
                $input,
                $output,
                $progressBar
            );
            $processedUsersCount += count($restorableUsers);
        } catch (Throwable $e) {
            if ($force) {
                $this->repository->rollback();
            }
            $output->writeln(
                '<error>Something went wrong. See the exception below, '
                . 'fix the issue and rerun this command</error>'
            );

            throw $e;
        }

        $progressBar->finish();

        $output->writeln(sprintf(
            '<info>Expired passwords of %d users</info>',
            $processedUsersCount
        ));

        if ($force) {
            $this->repository->commit();
        } else {
            $output->writeln(
                '<info>No changes made. If you want to proceed rerun '
                . 'this command with --force flag.</info>'
            );
        }

        return Command::SUCCESS;
    }

    /**
     * @param array<int> $userIds
     * @param array<int> $userGroupIds
     * @param array<string> $userContentTypeIdentifiers
     */
    private function applyCriteria(
        Filter $filter,
        array $userIds,
        array $userGroupIds,
        array $userContentTypeIdentifiers
    ): void {
        $filter->andWithCriterion(
            new Query\Criterion\IsUserBased()
        );

        if (!empty($userIds)) {
            $filter->andWithCriterion(new Query\Criterion\ContentId($userIds));
        }

        if (!empty($userGroupIds)) {
            $filter->andWithCriterion(new Query\Criterion\ParentLocationId($userGroupIds));
        }

        if (!empty($userContentTypeIdentifiers)) {
            $filter->andWithCriterion(new Query\Criterion\ContentTypeIdentifier($userContentTypeIdentifiers));
        }
    }

    /**
     * @param array<int> $userIds
     * @param array<int> $userGroupIds
     * @param array<string> $userContentTypeIdentifiers
     */
    private function supplySearchCriteria(
        OutputInterface $output,
        array $userIds,
        array $userGroupIds,
        array $userContentTypeIdentifiers
    ): void {
        $output->writeln('<info>Criteria used to find users:</info>');

        if (!empty($userIds)) {
            $output->writeln(
                sprintf("<info>\tUser ID: %s</info>", implode(', ', $userIds))
            );
        }

        if (!empty($userGroupIds)) {
            $output->writeln(
                sprintf("<info>\tUser Group ID: %s</info>", implode(', ', $userGroupIds))
            );
        }

        if (!empty($userContentTypeIdentifiers)) {
            $output->writeln(
                sprintf(
                    "<info>\tUser content type Identifier: %s</info>",
                    implode(', ', $userContentTypeIdentifiers)
                )
            );
        }
    }

    /**
     * Finds users whose content is not published, but can be restored: they have to set a new password as well.
     * They have no Location, so they do not belong to a User Group.
     *
     * @param array<int> $userIds
     * @param array<int> $userGroupIds
     * @param array<string> $userContentTypeIdentifiers
     *
     * @return array<int, ContentInfo>
     */
    private function findRestorableUsers(
        array $userIds,
        array $userGroupIds,
        array $userContentTypeIdentifiers
    ): array {
        if (!empty($userGroupIds)) {
            return [];
        }

        $users = [];
        $query = new Query();
        $query->sortClauses = [new Query\SortClause\Location\Path()];
        $query->limit = self::DEFAULT_BATCH_SIZE;
        do {
            $trash = $this->repository->sudo(function () use ($query): SearchResult {
                return $this->repository->getTrashService()->findTrashItems($query);
            });
            foreach ($trash->items as $trashItem) {
                $contentInfo = $trashItem->getContentInfo();
                $contentType = $contentInfo->getContentType();
                if (
                    !$contentInfo->isTrashed()
                    || $contentType->getFieldDefinitionsOfType(self::USER_FIELDTYPE_IDENTIFIER)->isEmpty()
                    || (!empty($userIds) && !in_array($contentInfo->id, array_map('intval', $userIds), true))
                    || (
                        !empty($userContentTypeIdentifiers)
                        && !in_array($contentType->identifier, $userContentTypeIdentifiers, true)
                    )
                ) {
                    continue;
                }

                try {
                    $this->userHandler->load($contentInfo->id);
                } catch (NotFoundException $e) {
                    continue;
                }
                $users[$contentInfo->id] = $contentInfo;
            }
            $query->offset += self::DEFAULT_BATCH_SIZE;
        } while ($query->offset < $trash->totalCount);

        return $users;
    }

    /**
     * @param iterable<Content|ContentInfo> $contentList
     * @param array<string> $processedContentTypes
     */
    private function processContentList(
        iterable $contentList,
        int $totalCount,
        array &$processedContentTypes,
        int $processedUsersCount,
        InputInterface $input,
        OutputInterface $output,
        ProgressBar $progressBar
    ): void {
        $processedUsersFromBatch = 0;
        foreach ($contentList as $content) {
            $contentType = $content->getContentType();

            if (
                $this->doesContentTypeNeedUpdate($contentType, $processedContentTypes)
            ) {
                $this->updateContentType(
                    $contentType,
                    $input,
                    $output
                );

                $processedContentTypes[] = $contentType->identifier;
            }

            $spiUser = $this->userHandler->load($content->id);
            if ($input->getOption('force')) {
                $updatedUser = clone $spiUser;
                $updatedUser->passwordUpdatedAt = 1;
                $this->userHandler->updatePassword($updatedUser);
            }

            $output->writeln(sprintf(
                '<info>Processed user %d/%d: %s</info>',
                $processedUsersCount + $processedUsersFromBatch,
                $totalCount,
                $spiUser->login
            ));

            $progressBar->advance();
            $output->write(PHP_EOL);

            ++$processedUsersFromBatch;
        }
    }

    private function updateContentType(
        ContentType $contentType,
        InputInterface $input,
        OutputInterface $output
    ): void {
        $passwordTTL = (int) $input->getOption('password-ttl');
        $fieldDefinitions = $contentType->getFieldDefinitionsOfType(self::USER_FIELDTYPE_IDENTIFIER);
        $userFieldDefinition = $fieldDefinitions->first();

        $validatorConfiguration = $userFieldDefinition->getValidatorConfiguration();
        $fieldSettings = $userFieldDefinition->getFieldSettings();

        $output->writeln(sprintf(
            '<info>Content type "%s" needs to be updated:</info>',
            $contentType->identifier
        ));

        if (
            $validatorConfiguration['PasswordValueValidator']['requireNewPassword']
            !== self::REQUIRE_NEW_PASSWORD_VALUE
        ) {
            $output->writeln(sprintf(
                "\tPrevent reusing old password: %s -> %s",
                $validatorConfiguration['PasswordValueValidator']['requireNewPassword']
                    ? 'enabled'
                    : 'disabled',
                self::REQUIRE_NEW_PASSWORD_VALUE
                    ? 'enabled'
                    : 'disabled'
            ));
        }

        if ($fieldSettings['PasswordTTL'] !== $passwordTTL) {
            $output->writeln(sprintf(
                "\tDays before password expires: %d -> %d",
                $fieldSettings['PasswordTTL'],
                $passwordTTL
            ));
        }

        if (!$input->getOption('force')) {
            return;
        }

        //  enforce CT to use password expiration feature
        $validatorConfiguration['PasswordValueValidator']['requireNewPassword'] =
            self::REQUIRE_NEW_PASSWORD_VALUE;
        $fieldSettings['PasswordTTL'] = $passwordTTL;

        $this->doUpdateContentType(
            $contentType,
            $fieldSettings,
            $validatorConfiguration,
            $userFieldDefinition
        );
    }

    /**
     * @param array<string, mixed> $fieldSettings
     * @param array<string, mixed> $validatorConfiguration
     */
    private function doUpdateContentType(
        ContentType $contentType,
        array $fieldSettings,
        array $validatorConfiguration,
        FieldDefinition $fieldDefinition
    ): void {
        $this->repository->sudo(
            function () use (
                $contentType,
                $fieldSettings,
                $validatorConfiguration,
                $fieldDefinition
            ): void {
                $contentTypeDraft = $this->contentTypeService->createContentTypeDraft($contentType);
                $fieldDefinitionUpdateStruct = $this->contentTypeService->newFieldDefinitionUpdateStruct();

                $fieldDefinitionUpdateStruct->fieldSettings = $fieldSettings;
                $fieldDefinitionUpdateStruct->validatorConfiguration = $validatorConfiguration;

                $this->contentTypeService->updateFieldDefinition(
                    $contentTypeDraft,
                    $fieldDefinition,
                    $fieldDefinitionUpdateStruct
                );

                $this->contentTypeService->publishContentTypeDraft($contentTypeDraft);
            }
        );
    }

    /**
     * @param array<string> $processedContentTypes
     */
    private function doesContentTypeNeedUpdate(
        ContentType $contentType,
        array $processedContentTypes
    ): bool {
        if (in_array($contentType->identifier, $processedContentTypes, true)) {
            return false;
        }

        $fields = $contentType->getFieldDefinitionsOfType(self::USER_FIELDTYPE_IDENTIFIER);
        $count = $fields->count();

        if ($count !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Expected exactly 1 "%s" field type in "%s" content type, found %d',
                self::USER_FIELDTYPE_IDENTIFIER,
                $contentType->identifier,
                $count
            ));
        }

        $fieldDefinition = $fields->first();

        $validatorConfiguration = $fieldDefinition->getValidatorConfiguration();
        $fieldSettings = $fieldDefinition->getFieldSettings();

        return !$validatorConfiguration['PasswordValueValidator']['requireNewPassword']
            || 0 === $fieldSettings['PasswordTTL'];
    }

    public function getDeprecatedAliases(): array
    {
        return ['ibexa:user:expire-password', 'ezplatform:user:expire-password'];
    }
}
