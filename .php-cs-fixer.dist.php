<?php

declare(strict_types=1);

use ESoul\CodingStandard\Config;
use PhpCsFixer\Finder;

// layers/ holds the files the addon copies into projects (each project formats them with its own Pint); guidelines/ is Markdown.
return Config::create(
    Finder::create()->files()->in([__DIR__ . '/src', __DIR__ . '/tests', __DIR__ . '/config', __DIR__ . '/routes', __DIR__ . '/database'])->name('*.php')->append([__FILE__]),
    __DIR__ . '/.php-cs-fixer.cache',
);
