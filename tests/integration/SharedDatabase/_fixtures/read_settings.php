<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
/**
 * Prints the settings of an installation as Exponential's own classes read them.
 *
 * Run in the root directory of the installation; the argument is a JSON with the names of the siteaccesses.
 */
error_reporting(0);
// The class Exponential's options extend is in a Composer package, which reading settings does not need otherwise
class_alias(get_class(new class() {
    /** @var array<string, mixed> */
    protected $properties = [];

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(array $options = [])
    {
        foreach ($options as $name => $value) {
            $this->__set($name, $value);
        }
    }

    /**
     * @return mixed
     */
    public function __get(string $name)
    {
        return $this->properties[$name] ?? null;
    }

    /**
     * @param mixed $value
     */
    public function __set(
        $name,
        $value
    ) {
        $this->properties[$name] = $value;
    }
}), 'ezcBaseOptions');

require getcwd() . '/autoload.php';

// Called when a siteaccess is loaded, defined by the kernel's entry scripts
function eZUpdateDebugSettings(): void {}

eZINI::setIsCacheEnabled(false);
$result = [];
foreach (json_decode($argv[1], true) as $siteAccess) {
    eZExtension::clearCaches();
    if ($siteAccess === '') {
        eZINI::resetAllInstances();
        eZExtension::activateExtensions('default');
    } else {
        eZSiteAccess::load(['name' => $siteAccess, 'type' => eZSiteAccess::TYPE_STATIC]);
    }
    foreach (['site.ini', 'content.ini', 'file.ini', 'image.ini'] as $file) {
        $result[$siteAccess][$file] = eZINI::instance($file)->BlockValues;
    }
}
fwrite(STDOUT, "\nRESULT" . json_encode($result, JSON_PARTIAL_OUTPUT_ON_ERROR));
