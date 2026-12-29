<?php

declare(strict_types=1);

/**
 * Regenerates the differential fixtures in tests/Fixture/Differential.
 *
 * - `php tests/Differential/update-fixtures.php markdown`: corpus and baseline, needs pandoc
 * - `php tests/Differential/update-fixtures.php html`: baseline
 *
 * A case that fails now but is not in the baseline is a regression: the script
 * stops and lists it instead of adding it. Pass --accept-new only when a case is
 * known to be unfixable and the reason is in the pull request (or to record the
 * first baseline).
 */

use Djot\Test\Differential\Fixtures;
use Djot\Test\Differential\GfmReader;
use Djot\Test\Differential\HtmlCanonicalizer;
use Djot\Test\Differential\HtmlRoundTripDifferential;
use Djot\Test\Differential\MarkdownGfmDifferential;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$targets = array_values(array_filter(array_slice($argv, 1), fn (string $arg): bool => !str_starts_with($arg, '--')));
$acceptNew = in_array('--accept-new', $argv, true);
if ($targets === [] || array_diff($targets, ['markdown', 'html']) !== []) {
    fwrite(STDERR, "Usage: php tests/Differential/update-fixtures.php markdown|html [--accept-new]\n");
    exit(2);
}

/**
 * @param array<string, array<string, string>> $failures
 * @param array<string, array<string, string>> $rows
 */
$writeBaseline = function (string $name, array $failures, array $rows) use ($acceptNew): void {
    $baseline = Fixtures::read($name);
    $new = array_diff_key($failures, $baseline);
    if ($new && !$acceptNew) {
        fwrite(STDERR, count($new) . " new failures in {$name}, baseline not written:\n");
        foreach (array_slice($new, 0, 20, true) as $id => $failure) {
            fwrite(STDERR, "\n{$id}\n  expected: {$failure['expected']}\n  actual:   {$failure['actual']}\n");
        }
        exit(1);
    }
    ksort($rows);
    Fixtures::write($name, $rows);
    printf("%s: %d failing (was %d)\n", $name, count($rows), count($baseline));
};

if (in_array('markdown', $targets, true)) {
    $reader = GfmReader::locate();
    if ($reader === null) {
        fwrite(STDERR, "No GFM reader: install pandoc or set DJOT_GFM_READER.\n");
        exit(1);
    }
    $cases = MarkdownGfmDifferential::cases();
    $markdown = array_map([MarkdownGfmDifferential::class, 'markdown'], $cases);
    $html = $reader->readAll($markdown);
    $canonicalizer = new HtmlCanonicalizer();
    $corpus = [MarkdownGfmDifferential::READER_ID => ['reader' => $reader->version()]];
    foreach ($cases as $id => $djot) {
        $corpus[$id] = ['djot' => $djot, 'markdown' => $markdown[$id], 'gfm' => $canonicalizer->canonicalize($html[$id])];
    }
    $failures = MarkdownGfmDifferential::failures($corpus);
    $rows = array_map(fn (array $failure): array => ['djot' => $failure['djot']], $failures);
    $writeBaseline(MarkdownGfmDifferential::BASELINE, $failures, $rows);
    Fixtures::write(MarkdownGfmDifferential::CORPUS, $corpus);
}

if (in_array('html', $targets, true)) {
    $failures = (new HtmlRoundTripDifferential())->failures();
    $rows = array_map(fn (array $failure): array => ['html' => $failure['html'], 'djot' => $failure['djot']], $failures);
    $writeBaseline(HtmlRoundTripDifferential::BASELINE, $failures, $rows);
}
