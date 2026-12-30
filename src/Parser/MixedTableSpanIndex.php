<?php

declare(strict_types=1);

namespace Djot\Parser;

use Djot\Node\Block\TableCell;
use Djot\Node\Block\TableRow;
use Djot\Node\Node;

/**
 * Legacy rowspan placement for tables with colspans, kept incrementally.
 *
 * A row's placement depends only on rowspans compared with row indexes up to
 * that row, and a cell grows only while it reaches the row above, so a
 * placement never changes once its row is added. Only cells that still reach
 * the next row are kept, so memory is bounded by the live spans, not the table.
 *
 * @internal
 */
final class MixedTableSpanIndex
{
    /**
     * Column => row index of the last cell placed there (BlockParser::buildColumnOccupancyMap()).
     *
     * @var array<int, int>
     */
    private array $occupancyRow = [];

    /**
     * Column => the cell of that row at the same column counted without skips (BlockParser::getCellRowspanAt()).
     *
     * @var array<int, \Djot\Node\Block\TableCell>
     */
    private array $occupancyCell = [];

    /**
     * Cells whose span reaches the next row, by object id; flat maps keep a wide row cheap.
     *
     * @var array<int, \Djot\Node\Block\TableCell>
     */
    private array $liveCell = [];

    /**
     * @var array<int, int>
     */
    private array $liveRow = [];

    /**
     * @var array<int, int>
     */
    private array $liveStart = [];

    /**
     * @var array<int, int>
     */
    private array $liveEnd = [];

    /**
     * Column => the live cell placed over it in the lowest row.
     *
     * @var array<int, \Djot\Node\Block\TableCell>
     */
    private array $topCell = [];

    /**
     * Column => older live cells under the top one, oldest first; entries may have expired.
     *
     * @var array<int, list<\Djot\Node\Block\TableCell>>
     */
    private array $buried = [];

    /**
     * Most entries $live held since it was last rebuilt; unset() never shrinks a PHP array.
     */
    private int $livePeak = 0;

    /**
     * @param array<\Djot\Node\Node> $rows
     */
    public static function fromRows(array $rows): self
    {
        $index = new self();
        foreach ($rows as $rowIndex => $row) {
            if ($row instanceof TableRow) {
                $index->addRow($row, $rowIndex);
            }
        }

        return $index;
    }

    /**
     * Add a finished row; call in row order, after the row's own rowspan markers are applied.
     */
    public function addRow(TableRow $row, int $rowIndex): void
    {
        $expired = [];
        foreach ($this->liveRow as $id => $liveRow) {
            if ($liveRow + $this->liveCell[$id]->getRowspan() <= $rowIndex) {
                $expired[] = $id;
            }
        }
        foreach ($expired as $id) {
            $this->drop($id);
        }
        // Iterating a sparse array still walks its holes, so rebuild it once it has shrunk.
        if (count($this->liveRow) * 4 < $this->livePeak) {
            $this->liveCell = array_filter($this->liveCell, static fn (): bool => true);
            $this->liveRow = array_filter($this->liveRow, static fn (): bool => true);
            $this->liveStart = array_filter($this->liveStart, static fn (): bool => true);
            $this->liveEnd = array_filter($this->liveEnd, static fn (): bool => true);
            $this->livePeak = count($this->liveRow);
        }

        /** @var list<\Djot\Node\Block\TableCell> $cells */
        $cells = [];
        foreach ($row->getChildren() as $cell) {
            if ($cell instanceof TableCell) {
                $cells[] = $cell;
            }
        }
        $position = 0;
        $naive = 0;
        $cellCount = count($cells);
        $naiveEnd = $cells === [] ? 0 : $cells[0]->getColspan();
        foreach ($cells as $cell) {
            while (isset($this->occupancyRow[$position])) {
                $above = $this->occupancyCell[$position] ?? null;
                if ($this->occupancyRow[$position] + ($above !== null ? $above->getRowspan() : 1) <= $rowIndex) {
                    break;
                }
                $position++;
            }
            $end = $position + $cell->getColspan();
            for ($column = $position; $column < $end; $column++) {
                while ($naive < $cellCount && $naiveEnd <= $column) {
                    $naive++;
                    $naiveEnd += isset($cells[$naive]) ? $cells[$naive]->getColspan() : 0;
                }
                $this->occupancyRow[$column] = $rowIndex;
                if (isset($cells[$naive])) {
                    $this->occupancyCell[$column] = $cells[$naive];
                } else {
                    unset($this->occupancyCell[$column]);
                }
                if (isset($this->topCell[$column])) {
                    $this->buried[$column][] = $this->topCell[$column];
                }
                $this->topCell[$column] = $cell;
            }
            $id = spl_object_id($cell);
            $this->liveCell[$id] = $cell;
            $this->liveRow[$id] = $rowIndex;
            $this->liveStart[$id] = $position;
            $this->liveEnd[$id] = $end;
            $position = $end;
        }
        $this->livePeak = max($this->livePeak, count($this->liveRow));
    }

