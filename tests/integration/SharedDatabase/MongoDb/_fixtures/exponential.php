<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

/*
 * Runs in the directory of an Exponential installation, with its kernel. Reads a list of operations from the standard
 * input, [[name, arguments], ...], and prints the list of their results as JSON after the word RESULT.
 *
 * "step" is a step of Exponential's own migrations: https://github.com/se7enxweb/exponential, kernel/classes/migration
 */

require_once 'autoload.php';

/** Signs in like the login page, without the session of one */
final class SharedDatabaseTestUser extends eZUser
{
    public static function signIn(
        string $login,
        string $password
    ): ?int {
        $user = self::_loginUser($login, $password, eZUser::AUTHENTICATE_LOGIN);

        return is_object($user) ? (int)$user->attribute('contentobject_id') : null;
    }
}

$script = eZScript::instance([
    'description' => 'The Exponential side of the tests of a shared database',
    'use-session' => false,
    'use-modules' => true,
    'use-extensions' => true,
]);
$script->startup();
$script->initialize();
// The sites of the installation are each below a part of the tree. The addresses here are those of the whole tree.
eZINI::instance()->setVariable('SiteAccessSettings', 'PathPrefix', '');

$useUser = static function (string $login): eZUser {
    $user = eZUser::fetchByName($login);
    if (!$user instanceof eZUser) {
        throw new RuntimeException("Exponential knows no user \"$login\"");
    }
    eZUser::setCurrentlyLoggedInUser($user, $user->attribute('contentobject_id'));

    return $user;
};

$fetchObject = static function (int $id): eZContentObject {
    eZContentObject::clearCache();
    $object = eZContentObject::fetch($id);
    if (!$object instanceof eZContentObject) {
        throw new RuntimeException("Exponential finds no object $id");
    }

    return $object;
};

$describeNode = static fn (eZContentObjectTreeNode $node): array => [
    'id' => (int)$node->attribute('node_id'),
    'parent' => (int)$node->attribute('parent_node_id'),
    'path' => $node->attribute('path_string'),
    'depth' => (int)$node->attribute('depth'),
    'priority' => (int)$node->attribute('priority'),
    'hidden' => (bool)$node->attribute('is_hidden'),
    'invisible' => (bool)$node->attribute('is_invisible'),
    'main' => (int)$node->attribute('main_node_id') === (int)$node->attribute('node_id'),
    'url' => $node->attribute('url_alias'),
];

