<?php

declare(strict_types=1);

namespace Djot\Parser;

use Djot\Node\Block\TableCell;
use Djot\Node\Block\TableRow;

/**
 * Preserve the legacy rowspan placement of mixed-width tables without rebuilding history.
 *
 * Gives the answers of BlockParser::findCellAtColumnForRowspan() and
 * removeOverlappingCells(). The legacy occupancy map of a row only compares
 * rowspans with row indexes up to that row, and a cell is extended only while it
 * reaches the row above, so a row's placement never changes once it is computed.
 *
 * @internal
 */
final class MixedTableSpanIndex
{
    /**
     * Legacy occupancy map after the rows placed so far: column => row index.
     *
     * @var array<int, int>
     */
    private array $occupancy = [];

    private int $placed = 0;

    /**
     * Per column, the placed cells that may still reach a later row, lowest row first.
     *
     * @var array<int, list<array{row: int, cell: \Djot\Node\Block\TableCell}>>
     */
    private array $columns = [];

    /**
     * Column => cell slot of the last placed row.
     *
     * @var array<int, int>
     */
    private array $lastColumns = [];

    /**
     * Rows that had a cell reaching the last row checked for overlaps, ascending.
     *
     * @var list<int>
     */
    private array $spanRows = [];

    private int $spanRowsScanned = 0;

    /**
     * The cell above that a rowspan marker at $column of row $rowIndex extends.
     *
     * @param array<\Djot\Node\Node> $tableRows All rows parsed so far
     * @param int $column
     * @param int $rowIndex
     */
    public function findOrigin(array $tableRows, int $column, int $rowIndex): ?TableCell
    {
        $this->place($tableRows, $rowIndex);
        while (($this->columns[$column] ?? []) !== []) {
            $origin = $this->columns[$column][count($this->columns[$column]) - 1];
            if ($origin['row'] + $origin['cell']->getRowspan() >= $rowIndex) {
                return $origin['cell'];
            }
            // It no longer reaches this row, so it is never extended again.
            array_pop($this->columns[$column]);
        }

        return null;
    }

    /**
     * Columns of row $rowIndex covered by a cell from a row above.
     *
     * @param array<\Djot\Node\Node> $tableRows All rows parsed so far
     * @param int $rowIndex
     *
     * @return array<int, true>
     */
    public function overlappingColumns(array $tableRows, int $rowIndex): array
    {
        for (; $this->spanRowsScanned < $rowIndex; $this->spanRowsScanned++) {
            $this->spanRows[] = $this->spanRowsScanned;
        }

        $occupied = [];
        $reaching = [];
        foreach ($this->spanRows as $rowIdx) {
            $row = $tableRows[$rowIdx] ?? null;
            if (!($row instanceof TableRow)) {
                continue;
            }
            $reaches = false;
            $column = 0;
            foreach ($row->getChildren() as $cell) {
                if (!($cell instanceof TableCell)) {
                    continue;
                }
                while (isset($occupied[$column])) {
                    $column++;
                }
                $colspan = $cell->getColspan();
                if ($rowIdx + $cell->getRowspan() > $rowIndex) {
                    $reaches = true;
                    for ($c = 0; $c < $colspan; $c++) {
                        $occupied[$column + $c] = true;
                    }
                }
                $column += $colspan;
            }
            // A row without a cell reaching this one marks no column, now or later.
            if ($reaches) {
                $reaching[] = $rowIdx;
            }
        }
        $this->spanRows = $reaching;

        return $occupied;
    }

    public function replaceRow(TableRow $row, int $rowIndex): void
    {
        if ($this->placed !== $rowIndex + 1) {
            return;
        }
        $replacements = [];
        foreach ($row->getChildren() as $cell) {
            if ($cell instanceof TableCell) {
                $replacements[] = $cell;
            }
        }
        foreach ($this->lastColumns as $column => $slot) {
            $top = count($this->columns[$column]) - 1;
            if ($top >= 0 && $this->columns[$column][$top]['row'] === $rowIndex && isset($replacements[$slot])) {
                $this->columns[$column][$top]['cell'] = $replacements[$slot];
            }
        }
    }

    /**
     * @param array<\Djot\Node\Node> $tableRows
     * @param int $upTo
     */
    private function place(array $tableRows, int $upTo): void
    {
        for (; $this->placed < $upTo; $this->placed++) {
            $rowIdx = $this->placed;
            $row = $tableRows[$rowIdx] ?? null;
            $this->lastColumns = [];
            if (!($row instanceof TableRow)) {
                continue;
            }
            $cells = [];
            foreach ($row->getChildren() as $cell) {
                if ($cell instanceof TableCell) {
                    $cells[] = $cell;
                }
            }

            // BlockParser::buildColumnOccupancyMap() for this row.
            $column = 0;
            foreach ($cells as $cell) {
                while (isset($this->occupancy[$column]) && $this->occupancy[$column] + $this->rowspanAt($tableRows, $this->occupancy[$column], $column) > $rowIdx) {
                    $column++;
                }
                for ($c = 0; $c < $cell->getColspan(); $c++) {
                    $this->occupancy[$column + $c] = $rowIdx;
                }
                $column += $cell->getColspan();
            }

            // BlockParser::findCellAtColumnForRowspan() walks the map differently.
            $column = 0;
            foreach ($cells as $slot => $cell) {
                while (isset($this->occupancy[$column]) && $this->occupancy[$column] !== $rowIdx) {
                    $column++;
                }
                for ($end = $column + $cell->getColspan(); $column < $end; $column++) {
                    $this->columns[$column][] = ['row' => $rowIdx, 'cell' => $cell];
                    $this->lastColumns[$column] = $slot;
                }
            }
        }
    }

    /**
     * BlockParser::getCellRowspanAt(): the cell found by physical column, not by placement.
     *
     * @param array<\Djot\Node\Node> $tableRows
     * @param int $rowIdx
     * @param int $column
     */
    private function rowspanAt(array $tableRows, int $rowIdx, int $column): int
    {
        $row = $tableRows[$rowIdx] ?? null;
        if (!($row instanceof TableRow)) {
            return 1;
        }
        $current = 0;
        foreach ($row->getChildren() as $cell) {
            if (!($cell instanceof TableCell)) {
                continue;
            }
            if ($current <= $column && $column < $current + $cell->getColspan()) {
                return $cell->getRowspan();
            }
            $current += $cell->getColspan();
        }

        return 1;
    }
}
