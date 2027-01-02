<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Layout\GridGeometry;

final class GridPlacementBoundsTest extends TestCase
{
    /**
     * The explicit axis keeps 1000 tracks and the axis that placement grows 100000: lines past them are moved to them.
     */
    #[DataProvider('provideOutsideTrackLimits')]
    public function testResolvedPlacementsOutsideTheTrackLimitsEndAtThem(int $row, int $column, bool $columnFlow, array $expected)
    {
        $this->assertSame([$expected], GridGeometry::placeResolved([[$row - 1, $column - 1, 1, 1]], 1, false, $columnFlow));
    }

    public static function provideOutsideTrackLimits(): iterable
    {
        yield [\PHP_INT_MAX, 1, false, [99999, 0, 1, 1]];
        yield [1, \PHP_INT_MAX, false, [0, 999, 1, 1]];
        yield [1001, 1, false, [1000, 0, 1, 1]];
        yield [1, 1001, false, [0, 999, 1, 1]];
        yield [\PHP_INT_MAX, 1, true, [999, 0, 1, 1]];
        yield [1, \PHP_INT_MAX, true, [0, 99999, 1, 1]];
        yield [1001, 1, true, [999, 0, 1, 1]];
        yield [1, 1001, true, [0, 1000, 1, 1]];
    }

    #[DataProvider('provideLists')]
    public function testItemsPlacedAutomaticallyAddRowsPastTheExplicitTrackLimit(int $columns, bool $dense, bool $columnFlow)
    {
        $placed = GridGeometry::placeResolved(array_fill(0, 4000, [null, null, 1, 1]), $columns, $dense, $columnFlow, $columns);
        $expected = [];
        for ($index = 0; $index < 4000; ++$index) {
            $expected[] = $columnFlow ? [$index % $columns, intdiv($index, $columns), 1, 1] : [intdiv($index, $columns), $index % $columns, 1, 1];
        }
        $this->assertSame($expected, $placed);
    }

    public static function provideLists(): iterable
    {
        foreach ([1, 3] as $columns) {
            foreach ([false, true] as $dense) {
                foreach ([false, true] as $columnFlow) {
                    yield "$columns columns".($dense ? ' dense' : '').($columnFlow ? ' column flow' : '') => [$columns, $dense, $columnFlow];
                }
            }
        }
    }

    /**
     * An item that does not fit before the limit ends at it, over the items there, and those after it start in its last track.
     */
    public function testItemsPastTheImplicitTrackLimitOverlapAtIt()
    {
        $placed = GridGeometry::placeResolved([...array_fill(0, 101, [null, null, 1000, 1]), [null, null, 1, 1]], 1);

        $this->assertSame([99000, 0, 1000, 1], $placed[99]);
        $this->assertSame([99001, 0, 999, 1], $placed[100]);
        $this->assertSame([99999, 0, 1, 1], $placed[101]);
    }

    /**
     * Sparse placement moves its cursor forward only, and dense placement starts from the first row with room for each
     * width, within a count of positions past which it goes on as sparse.
     */
    #[DataProvider('provideGrowth')]
    public function testPlacementLooksAtPositionsInProportionToTheItems(int $columns, bool $dense, array $item, array $definite)
    {
        $work = [];
        foreach ([5000, 10000] as $count) {
            $items = [...$definite, ...array_fill(0, $count, $item)];
            $columnLead = $rowLead = 0;
            GridGeometry::placeResolved($items, $columns, $dense, false, 1, $columnLead, $rowLead, false, false, $work[]);
        }

        $this->assertLessThan(2.2 * $work[0], $work[1]);
    }

    /**
     * The cells of items placed in definite rows are written within a budget of bytes, past which the items after them
     * overlap the ones left out.
     */
    public function testCellsOfTallItemsAtFarColumnsStayWithinTheirBudget()
    {
        $work = [];
        foreach ([20, 40] as $count) {
            $items = [];
            for ($index = 0; $index < $count; ++$index) {
                $items[] = [$index, 990, 50000, 10];
                $items[] = [$index, null, 1000, 1];
            }
            $columnLead = $rowLead = 0;
            memory_reset_peak_usage();
            $before = memory_get_usage();
            GridGeometry::placeResolved($items, 1000, true, false, 1, $columnLead, $rowLead, false, false, $work[]);
            $this->assertLessThan(2 * GridGeometry::CELL_BYTES, memory_get_peak_usage() - $before);
        }

        $this->assertLessThan(2 * GridGeometry::CELL_BYTES, $work[1]);
    }

    public static function provideGrowth(): iterable
    {
        $wide = [[0, 0, 1, 1000], [3, 0, 1, 1]];
        foreach ([false, true] as $dense) {
            $mode = $dense ? ' dense' : '';
            yield 'list'.$mode => [1, $dense, [null, null, 1, 1], []];
            yield 'three columns'.$mode => [3, $dense, [null, null, 1, 1], []];
            yield 'spans'.$mode => [1000, $dense, [null, null, 2, 999], [[0, 999, 1, 1]]];
            yield 'tall items'.$mode => [3, $dense, [null, null, 7, 2], []];
            yield 'fixed column'.$mode => [3, $dense, [null, 2, 1, 1], $wide];
            yield 'definite row'.$mode => [3, $dense, [5, null, 1, 1], []];
        }
    }
}
