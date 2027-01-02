<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

// The part of Exponential, through its bin/php/ezexec.php. STEP: make, check or rename. Ends at the first failure.
const HIGHEST = '4611686018427387904';

$file = getenv('RESULTS') . '/state.json';
$state = is_file($file) ? json_decode(file_get_contents($file), true) : [];
$checks = 0;
$db = eZDB::instance();
$db->setErrorHandling(eZDB::ERROR_HANDLING_EXCEPTIONS);
$admin = eZUser::fetchByName('admin');
eZUser::setCurrentlyLoggedInUser($admin, $admin->attribute('contentobject_id'), eZUser::NO_SESSION_REGENERATE);

$check = static function ($isTrue, $what) use (&$checks) {
    if (!$isTrue) {
        throw new RuntimeException("Not true: $what");
    }
    echo "ok     $what\n";
    ++$checks;
};
$languages = static function () {
    eZContentLanguage::expireCache();
    $ids = [];
    foreach (eZContentLanguage::fetchList(true) as $language) {
        $ids[$language->attribute('locale')] = (string)$language->attribute('id');
    }

    return $ids;
};
$load = static function ($id) {
    eZContentObject::clearCache();

    return eZContentObject::fetch($id);
};
$name = static function ($id, $language) use ($load) {
    $fields = $load($id)->fetchDataMap(false, $language);

    return $fields ? $fields['name']->attribute('data_text') : null;
};
$publish = static function ($version, $text) use ($load) {
    foreach ($version->contentObjectAttributes() as $field) {
        if ($field->attribute('contentclass_attribute_identifier') === 'name') {
            $field->setAttribute('data_text', $text);
            $field->store();
        }
    }
    $id = (int)$version->attribute('contentobject_id');
    $number = (int)$version->attribute('version');
    eZOperationHandler::execute('content', 'publish', ['object_id' => $id, 'version' => $number]);
    if ((int)$load($id)->attribute('current_version') !== $number) {
        throw new RuntimeException("Version $number of content $id was not published");
    }
};
// Visitors may not read new content directly below the content root: it goes into the first folder they may read there
$section = static function () use ($admin) {
    $visitor = eZUser::fetch(eZUser::anonymousId());
    eZUser::setCurrentlyLoggedInUser($visitor, $visitor->attribute('contentobject_id'), eZUser::NO_SESSION_REGENERATE);
    $nodes = [];
    foreach (eZContentObjectTreeNode::subTreeByNodeID(['Depth' => 1, 'DepthOperator' => 'eq'], 2) ?: [] as $node) {
        if ($node->canRead() && $node->object()->contentClass()->attribute('is_container')) {
            $nodes[(int)$node->attribute('node_id')] = $node;
        }
    }
    eZUser::setCurrentlyLoggedInUser($admin, $admin->attribute('contentobject_id'), eZUser::NO_SESSION_REGENERATE);
    if (!$nodes) {
        throw new RuntimeException('Visitors may read no folder below the content root');
    }
    ksort($nodes);

    return reset($nodes);
};
$create = static function ($language, $text, $parent) use ($publish) {
    $object = eZContentClass::fetchByIdentifier('folder')->instantiateIn($language, 14, 1);
    eZNodeAssignment::create([
        'contentobject_id' => $object->attribute('id'), 'contentobject_version' => 1, 'parent_node' => $parent, 'is_main' => 1,
    ])->store();
    $publish($object->version(1), $text);

    return (int)$object->attribute('id');
};
// The draft of a content type and its fields, as the form of Exponential makes it; a copy gets ids of its own
$draft = static function ($type, $isCopy) {
    $original = $type;
    $fields = $type->fetchAttributes();
    $groups = eZContentClassClassGroup::fetchGroupList($type->attribute('id'), eZContentClass::VERSION_STATUS_DEFINED);
    if ($isCopy) {
        $type = clone $type;
        $type->initializeCopy($original);
    }
    $status = $isCopy ? eZContentClass::VERSION_STATUS_MODIFIED : eZContentClass::VERSION_STATUS_TEMPORARY;
    $type->setAttribute('version', $status);
    $type->store();
    foreach ($groups as $group) {
        eZContentClassClassGroup::create($type->attribute('id'), $status, $group->attribute('group_id'), $group->attribute('group_name'))->store();
    }
    $copied = [];
    foreach ($fields as $index => $field) {
        $new = $field;
        if ($isCopy) {
            $fields[$index] = $new = clone $field;
            $field->dataType()->cloneClassAttribute($field, $new);
            $new->setAttribute('contentclass_id', $type->attribute('id'));
        }
        $new->setAttribute('version', $status);
        $new->store();
        $copied[(int)$field->attribute('id')] = (int)$new->attribute('id');
    }
    if ($isCopy) {
        $type->copyUndefinedColumns($original, $copied);
    }

    return [$type, $fields];
};
$stored = static function ($identifier) {
    unset($GLOBALS['eZContentClassObjectCache']);
    $type = eZContentClass::fetchByIdentifier($identifier);

    return $type ? array_map(static fn ($field) => $field->attribute('identifier'), $type->fetchAttributes()) : null;
};

