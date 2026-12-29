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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Layout\CollapsedBorderGrid;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;

final class CollapsedBorderGridTest extends TestCase
{
    public function testConflictResolutionUsesWidthStyleOriginAndDirectionalTies()
    {
        $cell = ['width' => 2.5, 'style' => 'solid', 'color' => 'red', 'origin' => 5, 'row' => 0, 'column' => 0];
        $row = array_replace($cell, ['color' => 'blue', 'origin' => 4]);
        $this->assertSame($cell, CollapsedBorderGrid::winner([$row, $cell]));
        $wide = array_replace($row, ['width' => 3.0]);
        $this->assertSame($wide, CollapsedBorderGrid::winner([$cell, $wide]));
        $double = array_replace($row, ['style' => 'double']);
        $this->assertSame($double, CollapsedBorderGrid::winner([$cell, $double]));
        $right = array_replace($cell, ['column' => 1, 'color' => 'green']);
        $this->assertSame($cell, CollapsedBorderGrid::winner([$right, $cell]));
        $this->assertSame($right, CollapsedBorderGrid::winner([$cell, $right], true));
        $below = array_replace($cell, ['row' => 1, 'color' => 'blue']);
        $this->assertSame($cell, CollapsedBorderGrid::winner([$below, $cell]));
    }

    public function testHiddenBorderSuppressesEvenWiderBordersAndNoneNeverWins()
    {
        $solid = ['width' => 10.0, 'style' => 'solid', 'color' => 'red', 'origin' => 5, 'row' => 0, 'column' => 0];
        $hidden = array_replace($solid, ['width' => 1.0, 'style' => 'hidden', 'origin' => 0]);
        $this->assertSame(array_replace($hidden, ['width' => 0.0]), CollapsedBorderGrid::winner([$solid, $hidden]));
        $this->assertNull(CollapsedBorderGrid::winner([array_replace($solid, ['style' => 'none'])]));
        $this->assertSame($solid, CollapsedBorderGrid::winner([array_replace($solid, ['style' => 'none', 'width' => 100.0]), $solid]));
        $this->assertSame([1.625, 1.625], CollapsedBorderGrid::halves(3.25, false));
    }

    public function testDeviceBorderDistributionRequiresTwoFiniteNonnegativeParts()
    {
        $metrics = new class implements LayoutMetricsInterface {
            public array $parts = [];

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                return $length;
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0.0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 0.0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $this->parts;
            }
        };
        foreach ([[], [1.0], [1.0, 2.0, 3.0], [-1.0, 2.0], [\INF, 0.0], [\NAN, 0.0]] as $parts) {
            $metrics->parts = $parts;
            try {
                CollapsedBorderGrid::halves(3.0, false, $metrics);
                $this->fail('Invalid device border distribution was accepted.');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('A border must be distributed into two finite non-negative parts.', $e->getMessage());
            }
        }
        $metrics->parts = [1.0, 2.0];
        $this->assertSame([1.0, 2.0], CollapsedBorderGrid::halves(3.0, false, $metrics));
    }

    public function testSpanningCellSuppressesInternalEdgesButKeepsItsOuterSides()
    {
        $grid = new CollapsedBorderGrid([[0, 0], [1, 2]], [[0, 0, 1, 2], [1, 0, 1, 1], [1, 1, 1, 1]], array_fill(0, 3, [true, true, true, true]), array_fill(0, 2, [false, false, false, false]), [false, false, false, false], 2);
        $this->assertFalse($grid->vertical(0, 1));
        $this->assertTrue($grid->vertical(1, 1));
        $this->assertTrue($grid->vertical(0, 0));
        $this->assertTrue($grid->vertical(0, 2));
        $this->assertTrue($grid->horizontal(0, 1, 0));
        $this->assertTrue($grid->horizontal(null, 0, 1));
        $this->assertTrue($grid->horizontal(1, null, 1));
    }

    public function testRowSpanSuppressesRowRuleInsideItsCell()
    {
        $grid = new CollapsedBorderGrid([[0, 1], [0, 2]], [[0, 0, 2, 1], [0, 1, 1, 1], [1, 1, 1, 1]], array_fill(0, 3, [true, true, true, true]), array_fill(0, 2, [true, true, true, true]), [true, true, true, true], 2);
        $this->assertFalse($grid->horizontal(0, 1, 0));
        $this->assertTrue($grid->horizontal(0, 1, 1));
        $this->assertTrue($grid->horizontal(null, 0, 0));
        $this->assertTrue($grid->horizontal(1, null, 0));
    }

    public function testResolvedRowGroupAndTableSidesApplyAtTheirBoundaries()
    {
        $grid = new CollapsedBorderGrid([[0], [1]], [[0, 0, 1, 1], [1, 0, 1, 1]], array_fill(0, 2, [false, false, false, false]), [[false, true, true, false], [false, true, false, false]], [true, false, false, false], 1);
        $this->assertTrue($grid->horizontal(null, 0, 0));
        $this->assertTrue($grid->horizontal(0, 1, 0));
        $this->assertFalse($grid->horizontal(1, null, 0));
        $this->assertTrue($grid->vertical(0, 1));
        $this->assertFalse($grid->vertical(0, 0));
        $this->assertFalse($grid->vertical(null, 0));
        $this->assertFalse($grid->horizontal(null, null, 0));
        $this->assertFalse($grid->horizontal(0, 1, 1));
    }
}
