<?php

$finder = new PhpCsFixer\Finder()
    ->in(__DIR__)
    ->exclude(['var', 'assets/vendor'])
    ->notPath([
        'config/bundles.php',
        'config/reference.php',
    ])
;

return new PhpCsFixer\Config()
    ->setRiskyAllowed(true)
    ->setRules([
        '@Symfony' => true,
        'declare_strict_types' => true,
        // Si une signature/un appel est sur plusieurs lignes : un argument par ligne
        'method_argument_space' => ['on_multiline' => 'ensure_fully_multiline'],
    ])
    ->setFinder($finder)
;
