<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\EventListener;

use Ibexa\Contracts\Core\Repository\Events\Content\CopyContentEvent;
use Ibexa\Contracts\Core\Repository\Events\Content\DeleteContentEvent;
use Ibexa\Contracts\Core\Repository\Events\Content\DeleteTranslationEvent;
use Ibexa\Contracts\Core\Repository\Events\Content\DeleteVersionEvent;
use Ibexa\Contracts\Core\Repository\Events\Content\HideContentEvent;
use Ibexa\Contracts\Core\Repository\Events\Content\PublishVersionEvent;
use Ibexa\Contracts\Core\Repository\Events\Content\RevealContentEvent;
use Ibexa\Contracts\Core\Repository\Events\Content\UpdateContentMetadataEvent;
use Ibexa\Contracts\Core\Repository\Events\ContentType\AssignContentTypeGroupEvent;
use Ibexa\Contracts\Core\Repository\Events\ContentType\CopyContentTypeEvent;
use Ibexa\Contracts\Core\Repository\Events\ContentType\CreateContentTypeGroupEvent;
use Ibexa\Contracts\Core\Repository\Events\ContentType\DeleteContentTypeEvent;
use Ibexa\Contracts\Core\Repository\Events\ContentType\DeleteContentTypeGroupEvent;
use Ibexa\Contracts\Core\Repository\Events\ContentType\PublishContentTypeDraftEvent;
use Ibexa\Contracts\Core\Repository\Events\ContentType\UnassignContentTypeGroupEvent;
use Ibexa\Contracts\Core\Repository\Events\ContentType\UpdateContentTypeGroupEvent;
use Ibexa\Contracts\Core\Repository\Events\Language\CreateLanguageEvent;
use Ibexa\Contracts\Core\Repository\Events\Language\DeleteLanguageEvent;
use Ibexa\Contracts\Core\Repository\Events\Language\DisableLanguageEvent;
use Ibexa\Contracts\Core\Repository\Events\Language\EnableLanguageEvent;
use Ibexa\Contracts\Core\Repository\Events\Language\UpdateLanguageNameEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\CopySubtreeEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\CreateLocationEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\DeleteLocationEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\HideLocationEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\MoveSubtreeEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\SwapLocationEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\UnhideLocationEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\UpdateLocationEvent;
use Ibexa\Contracts\Core\Repository\Events\ObjectState\CreateObjectStateEvent;
use Ibexa\Contracts\Core\Repository\Events\ObjectState\CreateObjectStateGroupEvent;
use Ibexa\Contracts\Core\Repository\Events\ObjectState\DeleteObjectStateEvent;
use Ibexa\Contracts\Core\Repository\Events\ObjectState\DeleteObjectStateGroupEvent;
use Ibexa\Contracts\Core\Repository\Events\ObjectState\SetContentStateEvent;
use Ibexa\Contracts\Core\Repository\Events\ObjectState\SetPriorityOfObjectStateEvent;
use Ibexa\Contracts\Core\Repository\Events\ObjectState\UpdateObjectStateEvent;
use Ibexa\Contracts\Core\Repository\Events\ObjectState\UpdateObjectStateGroupEvent;
use Ibexa\Contracts\Core\Repository\Events\Role\AssignRoleToUserEvent;
use Ibexa\Contracts\Core\Repository\Events\Role\AssignRoleToUserGroupEvent;
use Ibexa\Contracts\Core\Repository\Events\Role\CopyRoleEvent;
use Ibexa\Contracts\Core\Repository\Events\Role\DeletePolicyEvent;
use Ibexa\Contracts\Core\Repository\Events\Role\DeleteRoleEvent;
use Ibexa\Contracts\Core\Repository\Events\Role\PublishRoleDraftEvent;
use Ibexa\Contracts\Core\Repository\Events\Role\RemoveRoleAssignmentEvent;
use Ibexa\Contracts\Core\Repository\Events\Section\AssignSectionEvent;
use Ibexa\Contracts\Core\Repository\Events\Section\AssignSectionToSubtreeEvent;
use Ibexa\Contracts\Core\Repository\Events\Section\CreateSectionEvent;
use Ibexa\Contracts\Core\Repository\Events\Section\DeleteSectionEvent;
use Ibexa\Contracts\Core\Repository\Events\Section\UpdateSectionEvent;
use Ibexa\Contracts\Core\Repository\Events\Trash\DeleteTrashItemEvent;
use Ibexa\Contracts\Core\Repository\Events\Trash\EmptyTrashEvent;
use Ibexa\Contracts\Core\Repository\Events\Trash\RecoverEvent;
use Ibexa\Contracts\Core\Repository\Events\Trash\TrashEvent;
use Ibexa\Contracts\Core\Repository\Events\URL\UpdateUrlEvent;
use Ibexa\Contracts\Core\Repository\Events\URLAlias\CreateGlobalUrlAliasEvent;
use Ibexa\Contracts\Core\Repository\Events\URLAlias\CreateUrlAliasEvent;
use Ibexa\Contracts\Core\Repository\Events\URLAlias\RefreshSystemUrlAliasesForLocationEvent;
use Ibexa\Contracts\Core\Repository\Events\URLAlias\RemoveAliasesEvent;
use Ibexa\Contracts\Core\Repository\Events\URLWildcard\CreateEvent as CreateUrlWildcardEvent;
use Ibexa\Contracts\Core\Repository\Events\URLWildcard\RemoveEvent as RemoveUrlWildcardEvent;
use Ibexa\Contracts\Core\Repository\Events\URLWildcard\UpdateEvent as UpdateUrlWildcardEvent;
use Ibexa\Contracts\Core\Repository\Events\User\AssignUserToUserGroupEvent;
use Ibexa\Contracts\Core\Repository\Events\User\CreateUserEvent;
use Ibexa\Contracts\Core\Repository\Events\User\CreateUserGroupEvent;
use Ibexa\Contracts\Core\Repository\Events\User\DeleteUserEvent;
use Ibexa\Contracts\Core\Repository\Events\User\DeleteUserGroupEvent;
use Ibexa\Contracts\Core\Repository\Events\User\MoveUserGroupEvent;
use Ibexa\Contracts\Core\Repository\Events\User\UnAssignUserFromUserGroupEvent;
use Ibexa\Contracts\Core\Repository\Events\User\UpdateUserEvent;
use Ibexa\Contracts\Core\Repository\Events\User\UpdateUserGroupEvent;
use Ibexa\Contracts\Core\Repository\Events\User\UpdateUserPasswordEvent;
use Ibexa\Core\Persistence\Legacy\SharedDatabase\ChangeNotice;
use Ibexa\Core\Persistence\TransactionState;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Tells an Exponential that shares the database about every change that can show on its pages. Drafts do not count.
 *
 * Within a transaction the notice waits for the outermost commit, see the transaction handlers.
 */
