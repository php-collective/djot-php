<?php

declare(strict_types=1);

namespace Djot\Test\TestCase\Differential;

use Djot\Test\Differential\Fixtures;
use Djot\Test\Differential\HtmlRoundTripDifferential;
use PHPUnit\Framework\TestCase;

/**
 * HTML -> Djot -> HTML over generated cases.
 *
 * The baseline lists the cases that fail on master with the Djot HtmlToDjot
 * writes for them: a change may remove entries (a fix) but no case may start
 * failing, and a known failure that changes its Djot shows up in the diff.
 * Regenerate with `php tests/Differential/update-fixtures.php html`.
 */
class HtmlToDjotRoundTripDifferentialTest extends TestCase
{
    /**
     * @var string
     */
    private const HINT = 'Run `php tests/Differential/update-fixtures.php html` and review the baseline diff.';

    public function testFailuresMatchTheBaseline(): void
    {
        $failures = (new HtmlRoundTripDifferential())->failures();
        $baseline = Fixtures::read(HtmlRoundTripDifferential::BASELINE);

        $new = [];
        foreach (array_diff_key($failures, $baseline) as $id => $failure) {
            $new[] = $id . "\n--- HTML\n" . $failure['html'] . "--- Djot\n" . $failure['djot']
                . "\n--- expected\n" . $failure['expected'] . "\n--- round trip\n" . $failure['actual'];
        }
        $this->assertSame([], array_slice($new, 0, 5), count($new) . ' cases fail that pass on master.');

        $fixed = array_keys(array_diff_key($baseline, $failures));
        $this->assertSame([], $fixed, 'These baseline cases pass now; remove them from the baseline. ' . self::HINT);

        $changed = [];
        foreach (array_intersect_key($failures, $baseline) as $id => $failure) {
            if ($failure['djot'] !== $baseline[$id]['djot']) {
                $changed[] = $id;
            }
        }
        $this->assertSame([], $changed, 'Known failures now get different Djot. ' . self::HINT);
    }
}
