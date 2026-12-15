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

final class ResolvedGridPlacementTest extends TestCase
{
    #[DataProvider('columnFlowCases')]
    public function testColumnFlowPreservesSparseOrderAndImplicitRowSpans(array $items, bool $dense, array $expected)
    {
        $placed = GridGeometry::placeResolved($items, 3, $dense, true, 3, $columnLead, $rowLead);

        $this->assertSame($expected, $placed);
        $this->assertSame([0, 0], [$columnLead, $rowLead]);
    }

    public static function columnFlowCases(): iterable
    {
        yield 'sparse locked column does not backfill' => [[[1, 0, 1, 1], [null, 0, 2, 1], [null, 0, 1, 1]], false, [[1, 0, 1, 1], [2, 0, 2, 1], [4, 0, 1, 1]]];
        yield 'sparse successive spans' => [[[1, 0, 1, 1], [null, 0, 2, 1], [null, 0, 1, 1], [null, 0, 2, 1], [null, 1, 1, 1]], false, [[1, 0, 1, 1], [2, 0, 2, 1], [4, 0, 1, 1], [5, 0, 2, 1], [0, 1, 1, 1]]];
        yield 'explicit cells around sparse cursor' => [[[3, 0, 1, 1], [null, 0, 1, 1], [1, 0, 1, 1], [null, 0, 2, 1], [null, 0, 1, 1]], false, [[3, 0, 1, 1], [0, 0, 1, 1], [1, 0, 1, 1], [4, 0, 2, 1], [6, 0, 1, 1]]];
        yield 'implicit row span sparse' => [[[null, null, 4, 1], [null, null, 1, 1]], false, [[0, 0, 4, 1], [0, 1, 1, 1]]];
        yield 'implicit row span dense' => [[[null, null, 4, 1], [null, null, 1, 1]], true, [[0, 0, 4, 1], [0, 1, 1, 1]]];
        yield 'locked implicit row span sparse' => [[[0, null, 4, 1], [null, null, 1, 1]], false, [[0, 0, 4, 1], [0, 1, 1, 1]]];
        yield 'locked implicit row span dense' => [[[0, null, 4, 1], [null, null, 1, 1]], true, [[0, 0, 4, 1], [0, 1, 1, 1]]];
        yield 'dense backfills earlier gap' => [[[1, 0, 1, 1], [null, 0, 2, 1], [null, 0, 1, 1]], true, [[1, 0, 1, 1], [2, 0, 2, 1], [0, 0, 1, 1]]];
    }
}