final class ChangeNoticeSubscriber implements EventSubscriberInterface
{
    private const array CHANGES = [
        CopyContentEvent::class,
        DeleteContentEvent::class,
        DeleteTranslationEvent::class,
        DeleteVersionEvent::class,
        HideContentEvent::class,
        PublishVersionEvent::class,
        RevealContentEvent::class,
        UpdateContentMetadataEvent::class,
        AssignContentTypeGroupEvent::class,
        CopyContentTypeEvent::class,
        CreateContentTypeGroupEvent::class,
        DeleteContentTypeEvent::class,
        DeleteContentTypeGroupEvent::class,
        PublishContentTypeDraftEvent::class,
        UnassignContentTypeGroupEvent::class,
        UpdateContentTypeGroupEvent::class,
        CreateLanguageEvent::class,
        DeleteLanguageEvent::class,
        DisableLanguageEvent::class,
        EnableLanguageEvent::class,
        UpdateLanguageNameEvent::class,
        CopySubtreeEvent::class,
        CreateLocationEvent::class,
        DeleteLocationEvent::class,
        HideLocationEvent::class,
        MoveSubtreeEvent::class,
        SwapLocationEvent::class,
        UnhideLocationEvent::class,
        UpdateLocationEvent::class,
        CreateObjectStateEvent::class,
        CreateObjectStateGroupEvent::class,
        DeleteObjectStateEvent::class,
        DeleteObjectStateGroupEvent::class,
        SetContentStateEvent::class,
        SetPriorityOfObjectStateEvent::class,
        UpdateObjectStateEvent::class,
        UpdateObjectStateGroupEvent::class,
        AssignRoleToUserEvent::class,
        AssignRoleToUserGroupEvent::class,
        CopyRoleEvent::class,
        DeletePolicyEvent::class,
        DeleteRoleEvent::class,
        PublishRoleDraftEvent::class,
        RemoveRoleAssignmentEvent::class,
        AssignSectionEvent::class,
        AssignSectionToSubtreeEvent::class,
        CreateSectionEvent::class,
        DeleteSectionEvent::class,
        UpdateSectionEvent::class,
        DeleteTrashItemEvent::class,
        EmptyTrashEvent::class,
        RecoverEvent::class,
        TrashEvent::class,
        UpdateUrlEvent::class,
        CreateGlobalUrlAliasEvent::class,
        CreateUrlAliasEvent::class,
        RefreshSystemUrlAliasesForLocationEvent::class,
        RemoveAliasesEvent::class,
        CreateUrlWildcardEvent::class,
        RemoveUrlWildcardEvent::class,
        UpdateUrlWildcardEvent::class,
        AssignUserToUserGroupEvent::class,
        CreateUserEvent::class,
        CreateUserGroupEvent::class,
        DeleteUserEvent::class,
        DeleteUserGroupEvent::class,
        MoveUserGroupEvent::class,
        UnAssignUserFromUserGroupEvent::class,
        UpdateUserEvent::class,
        UpdateUserGroupEvent::class,
        UpdateUserPasswordEvent::class,
    ];

    /** Before other listeners, one of which may fail. */
    private const int FIRST = 1000;

    /** @var ChangeNotice */
    private $notice;

    /** @var TransactionState */
    private $transaction;

    public function __construct(
        ChangeNotice $notice,
        TransactionState $transaction
    ) {
        $this->notice = $notice;
        $this->transaction = $transaction;
    }

    public static function getSubscribedEvents(): array
    {
        return array_fill_keys(self::CHANGES, ['onChange', self::FIRST]) + [
            // What could not be written, and what waited for a transaction that was not ended by the repository
            KernelEvents::TERMINATE => 'onEnd',
            ConsoleEvents::TERMINATE => 'onEnd',
            'Symfony\Component\Messenger\Event\WorkerMessageHandledEvent' => 'onEnd',
            'Symfony\Component\Messenger\Event\WorkerMessageFailedEvent' => 'onEnd',
        ];
    }

    public function onChange(): void
    {
        $this->notice->plan();
        $this->onEnd();
    }

    public function onEnd(): void
    {
        if (!$this->transaction->isTransactionActive()) {
            $this->notice->send();
        }
    }
}
