<?php

// Run by bin/php/ezexec.php: Exponential itself makes rows, a folder and a draft of it
$db = eZDB::instance();
echo 'database: ', $db->databaseName(), "\n";
eZUser::setCurrentlyLoggedInUser(eZUser::fetchByName('admin'), eZUser::fetchByName('admin')->attribute('contentobject_id'));
$section = new eZSection(['name' => 'Probe', 'navigation_part_identifier' => 'ezcontentnavigationpart']);
$section->store();
echo 'section id: ', var_export($section->attribute('id'), true), "\n";
$object = eZContentFunctions::createAndPublishObject([
    'parent_node_id' => 2, 'class_identifier' => 'folder', 'attributes' => ['name' => 'Folder of Exponential'],
]);
echo 'folder: ', is_object($object) ? $object->attribute('id') . ' ' . $object->attribute('name') : var_export($object, true), "\n";
if (is_object($object)) {
    $version = $object->createNewVersion();
    $map = $version->dataMap();
    $map['name']->fromString('A draft of Exponential');
    $map['name']->store();
    $version->setAttribute('status', eZContentObjectVersion::STATUS_DRAFT);
    $version->store();
    $read = eZContentObjectVersion::fetchVersion($version->attribute('version'), $object->attribute('id'));
    echo 'draft: ', $read->attribute('version'), ' status ', $read->attribute('status'), ' ', $read->dataMap()['name']->content(), "\n";
}
