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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Html\BoxBuilder;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutBudget;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class PositionedBoxVisualOrderGrowthTest extends TestCase
{
    /**
     * A block-level positioned box in an inline box of a right-to-left line goes below it after the content before it in
     * visual order, which the text after the line resolves: only the first characters of that text are read, however long
     * it is.
     */
    public function testTheTextAfterTheLineOfAPositionedBoxIsReadUpToAFewCharacters()
    {
        $charges = [];
        foreach ([10000, 20000, 40000] as $length) {
            $charges[] = self::charge('<p dir=rtl style="width:200px">abc <span>dhw%s</span><br><b style="display:none">'.str_repeat('x', $length).'</b>efg</p>');
        }

        $this->assertGreaterThan(0, $charges[0]);
        $this->assertSame([$charges[0], $charges[0]], [$charges[1], $charges[2]], json_encode($charges));
    }

    /**
     * The work of a line that puts its positioned boxes in visual order, its characters, leaves and placeholders, counts
     * against the budget before it is done, each step of it at once: it grows as the line, long in text, in positioned
     * boxes or in inline boxes, with the controls of those that isolate their direction.
     */
    #[DataProvider('provideLines')]
    public function testTheWorkOfTheLineOfAPositionedBoxCountsAgainstTheBudgetAndGrowsWithTheLine(string $repeated, string $end)
    {
        $charges = [];
        foreach ([16, 32, 64] as $count) {
            $charges[] = self::charge('<p dir=rtl style="white-space:nowrap">abc <span>'.str_repeat($repeated, $count).$end.'</span></p>');
            $this->assertGreaterThanOrEqual(2 * $count, end($charges));
        }

        $this->assertLessThan(2.5 * $charges[0], $charges[1], json_encode($charges));
        $this->assertLessThan(2.5 * $charges[1], $charges[2], json_encode($charges));
    }

    public function testTheBoxesALineEndsWithAfterADroppedSpaceCountAgainstTheBudgetOfTheNextLineAndGrowWithTheirCount()
    {
        $charges = [];
        foreach ([16, 32, 64] as $count) {
            $charges[] = self::charge('<p dir=rtl style="width:196px">abc <span>'.str_repeat('x', 20).' '.str_repeat('%s', $count).' efg</span></p>');
            $this->assertGreaterThanOrEqual(2 * $count, end($charges));
        }

        $this->assertLessThan(2.5 * $charges[0], $charges[1], json_encode($charges));
        $this->assertLessThan(2.5 * $charges[1], $charges[2], json_encode($charges));
    }

    /**
     * Whether the text before block-level positioned boxes dropped the space it ends with is told by the line breaker,
     * which drops it: nothing of the text is read again, however many spaces it ends with.
     */
    #[DataProvider('provideHolders')]
    public function testTheSpacesThatEndTheTextBeforeBlockLevelPositionedBoxesAreNotReadAgain(string $holder)
    {
        $charges = [];
        foreach ([1, 2, 4] as $scale) {
            $charges[] = self::charge('<p dir=rtl style="width:196px">abc '.str_repeat('x', 20).str_repeat(' ', 2000 * $scale).\sprintf($holder, str_repeat('%s', 25)).' efg</p>');
        }

        $this->assertGreaterThan(0, $charges[0]);
        $this->assertSame([$charges[0], $charges[0]], [$charges[1], $charges[2]], json_encode($charges));
    }

    public static function provideHolders(): iterable
    {
        yield 'block' => ['%s'];
        yield 'inline box' => ['<span>%s</span>'];
    }

    public function testALineLongerThanARunKeepsTheSourceOrderOfItsPositionedBoxes()
    {
        $this->assertLessThan(64, self::charge('<p dir=rtl style="white-space:nowrap">abc <span>'.str_repeat('ab ', intdiv(LayoutBudget::RUN, 3) + 1).'d%s</span></p>'));
    }

    public static function provideLines(): iterable
    {
        yield 'long text' => ['ab ', 'd%s'];
        yield 'many positioned boxes' => ['d%s', ''];
        yield 'many inline boxes' => ['<b>d</b>', 'd%s'];
        yield 'many isolates' => ['<b dir=ltr>d</b>', 'd%s'];
    }

    /**
     * How much more of the budget the layout takes with the positioned box than with a box of the same text not shown.
     */
    private static function charge(string $html): int
    {
        $left = [];
        foreach (['<i style="position:absolute;display:block">Y</i>', '<i style="display:none">Y</i>'] as $box) {
            $engine = new LayoutEngine(new MonospaceTextMeasurer());
            $engine->layout(self::box(str_replace('%s', $box, $html)), 400, 200);
            $left[] = new \ReflectionProperty(LayoutEngine::class, 'budget')->getValue($engine)->inlineFragments;
        }

        return $left[1] - $left[0];
    }

    private static function box(string $body): Box
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body{margin:0;font:16px/20px monospace}p{margin:0;position:relative}</style><body>'.$body);
        $resources = new ResourceCollection(new ResourceLoader());
        $resolver = new StyleResolver($resources);

        return new BoxBuilder($resolver->resolve($document, 400, 200), $resolver, $resources, new \SplObjectStorage(), null, new \SplObjectStorage())->build($document->documentElement);
    }
}
