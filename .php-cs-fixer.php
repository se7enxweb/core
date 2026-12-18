<?php

use Ibexa\CodeStyle\PhpCsFixer\InternalConfigFactory;

$factory = new InternalConfigFactory();
// Published as se7enxweb/*: the rule set is not guessed from an ibexa/ package name, so name it.
$factory->withRuleSet(new Ibexa\CodeStyle\PhpCsFixer\Sets\Ibexa60RuleSet());
$factory->withRules([
    'declare_strict_types' => false,
]);

return $factory->buildConfig()
    ->setFinder(
        PhpCsFixer\Finder::create()
            ->in([
                __DIR__ . '/src',
                __DIR__ . '/tests',
            ])
            ->files()->name('*.php')
    );
