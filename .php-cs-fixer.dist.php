<?php

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

return (new Config())
    ->setRules(['@PSR12' => true])
    ->setFinder((new Finder())->in([__DIR__.'/src', __DIR__.'/tests'])->exclude(['adminlte', 'external'])->append([__FILE__, __DIR__.'/imap-cleaner.php']));
