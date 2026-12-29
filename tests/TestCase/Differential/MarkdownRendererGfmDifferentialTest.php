<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Differential;

use Djot\Test\Differential\Fixtures;
use Djot\Test\Differential\GfmReader;
use Djot\Test\Differential\HtmlCanonicalizer;
use Djot\Test\Differential\MarkdownGfmDifferential;
use PHPUnit\Framework\TestCase;

/**
 * Djot -> HTML against Djot -> Markdown -> GFM reader -> HTML over generated cases.
 *
 * The committed corpus holds the Markdown and the reader output of every case, so
 * CI compares without a reader. The baseline lists the cases that fail on master:
 * a change may remove entries (a fix) but no case may start failing.
 * Regenerate both with `php tests/Differential/update-fixtures.php markdown`.
 */
class MarkdownRendererGfmDifferentialTest extends TestCase
{
    /**
     * @var string
     */
    private const HINT = 'Run `php tests/Differential/update-fixtures.php markdown` (needs pandoc) and review the fixture diff.';

    /**
     * @var array<string, array<string, string>>|null
     */
    private static ?array $corpus = null;

    /**
     * @return array<string, array<string, string>>
     */
    private static function corpus(): array
    {
        if (self::$corpus === null) {
            self::$corpus = Fixtures::read(MarkdownGfmDifferential::CORPUS);
            unset(self::$corpus[MarkdownGfmDifferential::READER_ID]);
        }

        return self::$corpus;
    }

    public function testCorpusHoldsTheGeneratedCases(): void
    {
        $cases = MarkdownGfmDifferential::cases();
        $corpus = array_map(fn (array $row): string => $row['djot'], self::corpus());

        $this->assertSame($cases, $corpus, 'The corpus does not match the generator. ' . self::HINT);
    }

    public function testCorpusMarkdownIsCurrent(): void
    {
        $stale = [];
        foreach (self::corpus() as $id => $row) {
            $markdown = MarkdownGfmDifferential::markdown($row['djot']);
            if ($markdown !== $row['markdown']) {
                $stale[] = $id . "\n--- Djot\n" . $row['djot'] . "--- corpus Markdown\n" . $row['markdown'] . "--- Markdown now\n" . $markdown;
            }
        }

        $this->assertSame(
            [],
            array_slice($stale, 0, 5),
            count($stale) . ' cases render different Markdown than the corpus holds. ' . self::HINT,
        );
    }

    public function testFailuresMatchTheBaseline(): void
    {
        $failures = MarkdownGfmDifferential::failures(self::corpus());
        $baseline = Fixtures::read(MarkdownGfmDifferential::BASELINE);

        $new = [];
        foreach (array_diff_key($failures, $baseline) as $id => $failure) {
            $new[] = $id . "\n--- Djot\n" . $failure['djot'] . "--- Markdown\n" . $failure['markdown']
                . "--- expected\n" . $failure['expected'] . "\n--- GFM\n" . $failure['actual'];
        }
        $this->assertSame([], array_slice($new, 0, 5), count($new) . ' cases fail that pass on master.');

        $fixed = array_keys(array_diff_key($baseline, $failures));
        $this->assertSame([], $fixed, 'These baseline cases pass now; remove them from the baseline. ' . self::HINT);
    }

    public function testReaderReproducesTheCorpus(): void
    {
        $reader = GfmReader::locate();
        $recorded = Fixtures::read(MarkdownGfmDifferential::CORPUS)[MarkdownGfmDifferential::READER_ID]['reader'] ?? '';
        if ($reader === null || $reader->version() !== $recorded) {
            $this->markTestSkipped('Needs the GFM reader the corpus was made with: ' . $recorded);
        }

        $markdown = array_map(fn (array $row): string => $row['markdown'], self::corpus());
        $canonicalizer = new HtmlCanonicalizer();
        $mismatches = [];
        foreach ($reader->readAll($markdown) as $id => $html) {
            if ($canonicalizer->canonicalize($html) !== self::corpus()[$id]['gfm']) {
                $mismatches[] = $id;
            }
        }

        $this->assertSame([], $mismatches, 'The reader output differs from the corpus. ' . self::HINT);
    }
}
