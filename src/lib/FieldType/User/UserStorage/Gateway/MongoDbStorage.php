<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\FieldType\User\UserStorage\Gateway;

use Ibexa\Contracts\Core\Persistence\Content\Field;
use Ibexa\Contracts\Core\Persistence\Content\VersionInfo;
use Ibexa\Core\Base\Exceptions\ForbiddenException;
use Ibexa\Core\FieldType\User\UserStorage\Gateway;
use Ibexa\Core\Persistence\Legacy\Bookmark\Gateway\DoctrineDatabase as BookmarkGateway;
use Ibexa\Core\Persistence\Legacy\Content\Gateway as ContentGateway;
use Ibexa\Core\Persistence\Legacy\Content\Language\Gateway as LanguageGateway;
use Ibexa\Core\Persistence\Legacy\MongoDb\Storage;

/**
 * @internal
 */
final class MongoDbStorage extends Gateway
{
    private const string USERS = DoctrineStorage::USER_TABLE;
    private const string SETTINGS = DoctrineStorage::USER_SETTING_TABLE;

    private const array DEFAULTS = [
        'hasStoredLogin' => false,
        'contentId' => null,
        'login' => null,
        'email' => null,
        'passwordHash' => null,
        'passwordHashType' => null,
        'passwordUpdatedAt' => null,
        'enabled' => false,
        'maxLogin' => null,
    ];

    public function __construct(private readonly Storage $storage) {}

    /**
     * @return array<string, mixed>
     */
    public function getFieldData(
        $fieldId,
        $userId = null
    ): array {
        // A field never moves to other content, so its ID can be read before the rest
        $userId = (int)($userId ?: $this->findContentId((int)$fieldId));
        // An old password must not come with the new word on whether the account is enabled
        [$user, $settings] = $this->storage->readAtOnce(fn (): array => [
            $this->storage->findOne(self::USERS, ['contentobject_id' => $userId]),
            $this->storage->findOne(self::SETTINGS, ['user_id' => $userId]),
        ]);
        if ($user === null) {
            return self::DEFAULTS;
        }

        $data = [
            'hasStoredLogin' => true,
            'contentId' => $user['contentobject_id'],
            'login' => (string)$user['login'],
            'email' => (string)$user['email'],
            'passwordHash' => (string)$user['password_hash'],
            'passwordHashType' => (string)$user['password_hash_type'],
            'passwordUpdatedAt' => $user['password_updated_at'] ?: null,
        ];
        if ($settings !== null) {
            $data['enabled'] = $settings['is_enabled'] === 1;
            $data['maxLogin'] = (int)$settings['max_login'];
        }

        return array_merge(self::DEFAULTS, $data);
    }

    public function storeFieldData(
        VersionInfo $versionInfo,
        Field $field
    ): bool {
        $data = $field->value->externalData;
        if ($data === null) {
            // A field without data, as in another translation, changes nothing
            return false;
        }

        // The reads and the changes are part of the transaction that stores the content
        $userId = $versionInfo->contentInfo->id;
        $stored = $this->storage->findOne(self::USERS, ['contentobject_id' => $userId]);
        if ($stored === null || $stored['login'] !== $data['login']) {
            $this->refuseLoginOfAnotherUser((string)$data['login'], $userId);
        }
        $user = [
            'login' => $data['login'],
            'email' => $data['email'],
            'password_hash' => $data['passwordHash'],
            'password_hash_type' => $data['passwordHashType'],
            'password_updated_at' => $data['passwordUpdatedAt'],
        ];
        $settings = ['is_enabled' => (int)$data['enabled'], 'max_login' => (int)$data['maxLogin']];
        if ($stored === null) {
            $this->storage->insert(self::USERS, ['contentobject_id' => $userId] + $user);
            $this->storage->insert(self::SETTINGS, ['user_id' => $userId] + $settings);
        } else {
            $this->storage->update(self::USERS, ['contentobject_id' => $userId], $user);
            $this->storage->update(self::SETTINGS, ['user_id' => $userId], $settings);
        }

        return true;
    }

    public function deleteFieldData(
        VersionInfo $versionInfo,
        array $fieldIds
    ): bool {
        // The user stays as long as one of the fields has another version or translation
        $rows = $this->storage->findColumn(
            ContentGateway::CONTENT_FIELD_TABLE,
            'id',
            ['id' => ['in' => array_values($fieldIds)]]
        );
        if (count($rows) !== count(array_unique($rows))) {
            return false;
        }

        $userId = $versionInfo->contentInfo->id;
        $this->storage->delete(self::SETTINGS, ['user_id' => $userId]);
        // A foreign key does this in SQL
        $this->storage->delete(BookmarkGateway::TABLE_BOOKMARKS, ['user_id' => $userId]);
        $this->storage->delete(self::USERS, ['contentobject_id' => $userId]);

        return true;
    }

    public function countUsersWithUnsupportedHashType(array $supportedHashTypes): int
    {
        return $this->storage->count(
            self::USERS,
            ['password_hash_type' => ['notIn' => array_values($supportedHashTypes)]]
        );
    }

    private function findContentId(int $fieldId): int
    {
        $row = $this->storage->findOne(ContentGateway::CONTENT_FIELD_TABLE, ['id' => $fieldId]);

        return $row['contentobject_id'] ?? 0;
    }

    /**
     * The unique index for logins tells upper from lower case, and an older database of Exponential may not have it.
     *
     * Two transactions that store the same new login would not see each other. So each of them first writes to the
     * languages, which every database has and hardly anybody changes, and the database refuses the second one.
     */
    private function refuseLoginOfAnotherUser(
        string $login,
        int $userId
    ): void {
        if (getenv('READS_ONE_BY_ONE') === false) {
            $this->storage->lock(LanguageGateway::CONTENT_LANGUAGE_TABLE, [], 'id');
        }
        $filter = ['login' => ['sameText' => $login], 'contentobject_id' => ['not' => $userId]];
        if ($this->storage->findOne(self::USERS, $filter) !== null) {
            throw new ForbiddenException('User "%login%" already exists', ['%login%' => $login]);
        }
    }
}
