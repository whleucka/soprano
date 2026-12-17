<?php

declare(strict_types=1);

/**
 * The same ruleset the framework packages are held to, so a skeleton that
 * drifts from the code it is a sample of fails the build rather than teaching
 * the drift to every project started from it.
 */
$finder = PhpCsFixer\Finder::create()
    ->in([
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __DIR__ . '/database',
        __DIR__ . '/public',
        __DIR__ . '/views',
    ])
    ->name('*.php');

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(false)
    // The image runs PHP 8.6 (docker/php/Dockerfile), ahead of the newest
    // syntax the fixer knows. These rules are layout and imports, which 8.6
    // does not change; without this the check refuses to run at all.
    ->setUnsupportedPhpVersionAllowed(true)
    ->setRules([
        '@PSR12' => true,

        // Hydra writes `new AuthConfig`, not `new AuthConfig()`.
        'new_with_parentheses' => false,

        'no_unused_imports' => true,

        // Imports in alphabetical order, so a new one has one place to go
        // and a review shows it there instead of wherever it was typed.
        'ordered_imports' => true,

        // PSR-12 allows a run of blank lines; one is enough.
        'no_extra_blank_lines' => true,

        // ... and keeps an empty body on one line: `public function x(): void {}`.
        'single_line_empty_body' => true,
    ])
    ->setFinder($finder);
