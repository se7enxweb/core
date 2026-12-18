<?php

use Ibexa\CodeStyle\PhpCsFixer\InternalConfigFactory;

$factory = new InternalConfigFactory();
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
            // Written for Exponential, not by Ibexa: the header_comment rule would rewrite its
            // copyright line to Ibexa AS, so the fixer leaves this one file alone.
            ->notPath('bundle/RepositoryInstaller/Installer/ExponentialOssInstaller.php')
    );
