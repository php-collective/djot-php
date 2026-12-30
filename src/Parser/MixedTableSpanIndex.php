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
     * Cells whose span reaches the next row, by object id.
     *
     * @var array<int, array{cell: \Djot\Node\Block\TableCell, row: int, start: int, end: int}>
     */
    private array $live = [];

    /**
     * Column => row index => live cell placed over that column.
     *
     * @var array<int, array<int, \Djot\Node\Block\TableCell>>
     */
    private array $columns = [];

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
        foreach ($this->live as $id => $entry) {
            if ($entry['row'] + $entry['cell']->getRowspan() <= $rowIndex) {
                $this->drop($id);
            }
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
                $this->columns[$column][$rowIndex] = $cell;
            }
            $this->live[spl_object_id($cell)] = ['cell' => $cell, 'row' => $rowIndex, 'start' => $position, 'end' => $end];
            $position = $end;
        }
    }

    /**
     * The cell a rowspan marker at $column in row $rowIndex extends: the lowest placed
     * cell over that column whose span reaches the row above.
     */
    public function findOrigin(int $column, int $rowIndex): ?TableCell
    {
        $cells = $this->columns[$column] ?? [];
        // Rows are added in order, so the last entry is the lowest row.
        $row = array_key_last($cells);

        return $row !== null && $row + $cells[$row]->getRowspan() >= $rowIndex ? $cells[$row] : null;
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
        foreach ($this->live as $entry) {
            if ($entry['row'] + $entry['cell']->getRowspan() > $rowIndex) {
                $sourceRows[$entry['row']] = true;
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
     * Swap the cells of a row recreated as a header row; slot by slot, same spans.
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
        foreach ($this->occupancyCell as $column => $cell) {
            $this->occupancyCell[$column] = $replacements[spl_object_id($cell)] ?? $cell;
        }
        foreach ($replacements as $id => $replacement) {
            if (!isset($this->live[$id])) {
                continue;
            }
            $entry = $this->live[$id];
            unset($this->live[$id]);
            $entry['cell'] = $replacement;
            $this->live[spl_object_id($replacement)] = $entry;
            for ($column = $entry['start']; $column < $entry['end']; $column++) {
                $this->columns[$column][$entry['row']] = $replacement;
            }
        }
    }

    private function drop(int $id): void
    {
        $entry = $this->live[$id];
        unset($this->live[$id]);
        for ($column = $entry['start']; $column < $entry['end']; $column++) {
            if (($this->columns[$column][$entry['row']] ?? null) === $entry['cell']) {
                unset($this->columns[$column][$entry['row']]);
                if ($this->columns[$column] === []) {
                    unset($this->columns[$column]);
                }
            }
        }
    }
}
