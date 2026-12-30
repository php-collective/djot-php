<?php

declare(strict_types=1);

namespace Djot\Parser;

use Djot\Node\Block\TableCell;
use Djot\Node\Block\TableRow;

/**
 * Legacy rowspan placement for tables with colspans, kept incrementally.
 *
 * A row's placement depends only on rowspans compared with row indexes up to
 * that row, and a cell grows only while it reaches the row above, so a
 * placement never changes once its row is added. Only cells that still reach
 * the next row are kept, so memory is bounded by the live spans, not the table.
 *
 * Every map holds the same slot object per cell, so a header row swaps its cells
 * without touching the columns they span.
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
     * @var array<int, \Djot\Parser\MixedTableSlot>
     */
    private array $occupancySlot = [];

    /**
     * Cells whose span reaches the next row.
     *
     * @var list<\Djot\Parser\MixedTableSlot>
     */
    private array $live = [];

    /**
     * Cells of the last added row, in order.
     *
     * @var list<\Djot\Parser\MixedTableSlot>
     */
    private array $lastRow = [];

    /**
     * Column => the live cell placed over it in the lowest row.
     *
     * @var array<int, \Djot\Parser\MixedTableSlot>
     */
    private array $top = [];

    /**
     * Column => older live cells under the top one by object id, oldest first.
     *
     * @var array<int, array<int, \Djot\Parser\MixedTableSlot>>
     */
    private array $buried = [];

    private int $nextRow = 0;

    /**
     * Add the finished rows not indexed yet; a table without further lookups costs nothing.
     *
     * @param array<\Djot\Node\Node> $rows
     */
    private function sync(array $rows): void
    {
        for ($count = count($rows); $this->nextRow < $count; $this->nextRow++) {
            $row = $rows[$this->nextRow];
            if ($row instanceof TableRow) {
                $this->addRow($row, $this->nextRow);
            }
        }
    }

    private function addRow(TableRow $row, int $rowIndex): void
    {
        $live = [];
        foreach ($this->live as $slot) {
            if ($slot->row + $slot->cell->getRowspan() <= $rowIndex) {
                $this->drop($slot);
            } else {
                $live[] = $slot;
            }
        }
        $this->live = $live;

        $this->lastRow = [];
        foreach ($row->getChildren() as $cell) {
            if ($cell instanceof TableCell) {
                $slot = new MixedTableSlot($cell, $rowIndex);
                $this->lastRow[] = $slot;
                $this->live[] = $slot;
            }
        }
        $position = 0;
        $naive = 0;
        $naiveEnd = $this->lastRow === [] ? 0 : $this->lastRow[0]->cell->getColspan();
        foreach ($this->lastRow as $slot) {
            while (isset($this->occupancyRow[$position])) {
                $above = $this->occupancySlot[$position] ?? null;
                if ($this->occupancyRow[$position] + ($above !== null ? $above->cell->getRowspan() : 1) <= $rowIndex) {
                    break;
                }
                $position++;
            }
            $slot->start = $position;
            $slot->end = $position + $slot->cell->getColspan();
            for (; $position < $slot->end; $position++) {
                while (isset($this->lastRow[$naive]) && $naiveEnd <= $position) {
                    $naive++;
                    $naiveEnd += isset($this->lastRow[$naive]) ? $this->lastRow[$naive]->cell->getColspan() : 0;
                }
                $this->occupancyRow[$position] = $rowIndex;
                if (isset($this->lastRow[$naive])) {
                    $this->occupancySlot[$position] = $this->lastRow[$naive];
                } else {
                    unset($this->occupancySlot[$position]);
                }
                if (isset($this->top[$position])) {
                    $this->buried[$position][spl_object_id($this->top[$position])] = $this->top[$position];
                }
                $this->top[$position] = $slot;
            }
        }
    }

    /**
     * The cell a rowspan marker at $column in row $rowIndex extends: the lowest placed
     * cell over that column whose span reaches the row above.
     *
     * @param array<\Djot\Node\Node> $rows The rows above
     * @param int $column
     * @param int $rowIndex
     */
    public function findOrigin(array $rows, int $column, int $rowIndex): ?TableCell
    {
        $this->sync($rows);
        $slot = $this->top[$column] ?? null;

        return $slot !== null && $slot->row + $slot->cell->getRowspan() >= $rowIndex ? $slot->cell : null;
    }

    /**
     * Columns of row $rowIndex covered by a span from above (BlockParser::removeOverlappingCells()).
     *
     * That scan places each earlier row's cells around the columns marked so far and marks
     * the cells that reach past $rowIndex. Rows without such a cell mark nothing, so only
     * the rows of live cells are walked.
     *
     * @param array<\Djot\Node\Node> $rows The rows above
     * @param int $rowIndex
     *
     * @return array<int, true>
     */
    public function overlappingColumns(array $rows, int $rowIndex): array
    {
        $this->sync($rows);
        $sourceRows = [];
        foreach ($this->live as $slot) {
            if ($slot->row + $slot->cell->getRowspan() > $rowIndex) {
                $sourceRows[$slot->row] = true;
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
     * Swap the cells of the last finished row for those of its header row; same order, same spans.
     */
    public function replaceLastRow(TableRow $headerRow, int $rowIndex): void
    {
        if ($this->nextRow <= $rowIndex) {
            return;
        }
        $slot = 0;
        foreach ($headerRow->getChildren() as $cell) {
            if ($cell instanceof TableCell && isset($this->lastRow[$slot])) {
                $this->lastRow[$slot++]->cell = $cell;
            }
        }
    }

    private function drop(MixedTableSlot $slot): void
    {
        $id = spl_object_id($slot);
        for ($column = $slot->start; $column < $slot->end; $column++) {
            if ($this->top[$column] !== $slot) {
                unset($this->buried[$column][$id]);
            } else {
                $below = isset($this->buried[$column]) ? array_pop($this->buried[$column]) : null;
                if ($below !== null) {
                    $this->top[$column] = $below;
                } else {
                    unset($this->top[$column]);
                }
            }
            if (($this->buried[$column] ?? null) === []) {
                unset($this->buried[$column]);
            }
        }
    }
}
