<?php

declare(strict_types=1);

/**
 * Fuzz testing target for DjotConverter in strict mode
 *
 * Tests with warnings collection enabled. The first input byte is a bitmask
 * that switches parser options on, so the fuzzer explores option combinations
 * too and a crash file reproduces with the same options.
 * Run with: php vendor/bin/php-fuzzer fuzz fuzz/target-strict.php fuzz/corpus/
 *
 * @var PhpFuzzer\Config $config
 */

require __DIR__ . '/../vendor/autoload.php';

use Djot\DjotConverter;

$config->setTarget(function (string $input): void {
    $mask = ord($input[0] ?? "\0");
    $options = [
        'significantNewlines' => (bool)($mask & 1),
        'nestedBlocksInLists' => (bool)($mask & 2),
        'blocksInterruptParagraphs' => (bool)($mask & 4),
        'nestedListsWithoutBlankLine' => (bool)($mask & 8),
        'roundTripMode' => (bool)($mask & 16),
        'sourceLines' => (bool)($mask & 32),
        'sections' => !($mask & 64),
        'xhtml' => (bool)($mask & 128),
    ];

    // Create converter with warning collection
    $converter = new DjotConverter(...$options, warnings: true);

    // Parse and convert the input
    $converter->convert(substr($input, 1));

    // Also get warnings to exercise that code path
    $converter->getWarnings();
});

// Limit input length
$config->setMaxLen(8192);

// Add dictionary
$config->addDictionary(__DIR__ . '/djot.dict');
