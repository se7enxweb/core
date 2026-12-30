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
            // The Exponential installers carry their own copyright header, which the
            // header_comment rule of the shared code style would replace with the upstream one.
            ->notPath([
                'bundle/RepositoryInstaller/Installer/ExponentialMediaInstaller.php',
                'bundle/RepositoryInstaller/Installer/ExponentialMediaInstallerTest.php',
                'bundle/RepositoryInstaller/Installer/ExponentialOssInstaller.php',
            ])
            ->files()->name('*.php')
    );