$operations = [
    'configuration' => static fn (): array => [
        'var_dir' => eZSys::varDirectory(),
        'storage_dir' => eZINI::instance()->variable('FileSettings', 'StorageDir'),
        'users_node' => (int)eZINI::instance('content.ini')->variable('NodeSettings', 'UserRootNode'),
        'data_types' => array_values(eZDataType::allowedTypes()),
        'engine' => eZDB::instance()->databaseName(),
        'transactions' => eZDB::instance()->transactionSupport(),
    ],

    'step' => static function (string $class, array $step): array {
        $type = new $class();
        foreach ($type->schema()['keys'] as $key => $description) {
            if (isset($description['default']) && in_array($step['mode'], $description['modes'] ?? [$step['mode']], true)) {
                $step += [$key => $description['default']];
            }
        }
        $errors = $type->validate($step);
        if ($errors) {
            throw new RuntimeException(implode('; ', $errors));
        }

        return $type->apply($step, null)['values'];
    },

    // The platform makes a content type, and Exponential keeps the identifiers of the fields in a file
    'clear_class_identifiers' => static function (): void {
        eZCache::clearByID(['classid']);
    },

    'draft' => static function (int $id, string $language, array $fields) use ($fetchObject): int {
        $object = $fetchObject($id);
        $version = $object->createNewVersion(false, true, $language);
        foreach ($version->contentObjectAttributes($language) as $attribute) {
            $identifier = $attribute->attribute('contentclass_attribute_identifier');
            if (isset($fields[$identifier])) {
                $attribute->fromString($fields[$identifier]);
                $attribute->store();
            }
        }

        // Like the page to edit content does when a draft is stored
        $number = (int)$version->attribute('version');
        $object->setName($object->contentClass()->contentObjectName($object, $number, $language), $number, $language);

        return $number;
    },

    'assign_state' => static function (int $id, int $stateId): void {
        eZContentOperationCollection::updateObjectState($id, [$stateId]);
    },

    'read' => static function (int $id) use ($fetchObject, $describeNode): array {
        $object = $fetchObject($id);
        $versions = [];
        foreach ($object->versions() as $version) {
            $fields = [];
            foreach ($version->translationList(false, false) as $language) {
                $language = is_array($language) ? $language['language_code'] : $language;
                foreach ($version->contentObjectAttributes($language) as $attribute) {
                    $fields[$language][$attribute->attribute('contentclass_attribute_identifier')] = $attribute->toString();
                }
            }
            $versions[(int)$version->attribute('version')] = [
                'status' => (int)$version->attribute('status'),
                'initial_language' => $version->initialLanguageCode(),
                'fields' => $fields,
            ];
        }
        ksort($versions);
        $parameters = ['AllRelations' => true, 'AsObject' => true, 'IgnoreVisibility' => true];
        $getId = static fn (eZContentObject $related): int => (int)$related->attribute('id');
        $states = [];
        foreach ($object->stateIDArray(true) as $stateId) {
            $state = eZContentObjectState::fetchById($stateId);
            $states[$state->attribute('group')->attribute('identifier')] = $state->attribute('identifier');
        }
        ksort($states);

        return [
            'name' => $object->attribute('name'),
            'names' => $object->names(),
            'remote_id' => $object->attribute('remote_id'),
            'class' => $object->attribute('class_identifier'),
            'section' => (int)$object->attribute('section_id'),
            'status' => (int)$object->attribute('status'),
            'current_version' => (int)$object->attribute('current_version'),
            'main_language' => $object->initialLanguageCode(),
            'versions' => $versions,
            'nodes' => array_map($describeNode, array_values($object->assignedNodes())),
            'relations' => array_map($getId, array_values($object->relatedObjects(false, false, 0, false, $parameters))),
            'reverse_relations' => array_map($getId, array_values($object->reverseRelatedObjectList(false, 0, false, $parameters))),
            'states' => $states,
        ];
    },

    'read_node' => static function (int $id) use ($describeNode): ?array {
        $node = eZContentObjectTreeNode::fetch($id);

        return $node instanceof eZContentObjectTreeNode ? $describeNode($node) : null;
    },

    'read_file' => static function (int $id, string $language, string $field) use ($fetchObject): array {
        $map = $fetchObject($id)->fetchDataMap(false, $language);
        $content = $map[$field]->content();
        if ($content instanceof eZBinaryFile) {
            return [
                'name' => $content->attribute('original_filename'),
                'type' => $content->attribute('mime_type'),
                'size' => (int)$content->attribute('filesize'),
                'sha1' => sha1_file($content->attribute('filepath')),
            ];
        }
        $original = $content->attribute('original');

        return [
            'name' => $content->attribute('original_filename'),
            'text' => $content->attribute('alternative_text'),
            'width' => (int)$original['width'],
            'height' => (int)$original['height'],
            'sha1' => sha1_file($original['url']),
        ];
    },

    'trash' => static function (): array {
        $ids = [];
        foreach (eZContentObjectTrashNode::trashList() as $node) {
            $ids[] = (int)$node->attribute('contentobject_id');
        }
        sort($ids);

        return $ids;
    },

    'translate_url' => static function (string $url): string {
        // The cache of the wildcards is a file, which another program cannot renew
        eZURLWildcard::expireCache();
        $address = $url;
        // The new address where it redirects, and true where the address was changed in place
        $result = eZURLAliasML::translate($address) ?: eZURLWildcard::translate($address);

        return is_string($result) ? $result : $address;
    },

    'sign_in' => static fn (string $login, string $password): ?int => SharedDatabaseTestUser::signIn($login, $password),

    'can' => static function (string $login, string $function, int $id) use ($useUser, $fetchObject): bool {
        eZUser::cleanupCache();
        eZRole::expireCache();
        $useUser($login);
        try {
            return (int)$fetchObject($id)->checkAccess($function) === 1;
        } finally {
            $useUser('admin');
        }
    },

    // The two steps of exp:language:extra. They have to be 6 minutes apart; the first is dated back instead of waiting.
    'enable_extra_languages' => static function (): string {
        expExtraLanguageSwitch::enable();
        expExtraLanguageState::setValue(
            expExtraLanguageSwitch::PENDING_SINCE,
            (string)(expExtraLanguageState::databaseTime() - expExtraLanguageSwitch::WAIT - 1)
        );

        return expExtraLanguageSwitch::enable(false, true);
    },

    'add_extra_language' => static function (string $locale): int {
        $language = eZContentLanguage::addLanguage($locale, null, true);
        if (!is_object($language)) {
            throw new RuntimeException(eZContentLanguage::addLanguageError());
        }

        return (int)$language->attribute('id');
    },
];

$results = [];
try {
    $useUser('admin');
    foreach (json_decode((string)stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR) as [$name, $arguments]) {
        $results[] = $operations[$name](...$arguments);
    }
} catch (Throwable $e) {
    // Exponential itself shows a general message only
    fwrite(STDERR, (string)$e);
    $script->shutdown(1);
}
// Exponential writes to the standard output itself when it is asked to debug
echo "\nRESULT", json_encode($results, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
$script->shutdown(0);
