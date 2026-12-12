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
            self::assertFalse($query($parent, $b, 'left', $prefix));
            self::assertTrue($query($parent, $other, 'left', $prefix));
            self::assertFalse($query($parent, $other, 'right', $prefix));
            self::assertFalse($query($parent, $a, 'left', $prefix));
        }
    }

    public function testANonImmediateChildDoesNotStopWithinThePrecedingSubtree()
    {
        $nested = new Box(null, 'block', ['float' => 'left']);
        $wrapper = new Box(null, 'block', [], [$nested]);
        $parent = new Box(null, 'block', [], [$wrapper]);
        $query = $this->query();
        $prefix = null;
        self::assertTrue($query($parent, $nested, 'left', $prefix));
        self::assertFalse($query($parent, $wrapper, 'left', $prefix));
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
        self::assertTrue($query($parent, $other, 'left', $prefix));
        $live = new Box(null, 'block', ['float' => 'right']);
        self::assertFalse($query($parent, $other, 'left', $prefix));
        self::assertTrue($query($parent, $other, 'right', $prefix));
        self::assertFalse($query($parent, $a, 'right', $prefix));
        $live = new Box(null, 'block', ['float' => 'left']);
        self::assertTrue($query($parent, $other, 'left', $prefix));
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
        self::assertTrue($query($parent, $other, 'left', $prefix));
        $side = 'right';
        self::assertFalse($query($parent, $other, 'left', $prefix));
        self::assertTrue($query($parent, $other, 'right', $prefix));
        self::assertFalse($query($parent, $a, 'right', $prefix));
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
        self::assertFalse($query($parent, $other, 'left', $prefix));
        self::assertFalse($query($parent, $other, 'right', $prefix));
        $live = new Box(null, 'block', ['float' => 'left']);
        self::assertFalse($query($parent, $other, 'left', $prefix));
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
