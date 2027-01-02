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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Layout\ColumnGeometry;

class ColumnGeometryTest extends TestCase
{
    public function testForcedCutsMakeAColumnEachPastTheColumnCount()
    {
        foreach ([[1, false], [2, false], [2, true]] as [$count, $overflow]) {
            $this->assertSame([[0.0, 4.0], [4.0, 8.0], [8.0, 12.0], [12.0, 20.0]], ColumnGeometry::partition(20, $count, [], [4.0, 8.0, 12.0], 0, $overflow));
        }
    }

    public function testBalancedColumnsWithMoreRunsThanColumnsAreAsTallAsTheTallestRun()
    {
        $height = 0.0;
        $this->assertSame([[0.0, 20.0], [20.0, 40.0], [40.0, 60.0]], ColumnGeometry::partition(60, 2, [20.0, 40.0], [20.0, 40.0], ColumnGeometry::runsHeight(60, 2, [20.0, 40.0]), height: $height));
        $this->assertSame(20.0, $height);
    }

    public function testATrailingBreakIsTheLastResortWithinTheToleranceOfItsSoftBreak()
    {
        foreach ([45.0, 45.0 + 1e-12, 45.0 - 1e-12] as $trailing) {
            $this->assertSame([[0.0, 42.0], [42.0, 45.0], [45.0, 100.0]], ColumnGeometry::partition(100, 2, [], [], 50.0, true, soft: [42.0, 45.0], orphaned: static fn (): bool => false, widowed: static fn (): ?float => null, overflowed: static fn (): ?float => null, trailing: [[$trailing, 0.0]]));
        }
    }

    public function testABlankIntervalOpenAtItsEndEndsAColumnBeforeThatEndOnly()
    {
        // A blank box from 45 to 55, whose end is a forbidden break, as its parent keeps its end borders with it
        foreach ([[52.0, [[0.0, 52.0], [52.0, 60.0]]], [55.0, [[0.0, 45.0], [45.0, 60.0]]], [57.0, [[0.0, 45.0], [45.0, 60.0]]]] as [$fill, $parts]) {
            $this->assertSame($parts, ColumnGeometry::partition(60, 2, [45.0, 58.0, 60.0], [], $fill, continuous: [[45.0, 55.0, true]]));
        }
    }

    public function testTheHeightFoundByBisectionIsMeasuredWithTheCutsOfThatHeight()
    {
        // The cuts of the floats end the content at 150, with no break at 90.3, at the heights below 110.3, which do not hold
        // it, and leave it as the layout cut it from there: the bisection that more than 47 steps start ends on either side
        $end = 200.0;
        $extent = static function (float $from, float $to) use (&$end): float {
            return min($to, $end) - $from;
        };
        $cut = static function (float $height, ?array $parts) use (&$end): array {
            if (null === $parts) {
                $end = 200.0;

                return [\INF, 200.0, [0.0, 90.3, 200.0], [], []];
            }
            if ($height >= 110.3) {
                return [\INF];
            }
            $changed = 150.0 !== $end;
            $end = 150.0;

            return $changed ? [$height + 0.01, 200.0, [0.0, 200.0], [], []] : [$height + 0.01];
        };
        $height = 0.0;
        $this->assertSame([[0.0, 90.3], [90.3, 200.0]], ColumnGeometry::partition(200, 2, [0.0, 90.3, 200.0], extent: $extent, height: $height, cut: $cut));
        $this->assertEqualsWithDelta(109.7, $height, 1e-9);
    }
}
