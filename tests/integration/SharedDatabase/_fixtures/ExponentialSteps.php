<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

chdir($argv[1]);
$input = json_decode((string)stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
require_once $argv[1] . '/autoload.php';

final class ExponentialSteps
{
    private const int FOLDER = 1;

    /** @param list<string> $codes */
    public function addLanguages(array $codes): array
    {
        $ids = [];
        foreach ($codes as $code) {
            $language = eZContentLanguage::addLanguage($code, $code);
            $ids[$code] = $language ? (int)$language->attribute('id') : eZContentLanguage::addLanguageError();
        }

        return $ids;
    }

    /** @param array<string, string> $names in the order in which they are written; the first is the main language */
    public function create(
        int $parentNodeId,
        array $names
    ): int {
        $main = (string)array_key_first($names);
        $object = eZContentClass::fetch(self::FOLDER)->instantiateIn($main, 14, 1);
        $id = (int)$object->attribute('id');
        eZNodeAssignment::create(['contentobject_id' => $id, 'contentobject_version' => 1, 'parent_node' => $parentNodeId, 'is_main' => 1])->store();
        $this->write($object->version(1), $names[$main]);
        $this->publish($id, 1);
        foreach (array_slice($names, 1) as $code => $name) {
            $this->edit($id, $code, $name);
        }

        return $id;
    }

    /** @return int the version */
    public function draft(
        int $id,
        string $code,
        string $name,
        ?bool $showsChildren = null
    ): int {
        $object = $this->object($id);
        $from = in_array($code, $object->availableLanguages(), true) ? $code : $object->initialLanguageCode();
        $version = $object->createNewVersionIn($code, $from);
        $this->write($version, $name, $showsChildren);

        return (int)$version->attribute('version');
    }

    public function edit(
        int $id,
        string $code,
        string $name,
        ?bool $showsChildren = null
    ): int {
        $version = $this->draft($id, $code, $name, $showsChildren);
        $this->publish($id, $version);

        return $version;
    }

    public function publish(
        int $id,
        int $version
    ): void {
        $this->newRequest();
        $result = eZOperationHandler::execute('content', 'publish', ['object_id' => $id, 'version' => $version]);
        $this->newRequest();
        $object = $this->object($id);
        if ((int)$object->attribute('current_version') !== $version) {
            throw new RuntimeException("Version $version of $id was not published: " . json_encode($result));
        }
    }

    /** @return array<string, array<string, string>> name, field and address by language */
    public function read(int $id): array
    {
        $object = $this->object($id);
        $node = $object->mainNode();
        $out = [];
        foreach ($object->availableLanguages() as $code) {
            $map = $object->fetchDataMap(false, $code);
            $this->site([$code]);
            $own = eZContentObjectTreeNode::fetch($node->attribute('node_id'), $code, true);
            $out[$code] = [
                'code' => $code,
                'name' => $object->name(false, $code),
                'field' => $map['name']->attribute('data_text'),
                'shows_children' => (int)$map['show_children']->attribute('data_int') === 1,
                'path' => $own ? $own->pathWithNames() : '',
            ];
        }
        $this->site();
        ksort($out);

        return $out;
    }

    public function site(array $codes = []): void
    {
        eZContentLanguage::setPrioritizedLanguages($codes ?: ['eng-US', 'ger-DE', 'ita-IT']);
        unset($GLOBALS['eZContentObjectDefaultLanguage']);
        $this->newRequest();
    }

    private function object(int $id): eZContentObject
    {
        $this->newRequest();

        return eZContentObject::fetch($id);
    }

    private function write(
        eZContentObjectVersion $version,
        string $name,
        ?bool $showsChildren = null
    ): void {
        foreach ($version->contentObjectAttributes() as $attribute) {
            if ($attribute->attribute('contentclass_attribute_identifier') === 'name') {
                $attribute->setAttribute('data_text', $name);
                $attribute->store();
            } elseif ($showsChildren !== null && $attribute->attribute('contentclass_attribute_identifier') === 'show_children') {
                $attribute->setAttribute('data_int', (int)$showsChildren);
                $attribute->store();
            }
        }
    }

    private function newRequest(): void
    {
        eZContentObject::clearCache();
        eZURLAliasML::$PathByActionListCache = [];
        foreach (['eZContentObjectVersionCache', 'eZContentObjectContentObjectCache', 'eZContentObjectDataMapCache'] as $name) {
            unset($GLOBALS[$name]);
        }
    }
}

// The kernel would replace the message by a general one
try {
    $GLOBALS['eZCurrentAccess'] = ['name' => 'test', 'type' => 1];
    $class = ['sqlite' => 'eZSQLite3DB', 'mysql' => 'eZMySQLiDB', 'postgresql' => 'eZPostgreSQLDB'][$input['engine']];
    $db = new $class($input['connection'] + [
        'server' => '', 'port' => '', 'user' => '', 'password' => '', 'use_slave_server' => false, 'slave_server' => '', 'slave_port' => '',
        'slave_user' => '', 'slave_password' => '', 'slave_database' => '', 'socket' => false, 'charset' => 'utf-8',
        'is_internal_charset' => true, 'builtin_encoding' => false, 'connect_retries' => 0, 'use_persistent_connection' => 'disabled',
        'show_errors' => true,
    ]);
    $db->setErrorHandling(eZDB::ERROR_HANDLING_EXCEPTIONS);
    eZDB::setInstance($db);
    eZModule::setGlobalPathList(['kernel']);
    eZContentLanguage::expireCache();
    eZUser::setCurrentlyLoggedInUser(eZUser::fetch(14), 14, eZUser::NO_SESSION_REGENERATE);
    $steps = new ExponentialSteps();
    $answers = [];
    foreach ($input['steps'] as $step) {
        $steps->site();
        $answers[] = $steps->{array_shift($step)}(...$step);
    }
    eZContentLanguage::expireCache();
    echo "\n=====\n", json_encode($answers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e . "\n");
    exit(1);
}
