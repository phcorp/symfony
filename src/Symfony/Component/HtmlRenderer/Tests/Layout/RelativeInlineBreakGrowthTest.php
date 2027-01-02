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
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\InlineFormatting;

final class RelativeInlineBreakGrowthTest extends TestCase
{
    /**
     * A relatively positioned inline box is cut at its forced breaks unless it contains an absolutely positioned box:
     * each looks for one down to the positioned boxes in it, so that nested boxes read no more boxes than the parts
     * their breaks cut them into, as plain inline boxes make.
     */
    public function testNestedRelativelyPositionedBoxesReadNoMoreBoxesThanTheyCut()
    {
        $used = [];
        foreach ([[], ['position' => 'relative']] as $style) {
            $remaining = 100000;
            $this->assertNotNull(InlineFormatting::splitBlocks(self::nested(128, $style), $remaining));
            $used[] = 100000 - $remaining;
        }

        // The boxes read count, on top of the parts
        $this->assertGreaterThan($used[0], $used[1], json_encode($used));
        $this->assertLessThan(2.5 * $used[0], $used[1], json_encode($used));
    }

    public function testTheBoxesReadCountAgainstTheLayoutBudget()
    {
        // A break and deep inline boxes, which cut into few parts: the boxes read in all of them are what exceeds the budget,
        // though each reads less than it
        $deep = new Box(null, 'inline', [], [], 'x');
        for ($i = 0; $i < 50; ++$i) {
            $deep = new Box(null, 'inline', [], [$deep]);
        }
        $children = [new Box(null, 'inline', [], [], 'a'), new Box(null, 'line-break'), ...array_fill(0, 10, $deep)];
        $remaining = 300;
        $this->assertNotNull(InlineFormatting::splitBlocks(new Box(null, 'inline', [], $children), $remaining));
        $remaining = 300;
        $this->expectException(\LengthException::class);
        InlineFormatting::splitBlocks(new Box(null, 'inline', ['position' => 'relative'], $children), $remaining);
    }

    public function testABoxContainingAnAbsolutelyPositionedBoxIsNotCut()
    {
        $remaining = 100;
        $positioned = new Box(null, 'inline', [], [new Box(null, 'block', ['position' => 'absolute'])]);
        $this->assertNull(InlineFormatting::splitBlocks(new Box(null, 'inline', ['position' => 'relative'], [new Box(null, 'inline', [], [], 'a'), new Box(null, 'line-break'), $positioned]), $remaining));
        // also in an atomic inline in it, which contains none
        $remaining = 100;
        $atomic = new Box(null, 'inline-block', [], [new Box(null, 'block', ['position' => 'absolute'])]);
        $this->assertNull(InlineFormatting::splitBlocks(new Box(null, 'inline', ['position' => 'relative'], [new Box(null, 'inline', [], [], 'a'), new Box(null, 'line-break'), $atomic]), $remaining));
        // unless a positioned box in it contains that box
        $remaining = 100;
        $inner = new Box(null, 'inline', ['position' => 'relative'], [$positioned]);
        $this->assertCount(3, InlineFormatting::splitBlocks(new Box(null, 'inline', ['position' => 'relative'], [new Box(null, 'inline', [], [], 'a'), new Box(null, 'line-break'), $inner]), $remaining));
    }

    public function testTheBoxesOfAnAtomicInlineCountAgainstNoneOfTheParts()
    {
        // A link positioned relatively around an inline block larger than the parts left, with no break to lift
        $block = new Box(null, 'inline-block', [], \array_map(static fn (int $i): Box => new Box(null, 'block', [], [new Box(null, 'inline', [], [], 'a')]), range(1, 1500)));
        $remaining = 1000;
        $this->assertNull(InlineFormatting::splitBlocks(new Box(null, 'inline', ['position' => 'relative'], [new Box(null, 'inline', [], [], 'a'), $block]), $remaining));
        $this->assertSame(1000, $remaining);
        // and with one, which a box too large to read keeps whole
        $remaining = 1000;
        $this->assertCount(3, InlineFormatting::splitBlocks(new Box(null, 'inline', ['position' => 'relative'], [new Box(null, 'inline', [], [], 'a'), new Box(null, 'line-break'), $block]), $remaining));
        $remaining = 1000;
        $this->assertNull(InlineFormatting::splitBlocks(new Box(null, 'inline', ['position' => 'relative'], [new Box(null, 'inline', [], [], 'a'), new Box(null, 'line-break'), new Box(null, 'inline-block', [], [$block, $block])]), $remaining));
    }

    /**
     * Inline boxes of the given style nested in plain ones, each with a text and a forced break.
     *
     * @param array<string, string> $style
     */
    private static function nested(int $depth, array $style): Box
    {
        $box = new Box(null, 'inline', [], [], 'x');
        for ($i = 0; $i < $depth; ++$i) {
            $box = new Box(null, 'inline', $style, [new Box(null, 'inline', [], [], 'a'), new Box(null, 'line-break'), new Box(null, 'inline', [], [$box])]);
        }

        return $box;
    }
}