    /**
     * The cell a rowspan marker at $column in row $rowIndex extends: the lowest placed
     * cell over that column whose span reaches the row above.
     */
    public function findOrigin(int $column, int $rowIndex): ?TableCell
    {
        $cell = $this->topCell[$column] ?? null;

        return $cell !== null && $this->liveRow[spl_object_id($cell)] + $cell->getRowspan() >= $rowIndex ? $cell : null;
    }

    /**
     * Columns of row $rowIndex covered by a span from above (BlockParser::removeOverlappingCells()).
     *
     * That scan places each earlier row's cells around the columns marked so far and marks
     * the cells that reach past $rowIndex. Rows without such a cell mark nothing, so only
     * the rows of live cells are walked.
     *
     * @param array<\Djot\Node\Node> $rows
     * @param int $rowIndex
     *
     * @return array<int, true>
     */
    public function overlappingColumns(array $rows, int $rowIndex): array
    {
        $sourceRows = [];
        foreach ($this->liveRow as $id => $row) {
            if ($row + $this->liveCell[$id]->getRowspan() > $rowIndex) {
                $sourceRows[$row] = true;
            }
        }
        ksort($sourceRows);
        $occupied = [];
        foreach ($sourceRows as $sourceRow => $_) {
            $row = $rows[$sourceRow] ?? null;
            if (!$row instanceof TableRow) {
                continue;
            }
            $position = 0;
            foreach ($row->getChildren() as $cell) {
                if (!$cell instanceof TableCell) {
                    continue;
                }
                while (isset($occupied[$position])) {
                    $position++;
                }
                $colspan = $cell->getColspan();
                if ($sourceRow + $cell->getRowspan() > $rowIndex) {
                    for ($column = $position; $column < $position + $colspan; $column++) {
                        $occupied[$column] = true;
                    }
                }
                $position += $colspan;
            }
        }

        return $occupied;
    }

    /**
     * Swap the cells of the last added row, recreated as a header row; slot by slot, same spans.
     *
     * @param array<\Djot\Node\Node> $oldCells
     * @param array<\Djot\Node\Node> $newCells
     */
    public function replaceCells(array $oldCells, array $newCells): void
    {
        $replacements = [];
        $old = array_values(array_filter($oldCells, static fn (Node $cell): bool => $cell instanceof TableCell));
        $new = array_values(array_filter($newCells, static fn (Node $cell): bool => $cell instanceof TableCell));
        foreach ($old as $slot => $cell) {
            if (isset($new[$slot])) {
                $replacements[spl_object_id($cell)] = $new[$slot];
            }
        }
        if ($replacements === []) {
            return;
        }
        // Only the last added row is recreated. Its cells are all still live, and only
        // the columns they were placed over can name them.
        foreach ($replacements as $id => $replacement) {
            for ($column = $this->liveStart[$id] ?? 0; $column < ($this->liveEnd[$id] ?? 0); $column++) {
                $cell = $this->occupancyCell[$column] ?? null;
                if ($cell !== null && isset($replacements[spl_object_id($cell)])) {
                    $this->occupancyCell[$column] = $replacements[spl_object_id($cell)];
                }
            }
        }
        foreach ($replacements as $id => $replacement) {
            if (!isset($this->liveCell[$id])) {
                continue;
            }
            $old = $this->liveCell[$id];
            $newId = spl_object_id($replacement);
            $this->liveCell[$newId] = $replacement;
            $this->liveRow[$newId] = $this->liveRow[$id];
            $this->liveStart[$newId] = $this->liveStart[$id];
            $this->liveEnd[$newId] = $this->liveEnd[$id];
            unset($this->liveCell[$id], $this->liveRow[$id], $this->liveStart[$id], $this->liveEnd[$id]);
            for ($column = $this->liveStart[$newId]; $column < $this->liveEnd[$newId]; $column++) {
                // The last added row is the lowest, so its cells are on top.
                if (($this->topCell[$column] ?? null) === $old) {
                    $this->topCell[$column] = $replacement;
                }
            }
        }
    }

    private function drop(int $id): void
    {
        $cell = $this->liveCell[$id];
        for ($column = $this->liveStart[$id]; $column < $this->liveEnd[$id]; $column++) {
            if (($this->topCell[$column] ?? null) !== $cell) {
                continue;
            }
            unset($this->topCell[$column]);
            while (($this->buried[$column] ?? []) !== []) {
                $below = array_pop($this->buried[$column]);
                if (($this->liveCell[spl_object_id($below)] ?? null) === $below) {
                    $this->topCell[$column] = $below;

                    break;
                }
            }
            if (($this->buried[$column] ?? null) === []) {
                unset($this->buried[$column]);
            }
        }
        unset($this->liveCell[$id], $this->liveRow[$id], $this->liveStart[$id], $this->liveEnd[$id]);
    }
}
