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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ScrollbarGuessTest extends TestCase
{
    public function testAnOverflowingAutomaticScrollerLaysOutItsContentAboutOnce()
    {
        $work = [];
        foreach (['auto', 'scroll'] as $overflow) {
            $metrics = self::metrics();
            $session = new HtmlRenderer()->createSession('<style>#s{height:100px;overflow-y:'.$overflow.'}p{margin:0;height:20px}</style><div id="s">'.str_repeat('<p>Text</p>', 100).'</div>', new RenderingContext(320, 240, null, null, $metrics));
            $geometry = $session->render()->getScrollGeometry($session->getDocument()->getElementById('s'));
            $this->assertSame(296.0, $geometry->port->width, $overflow);
            $work[$overflow] = $metrics->lengths;
        }

        // A scrollbar known from the start takes one pass; the automatic one stops its first pass after a few paragraphs
        $this->assertLessThan(1.2 * $work['scroll'], $work['auto']);
    }

    #[DataProvider('provideTallPages')]
    public function testATallPageStopsItsPassWithoutTheViewportScrollbarEarly(string $body, bool $sidebar = false)
    {
        $work = [];
        foreach (['auto', 'scroll'] as $overflow) {
            $metrics = self::metrics();
            $session = new HtmlRenderer()->createSession('<style>html{overflow-y:'.$overflow.'}body{margin:0;'.$body.'}p{margin:0;height:20px}</style>'.($sidebar ? '<nav style="width:40px">Menu</nav><main>'.str_repeat('<p>Text</p>', 100).'</main>' : str_repeat('<p>Text</p>', 100)), new RenderingContext(320, 240, null, null, $metrics));
            $this->assertTrue($session->render()->getScrollGeometry($session->getDocument()->documentElement)->verticalBar, $overflow);
            $work[$overflow] = $metrics->lengths;
        }

        // A scrollbar known from the start takes one pass; the automatic one stops its first pass once the items pass the viewport
        $this->assertLessThan(1.2 * $work['scroll'], $work['auto']);
    }

    #[DataProvider('provideItemsAboveWhereTheyAreMeasured')]
    public function testItemsPlacedAboveWhereTheyAreMeasuredGuessNoViewportScrollbar(string $style)
    {
        $work = [];
        foreach (['auto', 'hidden'] as $overflow) {
            $metrics = self::metrics();
            $session = new HtmlRenderer()->createSession('<style>html{overflow-y:'.$overflow.'}body{margin:0}p{margin:0;height:20px}'.$style.'</style><main>'.str_repeat('<p>Text</p>', 100).'</main>', new RenderingContext(320, 240, null, null, $metrics));
            $this->assertFalse($session->render()->getScrollGeometry($session->getDocument()->documentElement)->verticalBar, $overflow);
            $work[$overflow] = $metrics->lengths;
        }

        // Without a pass stopped on a wrong guess, the page takes about the work of one that never guesses
        $this->assertLessThan(1.2 * $work['hidden'], $work['auto']);
    }

    public static function provideItemsAboveWhereTheyAreMeasured(): iterable
    {
        yield 'flex column item pulled up' => ['body{display:flex;flex-direction:column}main{margin-top:-3000px}'];
        yield 'flex row item pulled up' => ['body{display:flex}main{margin-top:-3000px}'];
        yield 'grid item at the end of a fixed row' => ['body{display:grid;grid-template-rows:240px}main{align-self:end}'];
    }

    public static function provideTallPages(): iterable
    {
        yield 'block' => ['display:block'];
        yield 'flex column' => ['display:flex;flex-direction:column'];
        yield 'flex row lines' => ['display:flex;flex-wrap:wrap}p{flex:0 0 100%'];
        yield 'grid' => ['display:grid'];
        yield 'grid of fixed and content rows' => ['display:grid;grid-template-rows:30px auto'];
        yield 'flex row with a sidebar' => ['display:flex', true];
        yield 'grid with a sidebar' => ['display:grid;grid-template-columns:40px 1fr', true];
    }

    #[DataProvider('provideBlocksHoldingText')]
    public function testChildrenHoldingTextGiveTheScrollbarBeforeAnyIsPlaced(string $content)
    {
        $work = [];
        foreach (['auto', 'scroll'] as $overflow) {
            $metrics = self::metrics();
            $session = new HtmlRenderer()->createSession('<style>#s{height:100px;overflow-y:'.$overflow.'}p{margin:0}</style><div id="s">'.$content.'</div>', new RenderingContext(320, 240, null, null, $metrics));
            $session->render();
            $work[$overflow] = $metrics->lengths;
        }

        $this->assertLessThanOrEqual($work['scroll'], $work['auto']);
    }

    public static function provideBlocksHoldingText(): iterable
    {
        yield 'paragraphs' => [str_repeat('<p>Text</p>', 100)];
        yield 'paragraphs with line breaks and controls, after a table' => ['<table><tr><td>One</td></tr></table>'.str_repeat('<p>Text<br>more <input></p>', 100)];
        yield 'paragraphs with links, after a wrapper' => ['<div><p>One</p></div>'.str_repeat('<p>Text and <a href="#">a link</a></p>', 100)];
    }

    public function testChildrenOfShorterLinesThanTheScrollerKeepNoScrollbar()
    {
        $session = new HtmlRenderer()->createSession('<div id="s" style="height:100px;overflow:auto;line-height:20px">'.str_repeat('<p style="margin:0;line-height:2px">x</p>', 10).'</div>', new RenderingContext(320, 240, null, null, self::metrics()));
        $geometry = $session->render()->getScrollGeometry($session->getDocument()->getElementById('s'));

        $this->assertSame(304.0, $geometry->port->width);
        $this->assertSame(0.0, $geometry->maxY);
    }

    public function testAScrollerWhoseContentEndsInsideItKeepsNoScrollbar()
    {
        $session = new HtmlRenderer()->createSession('<div id="s" style="height:100px;overflow:auto"><div style="position:relative;top:-100px;height:160px">A</div><div style="margin-top:-150px">B</div></div>', new RenderingContext(320, 240, null, null, self::metrics()));
        $geometry = $session->render()->getScrollGeometry($session->getDocument()->getElementById('s'));

        $this->assertSame(304.0, $geometry->port->width);
        $this->assertSame(0.0, $geometry->maxY);
    }

    public function testAnAbsolutelyPositionedScrollerGetsItsScrollbar()
    {
        $session = new HtmlRenderer()->createSession('<div style="position:relative;height:300px"><div id="s" style="position:absolute;top:0;left:0;width:200px;height:100px;overflow:auto">'.str_repeat('<p style="margin:0;height:20px">x</p>', 20).'</div></div>', new RenderingContext(320, 240, null, null, self::metrics()));
        $geometry = $session->render()->getScrollGeometry($session->getDocument()->getElementById('s'));

        $this->assertSame(192.0, $geometry->port->width);
        $this->assertSame(300.0, $geometry->maxY);
    }

    #[DataProvider('provideScrollersLaidOutOnce')]
    public function testAScrollerThatMayGrowPastItsChildrenIsNotGuessed(string $html, float $limit)
    {
        $work = [];
        foreach (['auto', 'hidden'] as $overflow) {
            $metrics = self::metrics();
            $session = new HtmlRenderer()->createSession(\sprintf($html, $overflow), new RenderingContext(320, 240, null, null, $metrics));
            $session->render();
            $work[$overflow] = $metrics->lengths;
        }

        // A hidden overflow has no scrollbar, so it always takes a single pass
        $this->assertLessThanOrEqual($limit * $work['hidden'], $work['auto']);
    }

    public static function provideScrollersLaidOutOnce(): iterable
    {
        $paragraphs = str_repeat('<p style="margin:0;height:20px">x</p>', 20);
        yield 'a minimum height' => ['<div style="height:100px;min-height:600px;overflow:%s">'.$paragraphs.'</div>', 1.0];
        yield 'a flexible height' => ['<div style="display:flex;flex-direction:column;height:600px"><div style="height:100px;flex-grow:1;overflow:%s">'.$paragraphs.'</div></div>', 1.0];
        yield 'children of no size' => ['<div style="height:100px;overflow:%s">'.str_repeat('<p style="margin:0;contain:size">x</p>', 20).'</div>', 1.0];
        // The pass stops once the children pass the end padding too
        yield 'an end padding' => ['<div style="height:100px;padding-bottom:80px;overflow:%s">'.str_repeat('<p style="margin:0;height:10px">x</p>', 40).'</div>', 1.6];
    }

    /**
     * Text that fits without the scrollbar may wrap and overflow with it: both states hold, and the one without it was laid out first.
     */
    #[DataProvider('provideContentFittingOnlyWithoutTheScrollbar')]
    public function testContentFittingWithoutTheScrollbarKeepsNone(string $html)
    {
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(320, 240, null, null, self::metrics()));
        $geometry = $session->render()->getScrollGeometry($session->getDocument()->getElementById('s'));

        $this->assertSame(304.0, $geometry->port->width);
        $this->assertSame(0.0, $geometry->maxY);
    }

    public function testAPopoverInsideTheScrollerTakesNoRoomInIt()
    {
        $paragraph = '<p style="margin:0;line-height:16px">'.str_repeat('x', 36).' y</p>';
        $session = new HtmlRenderer()->createSession(
            '<style>#pp:popover-open{position:static}</style><div id="s" style="height:100px;overflow:auto;line-height:20px">'
            .str_repeat($paragraph, 4)
            .'<div><div id="pp" popover style="margin:0;padding:0;border:0;width:auto;height:auto">'
            .'<p style="margin:0">x</p><p style="margin:0">y</p><p style="margin:0">z</p></div></div></div>',
            new RenderingContext(320, 240, null, null, self::metrics()),
        );
        $session->showPopover($session->getDocument()->getElementById('pp'));
        $geometry = $session->render()->getScrollGeometry($session->getDocument()->getElementById('s'));

        $this->assertSame(304.0, $geometry->port->width);
        $this->assertSame(0.0, $geometry->maxY);
    }

    public static function provideContentFittingOnlyWithoutTheScrollbar(): iterable
    {
        $paragraph = '<p style="margin:0;line-height:16px">'.str_repeat('x', 36).' y</p>';
        yield 'lines shorter than those of the scroller' => ['<div id="s" style="height:100px;overflow:auto;line-height:20px">'.str_repeat($paragraph, 6).'</div>'];
        yield 'children contained by their size' => ['<div id="s" style="height:100px;overflow:auto;line-height:20px">'.str_repeat($paragraph, 4).str_repeat('<p style="margin:0;container-type:size">x</p>', 2).'</div>'];
        yield 'children contained by the container shorthand' => ['<div id="s" style="height:100px;overflow:auto;line-height:20px">'.str_repeat($paragraph, 4).str_repeat('<p style="margin:0;container:a / size">x</p>', 2).'</div>'];
        yield 'children of a set height' => ['<div id="s" style="height:100px;overflow:auto;line-height:20px">'.str_repeat($paragraph, 4).str_repeat('<p style="margin:0;height:4px">x</p>', 2).'</div>'];
        yield 'children of a maximum height' => ['<div id="s" style="height:100px;overflow:auto;line-height:20px">'.str_repeat($paragraph, 4).str_repeat('<p style="margin:0;max-height:4px">x</p>', 2).'</div>'];
        yield 'children of a set aspect ratio' => ['<div id="s" style="height:100px;overflow:auto;line-height:20px">'.str_repeat($paragraph, 4).str_repeat('<p style="margin:0;aspect-ratio:100/1;overflow:hidden">x</p>', 2).'</div>'];
        yield 'a sibling of a negative margin' => ['<div id="s" style="height:100px;overflow:auto;line-height:20px">'.str_repeat($paragraph, 4).'<p style="margin:0">x</p><div style="margin-top:-40px"></div><p style="margin:0">x</p></div>'];
        yield 'a block of a negative margin inside a wrapper' => ['<div id="s" style="height:100px;overflow:auto;line-height:20px">'.str_repeat($paragraph, 4).'<div><div style="margin-top:-40px"></div></div>'.str_repeat('<p style="margin:0">x</p>', 2).'</div>'];
        yield 'a block of a negative margin inside a child' => ['<div id="s" style="height:100px;overflow:auto;line-height:20px">'.str_repeat($paragraph, 4).str_repeat('<div>x<div style="margin-top:-30px"></div></div>', 2).'</div>'];
        yield 'children holding only an absolutely positioned inline' => ['<div id="s" style="height:100px;overflow:auto;line-height:20px">'.str_repeat($paragraph, 4).str_repeat('<p style="margin:0"><b><span style="position:absolute">x</span></b></p>', 2).'</div>'];
        yield 'children holding only a floated inline' => ['<div id="s" style="height:100px;overflow:auto;line-height:20px">'.str_repeat($paragraph, 4).str_repeat('<p style="margin:0"><span style="float:left">x</span></p>', 2).'</div>'];
        yield 'blocks side by side in columns' => ['<div id="s" style="height:100px;overflow:auto;line-height:20px">'.str_repeat($paragraph, 4).'<div style="column-count:2;column-gap:0"><p style="margin:0">x</p><p style="margin:0">x</p></div></div>'];
        yield 'a generated block of a negative margin' => ['<style>.n::after{content:"";display:block;margin-bottom:-40px}</style><div id="s" style="height:100px;overflow:auto;line-height:20px">'.str_repeat($paragraph, 4).'<div class="n"><p style="margin:0">x</p></div><p style="margin:0">x</p></div>'];
        yield 'a table of a negative margin' => ['<div id="s" style="height:100px;overflow:auto;line-height:20px">'.str_repeat($paragraph, 4).'<p style="margin:0">x</p><table style="margin-top:-40px"><tr><td></td></tr></table><p style="margin:0">x</p></div>'];
        // Like Chrome, an empty list item has the line of its strut, which a smaller marker does not lower
        yield 'an empty list item of a small marker' => ['<style>li::marker{font-size:2px;line-height:2px}</style><div id="s" style="height:100px;overflow:auto;line-height:20px">'.str_repeat($paragraph, 4).'<ul style="margin:0;padding:0"><li></li></ul></div>'];
        // The end padding extends the overflow from the end of the flow, which a negative margin pulls back above children that reached into it
        yield 'a child in the end padding, then the flow pulled back' => ['<div id="s" style="height:68px;padding-bottom:10px;overflow:auto;line-height:10px">'.str_repeat($paragraph, 4).'<div style="height:10px"></div><div style="margin-top:-30px"></div></div>'];
        yield 'lines in the end padding, then the flow pulled back' => ['<div id="s" style="height:68px;padding-bottom:10px;overflow:auto;line-height:10px">'.str_repeat($paragraph, 4).'<p style="margin:0">x</p><div style="margin-top:-30px"></div></div>'];
        yield 'a child moved back into the scroller' => ['<div id="s" style="height:100px;overflow:auto"><div style="position:relative;top:-100px;height:160px">A</div><div style="margin-top:-150px">'.str_repeat($paragraph, 5).'</div></div>'];
    }

    private static function metrics(): LayoutMetricsInterface
    {
        return new class implements LayoutMetricsInterface {
            public int $lengths = 0;

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                ++$this->lengths;

                return $length;
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0.0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 8.0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
    }
}
