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
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;

final class MarginClearancePrefixTest extends TestCase
{
    public function testRepeatedBoxIdentityStopsAtItsFirstImmediateOccurrence()
    {
        $a = new Box(null, 'block');
        $b = new Box(null, 'block', ['float' => 'left']);
        $other = new Box(null, 'block');
        $query = $this->query();
        foreach ([[$a, $b, $a], [new Box(null, 'block'), $a, $b, $a]] as $children) {
            $parent = new Box(null, 'block', [], $children);
            $prefix = null;
            $this->assertFalse($query($parent, $b, 'left', $prefix));
            $this->assertTrue($query($parent, $other, 'left', $prefix));
            $this->assertFalse($query($parent, $other, 'right', $prefix));
            $this->assertFalse($query($parent, $a, 'left', $prefix));
        }
    }

    public function testANonImmediateChildDoesNotStopWithinThePrecedingSubtree()
    {
        $nested = new Box(null, 'block', ['float' => 'left']);
        $wrapper = new Box(null, 'block', [], [$nested]);
        $parent = new Box(null, 'block', [], [$wrapper]);
        $query = $this->query();
        $prefix = null;
        $this->assertTrue($query($parent, $nested, 'left', $prefix));
        $this->assertFalse($query($parent, $wrapper, 'left', $prefix));
    }

    public function testReferenceBackedChildCellsRetainTheExistingLiveDirectScan()
    {
        $a = new Box(null, 'block');
        $live = new Box(null, 'block', ['float' => 'left']);
        $children = [$a, &$live, $a];
        $parent = new Box(null, 'block', [], $children);
        $other = new Box(null, 'block');
        $query = $this->query();
        $prefix = null;
        $this->assertTrue($query($parent, $other, 'left', $prefix));
        $live = new Box(null, 'block', ['float' => 'right']);
        $this->assertFalse($query($parent, $other, 'left', $prefix));
        $this->assertTrue($query($parent, $other, 'right', $prefix));
        $this->assertFalse($query($parent, $a, 'right', $prefix));
        $live = new Box(null, 'block', ['float' => 'left']);
        $this->assertTrue($query($parent, $other, 'left', $prefix));
    }

    public function testReferenceBackedStyleCellsDoNotPublishHistoricalSides()
    {
        $side = 'left';
        $style = ['float' => &$side];
        $a = new Box(null, 'block');
        $b = new Box(null, 'block', $style);
        $parent = new Box(null, 'block', [], [$a, $b, $a]);
        $other = new Box(null, 'block');
        $query = $this->query();
        $prefix = null;
        $this->assertTrue($query($parent, $other, 'left', $prefix));
        $side = 'right';
        $this->assertFalse($query($parent, $other, 'left', $prefix));
        $this->assertTrue($query($parent, $other, 'right', $prefix));
        $this->assertFalse($query($parent, $a, 'right', $prefix));
    }

    public function testReferenceBackedNestedCellsUseTheExistingDirectOnlyFallback()
    {
        $live = new Box(null, 'block', ['float' => 'right']);
        $children = [&$live];
        $wrapper = new Box(null, 'block', [], $children);
        $other = new Box(null, 'block');
        $parent = new Box(null, 'block', [], [$wrapper, $other]);
        $query = $this->query();
        $prefix = null;
        $this->assertFalse($query($parent, $other, 'left', $prefix));
        $this->assertFalse($query($parent, $other, 'right', $prefix));
        $live = new Box(null, 'block', ['float' => 'left']);
        $this->assertFalse($query($parent, $other, 'left', $prefix));
    }

    /**
     * The margins at the end of a box ask for the clearance of its children from the last one back: one prefix reads each
     * child once, as many reads for n children as their number, not n² (see LayoutEngine::collapsedMargins()).
     */
    public function testChildrenAskedFromTheLastOneBackAreReadOnce()
    {
        $query = $this->query();
        foreach ([50, 100] as $count) {
            $children = [new Box(null, 'block', ['float' => 'left'])];
            for ($i = 0; $i < $count; ++$i) {
                $children[] = new Box(null, 'block', ['clear' => 'right']);
            }
            $parent = new Box(null, 'block', [], $children);
            $prefix = null;
            for ($i = $count; $i >= 1; --$i) {
                $this->assertFalse($query($parent, $children[$i], 'right', $prefix));
                $this->assertTrue($query($parent, $children[$i], 'left', $prefix));
            }
            $this->assertSame($count, $prefix['cursor']);
            $this->assertCount($count + 1, $prefix['first']);
        }
    }

    private function query(): \Closure
    {
        $layout = new LayoutEngine(new MonospaceTextMeasurer());
        $layout->layout(new Box(null, 'block'), 160, 160);
        $method = new \ReflectionMethod($layout, 'marginClearance');
        $font = new FontStyle();

        return static fn (Box $parent, Box $child, string $clear, ?array &$prefix): bool => $method->invokeArgs($layout, [$parent, $child, 160.0, $font, $clear, &$prefix]);
    }
}