try {
    $ids = $languages();
    eZContentLanguage::setPrioritizedLanguages(array_unique(array_merge(['eng-GB'], array_keys($ids))));
    switch (getenv('STEP')) {
        case 'make':
            $installed = array_keys($ids);
            $parent = $section();
            $address = $parent->urlAlias();
            $parent = (int)$parent->attribute('node_id');
            echo "The content goes below location $parent, \"$address\"; languages: ", implode(', ', $installed), "\n";
            $check((int)eZURLAliasML::fetchNodeIDByPath($address) === $parent, 'its address leads to it');
            $state['content'] = $create('eng-GB', 'Von Exponential, Größe Å', $parent);
            $state['location'] = (int)$load($state['content'])->attribute('main_node_id');
            $check($name($state['content'], 'eng-GB') === 'Von Exponential, Größe Å', 'content made and read');

            foreach (eZLocale::localeList(false, false) as $code) {
                if (count($ids) === 62) {
                    break;
                }
                if (!isset($ids[$code]) && eZContentLanguage::addLanguage($code)) {
                    $ids = $languages();
                }
            }
            $state['language'] = array_search(HIGHEST, $ids, true);
            $check(count($ids) === 62 && $state['language'] !== false, '62 languages, the one with the highest id is ' . $state['language']);

            // All installed languages: the addresses of the demo are in eng-US first, a list without it does not find them
            eZContentLanguage::setPrioritizedLanguages(array_unique(array_merge(['eng-GB', $state['language']], $installed)));
            $check((int)eZURLAliasML::fetchNodeIDByPath($address) === $parent, 'the address leads to it with that language in the list, too');
            eZContentLanguage::setPrioritizedLanguages(['eng-GB', $state['language']]);
            $state['high'] = $create($state['language'], 'Hoechste Sprache eins', $parent);
            $check($name($state['high'], $state['language']) === 'Hoechste Sprache eins', 'content made and read in it');
            $publish($load($state['high'])->createNewVersionIn('eng-GB', $state['language']), 'Highest language one');
            $check(
                $name($state['high'], 'eng-GB') === 'Highest language one' && $name($state['high'], $state['language']) === 'Hoechste Sprache eins',
                'translated, both texts are read'
            );
            break;
        case 'check':
            $high = $state['language'];
            $check($name($state['content'], 'eng-GB') === 'Edited by the platform', 'reads the edit of the platform');
            $check(
                $name($state['high'], $high) === 'Hoechste Sprache zwei' && $name($state['high'], 'eng-GB') === 'Highest language one',
                'reads the edit in the highest language, the other text is as before'
            );
            $check($name($state['platform'], $high) === 'Von der Plattform', 'reads the content of the platform in it');
            $check((string)$load($state['platform'])->attribute('initial_language_id') === HIGHEST, 'that is its first language');

            $check(
                $load($state['high'])->removeTranslation($ids['eng-GB']) && $name($state['high'], $high) === 'Hoechste Sprache zwei',
                'removes the English translation, the other one stays'
            );
            $attribute = eZContentClassAttribute::fetch($state['field']);
            $check($attribute->name($high) === 'Auswahl' && $attribute->name('eng-GB') === 'Choice', 'reads the names of a field of the platform');

            [$type, $fields] = $draft(eZContentClass::fetchByIdentifier('highest_language'), false);
            $type->storeVersioned($fields, eZContentClass::VERSION_STATUS_DEFINED);
            $check($stored('highest_language') === ['title', 'choice'], 'stores the content type of the platform');
            [$type, $fields] = $draft(eZContentClass::fetchByIdentifier('highest_language'), true);
            $state['copy'] = $type->attribute('identifier');
            $type->storeVersioned($fields, eZContentClass::VERSION_STATUS_DEFINED);
            $check(
                $stored($state['copy']) === ['title', 'choice'] && $stored('highest_language') === ['title', 'choice'],
                'copies it, both have their fields'
            );
            $publish($load($state['content'])->createNewVersionIn('eng-GB', 'eng-GB'), 'Written by both');
            $check($name($state['content'], 'eng-GB') === 'Written by both', 'edits the content again');
            break;
        case 'rename':
            $publish($load($state['content'])->createNewVersionIn('eng-GB', 'eng-GB'), 'Renamed by Exponential');
            $check($name($state['content'], 'eng-GB') === 'Renamed by Exponential', 'edits the content');
            break;
        default:
            throw new RuntimeException('No such step');
    }
    file_put_contents($file, json_encode($state));
    echo "CHECKS $checks\n";
} catch (Throwable $e) {
    // Exponential itself shows a general message only
    echo $e, "\n";
}
