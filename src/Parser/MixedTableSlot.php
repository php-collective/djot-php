<?php

declare(strict_types=1);

namespace Djot\Parser;

use Djot\Node\Block\TableCell;

/**
 * A placed cell and the columns [$start, $end) it covers; a header row swaps $cell.
 *
 * @internal
 */
final class MixedTableSlot
{
    public int $start = 0;

    public int $end = 0;

    public function __construct(public TableCell $cell, public readonly int $row)
    {
    }
}
