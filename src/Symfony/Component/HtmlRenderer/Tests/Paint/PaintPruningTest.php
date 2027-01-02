<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Paint;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Paint\PaintOrder;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class PaintPruningTest extends TestCase
{
    #[DataProvider('provideDocuments')]
    public function testLeavingOutClippedSubtreesPaintsTheSameOperations(string $body, float $scroll)
    {
        $pruned = self::render($body, '', $scroll);
        // An ellipsis on the root, where nothing overflows, keeps every step
        $kept = self::render($body, 'html{text-overflow:ellipsis}', $scroll);

        $this->assertNotEmpty(self::pruned($pruned));
        $this->assertSame([], self::pruned($kept));
        $this->assertEquals($kept->getDisplayList()->getOperations(), $pruned->getDisplayList()->getOperations());
    }

    public function testAnEllipsisAddedAboveRetainedSubtreesKeepsTheirSteps()
    {
        $html = '<!doctype html><style>body{margin:0}#s{height:32px;overflow:hidden}p{margin:0}.t{text-overflow:ellipsis}</style><div id="s">'.str_repeat('<p>text</p>', 20).'</div>';
        $session = (new HtmlRenderer())->createSession(\Dom\HTMLDocument::createFromString($html), new RenderingContext(200, 100));
        $scroller = $session->getDocument()->getElementById('s');
        $first = $session->render();
        $paragraphs = self::fragmentOf($first->getLayout(), $scroller)->children;
        $session->getDocument()->documentElement->setAttribute('class', 't');
        $second = $session->render();

        $this->assertNotEmpty(self::pruned($first));
        $this->assertSame($paragraphs[19], self::fragmentOf($second->getLayout(), $scroller)->children[19]);
        // The summaries of the paragraphs left out before do not hold under an ellipsis
        $this->assertSame([], self::pruned($second));
    }

    public function testScrollingLeavesTheContentOutOfViewUnbuilt()
    {
        $session = (new HtmlRenderer())->createSession('<div id="s" style="height:40px;overflow:auto">'.str_repeat('<p style="margin:0">text</p>', 200).'</div>', new RenderingContext(200, 100));
        $scroller = $session->getDocument()->getElementById('s');
        $session->render();
        $session->scroll($scroller, 0, 1000);
        $result = $session->render();
        $class = new \ReflectionClass(Fragment::class);
        $children = self::fragmentOf($result->getLayout(), $scroller)->children;

        // Painting reads the order of each child, but not what it holds
        $unbuilt = static fn (Fragment $paragraph): bool => array_all($paragraph->children, static fn (Fragment $child): bool => $class->isUninitializedLazyObject($child));

        $this->assertCount(200, $children);
        $this->assertNotEmpty($children[0]->children);
        $this->assertTrue($unbuilt($children[0]));
        $this->assertTrue($unbuilt($children[199]));
        // Only the paragraphs in view, and those whose glyphs could reach into it, are built to be painted
        $built = \count(array_filter($children, static fn (Fragment $paragraph): bool => !$unbuilt($paragraph)));
        $this->assertGreaterThan(0, $built);
        $this->assertLessThan(10, $built);
    }

    public function testTheResultKeepsThePrunedPaintOrderItWasPaintedFrom()
    {
        $session = (new HtmlRenderer())->createSession('<div id="s" style="height:40px;overflow:auto">'.str_repeat('<p style="margin:0">text</p>', 200).'</div>', new RenderingContext(200, 100));
        $session->render();
        $session->scroll($session->getDocument()->getElementById('s'), 0, 1000);
        $result = $session->render();

        $steps = $result->getPaintedSteps();
        $this->assertNotEmpty(array_filter($steps, static fn (array $step): bool => 'pruned' === $step['type']));
        $this->assertEquals(PaintOrder::build($result->getLayout(), true), $steps);
    }

    public function testScrollFramesLeaveNoCyclesForTheGarbageCollector()
    {
        $enabled = gc_enabled();
        gc_disable();
        try {
            $session = (new HtmlRenderer())->createSession('<div id="s" style="height:40px;overflow:auto">'.str_repeat('<p style="margin:0">text</p>', 200).'</div>', new RenderingContext(200, 100));
            $scroller = $session->getDocument()->getElementById('s');
            $session->render();
            $session->scroll($scroller, 0, 1000);
            $session->render();
            gc_collect_cycles();
            $session->scroll($scroller, 0, 500);
            $session->render();
            $session->scroll($scroller, 0, 0);
            $session->render();

            // Garbage freed by reference counting alone never waits for a collection, which scans every object alive
            $this->assertLessThan(10, gc_collect_cycles());
        } finally {
            if ($enabled) {
                gc_enable();
            }
        }
    }

    public function testStickyBoxesLeaveTheSubtreesWithoutThemUnbuilt()
    {
        $session = (new HtmlRenderer())->createSession('<div id="s" style="height:40px;overflow:auto"><h2 id="h" style="position:sticky;top:0;margin:0;height:10px">h</h2>'.str_repeat('<p style="margin:0">text</p>', 200).'</div>', new RenderingContext(200, 100));
        $scroller = $session->getDocument()->getElementById('s');
        $session->render();
        $session->scroll($scroller, 0, 1000);
        $result = $session->render();
        $children = self::fragmentOf($result->getLayout(), $scroller)->children;

        $this->assertTrue(array_all($children[200]->children, static fn (Fragment $child): bool => (new \ReflectionClass(Fragment::class))->isUninitializedLazyObject($child)));
        // Stuck at the top of the scroller
        $this->assertSame($result->getBounds($scroller)[0]->y, $result->getBounds($session->getDocument()->getElementById('h'))[0]->y);
    }

    public function testMarqueesLeaveTheSubtreesWithoutThemUnbuilt()
    {
        $session = (new HtmlRenderer())->createSession('<marquee>news</marquee><div id="s" style="height:40px;overflow:auto">'.str_repeat('<p style="margin:0">text</p>', 200).'</div>', new RenderingContext(200, 100));
        $scroller = $session->getDocument()->getElementById('s');
        $session->render();
        $session->scroll($scroller, 0, 1000);
        $session->render();
        $session->scroll($scroller, 0, 1200);
        $children = self::fragmentOf($session->render()->getLayout(), $scroller)->children;

        $this->assertTrue(array_all($children[0]->children, static fn (Fragment $child): bool => (new \ReflectionClass(Fragment::class))->isUninitializedLazyObject($child)));
    }

    public function testFocusingRevealsALinkWithoutBuildingTheContentOutOfView()
    {
        $session = (new HtmlRenderer())->createSession('<div id="s" style="height:40px;overflow:auto">'.implode('', \array_map(static fn (int $i): string => '<p style="margin:0" id="p'.$i.'"><a href="#">link '.$i.'</a></p>', range(0, 199))).'</div>', new RenderingContext(200, 100));
        $document = $session->getDocument();
        $scroller = $document->getElementById('s');
        $session->render();
        $session->scroll($scroller, 0, 1000);
        $unbuilt = static fn (RenderingResult $result, int $index): bool => array_all(self::fragmentOf($result->getLayout(), $scroller)->children[$index]->children, static fn (Fragment $child): bool => (new \ReflectionClass(Fragment::class))->isUninitializedLazyObject($child));
        $scrolled = $session->render();
        $link = $document->querySelector('#p120 a');
        $session->focus($link);
        $result = $session->render();

        $this->assertSame($link, $session->getFocusedElement());
        // Neither the frame the reveal started from nor the one it scrolled to built what is out of view
        $this->assertTrue($unbuilt($scrolled, 199));
        $this->assertTrue($unbuilt($result, 199));
        $this->assertTrue($unbuilt($result, 0));

        $this->assertTrue($session->focusNext());

        $this->assertSame($document->querySelector('#p121 a'), $session->getFocusedElement());
        $this->assertTrue($unbuilt($result, 0));
        $this->assertTrue($unbuilt($session->render(), 0));
        // The line of the first link was revealed at the bottom edge of the scroll port
        $port = $result->getScrollGeometry($scroller)->port;
        $bounds = $result->getBounds($link->parentNode)[0];
        $this->assertGreaterThanOrEqual($port->y, $bounds->y);
        $this->assertEqualsWithDelta($port->y + $port->height, $bounds->y + $bounds->height, 1e-6);
    }

    public function testTheOffsetToRevealAnElementOutOfViewLeavesTheContentOutOfViewUnbuilt()
    {
        $session = (new HtmlRenderer())->createSession('<div id="s" style="height:40px;overflow:auto">'.implode('', \array_map(static fn (int $i): string => '<p style="margin:0;height:10px" id="p'.$i.'">text</p>', range(0, 199))).'</div>', new RenderingContext(200, 100));
        $document = $session->getDocument();
        $scroller = $document->getElementById('s');
        $session->render();
        $session->scroll($scroller, 0, 1000);
        $result = $session->render();

        // Paragraph 120 ends 1210px below the top of the content: the port of 40px shows it last at an offset of 1170px
        $this->assertSame(1170.0, $result->getScrollOffsetToReveal($document->getElementById('p120'), $scroller)[1] ?? null);
        $this->assertTrue(array_all(self::fragmentOf($result->getLayout(), $scroller)->children[199]->children, static fn (Fragment $child): bool => (new \ReflectionClass(Fragment::class))->isUninitializedLazyObject($child)));
    }

    public function testBoundsAfterAScrollLeaveTheContentOutOfViewUnbuilt()
    {
        $session = (new HtmlRenderer())->createSession('<div id="s" style="height:40px;overflow:auto">'.implode('', \array_map(static fn (int $i): string => '<p style="margin:0;height:10px" id="p'.$i.'"><b>text</b></p>', range(0, 199))).'</div>', new RenderingContext(200, 100));
        $document = $session->getDocument();
        $scroller = $document->getElementById('s');
        $session->render();
        $session->scroll($scroller, 0, 1000);
        $result = $session->render();
        $port = $result->getScrollGeometry($scroller)->port;

        // Paragraph 150 starts 1500px below the top of the content, 500px below the port scrolled by 1000px
        $this->assertSame($port->y + 500, $result->getBounds($document->getElementById('p150'))[0]->y);
        // The box of its text spans the 16px content area of the font, in the middle of its 19.203125px line
        $this->assertSame($port->y + 500 + 1.6015625, $result->getBounds($document->querySelector('#p150 b'))[0]->y);
        $this->assertTrue(array_all(self::fragmentOf($result->getLayout(), $scroller)->children[199]->children, static fn (Fragment $child): bool => (new \ReflectionClass(Fragment::class))->isUninitializedLazyObject($child)));
    }

    public function testTextWhoseHitBoxReachesIntoAClipIsKept()
    {
        // The font sets the box that hit testing finds the text in 55px above its line, into the clip
        $text = new Fragment(null, new Rect(0, 60, 10, 10), ['display' => 'inline', 'font-size' => '16', 'line-height' => '10', '-renderer-text-hit-top' => '-55', '-renderer-text-hit-height' => '80'], 'x');
        $root = new Fragment(null, new Rect(0, 0, 100, 20), ['overflow' => 'hidden'], null, [new Fragment(null, new Rect(0, 60, 100, 10), [], null, [$text])]);

        $this->assertNotEmpty(array_filter(PaintOrder::build($root, true), static fn (array $step): bool => 'content' === $step['type'] && $text === $step['fragment']));
    }

    public function testTextPositionsAfterAScrollLeaveTheContentOutOfViewUnbuilt()
    {
        $session = (new HtmlRenderer())->createSession('<div id="s" style="height:40px;overflow:auto">'.implode('', \array_map(static fn (int $i): string => '<p style="margin:0;height:10px">'.(100 === $i ? '<input id="i" value="text">' : 'text').'</p>', range(0, 199))).'</div>', new RenderingContext(200, 100));
        $document = $session->getDocument();
        $scroller = $document->getElementById('s');
        $session->render();
        $session->scroll($scroller, 0, 1000);
        $result = $session->render();
        $port = $result->getScrollGeometry($scroller)->port;

        // Past the end of the value of the input in paragraph 100, the first in view
        $this->assertSame(4, $result->getTextPosition($document->getElementById('i'), $port->x + 100, $port->y + 5));
        $this->assertTrue(array_all(self::fragmentOf($result->getLayout(), $scroller)->children[199]->children, static fn (Fragment $child): bool => (new \ReflectionClass(Fragment::class))->isUninitializedLazyObject($child)));
    }

    public function testHitTestingLeavesTheContentOutOfViewUnbuilt()
    {
        $session = (new HtmlRenderer())->createSession('<div id="s" style="height:40px;overflow:auto">'.implode('', \array_map(static fn (int $i): string => '<p style="margin:0" id="p'.$i.'">text '.$i.'</p>', range(0, 199))).'</div>', new RenderingContext(200, 100));
        $document = $session->getDocument();
        $scroller = $document->getElementById('s');
        $session->render();
        $session->scroll($scroller, 0, 1000);
        $result = $session->render();
        $port = $result->getScrollGeometry($scroller)->port;
        $hit = $result->getElementAt($port->x + 2, $port->y + 2);
        $children = self::fragmentOf($result->getLayout(), $scroller)->children;

        $this->assertSame('p', $hit?->localName);
        $this->assertSame($hit, $result->getHitWitness($port->x + 2, $port->y + 2)['element'] ?? null);
        $this->assertTrue(array_all($children[199]->children, static fn (Fragment $child): bool => (new \ReflectionClass(Fragment::class))->isUninitializedLazyObject($child)));
    }

    public function testLeavingOutScrolledSubtreesPaintsTheSameOperationsAtTheEdgeOfAClip()
    {
        // Moved by the scroll offset, the summary of the last section ends a rounding error away from the top of the clip
        $body =
            '<div id="s" style="height:37px;overflow:auto;padding:13px">'
            .'<p style="margin:0;line-height:20px">word 13</p><p style="margin:0;line-height:16px">x</p>'
            .'<blockquote style="font-size:4px">ab cd eflonger text that wraps at some width maybe</blockquote>'
            .'<div><section style="display:grid"><ul><li><pre><a href="#">link</a>'
            .'<span style="display:block">long long long long long long </span></pre></li></ul>'
            .'<section style="margin-top:-12px">word word</section></section></div></div>';
        $render = static function (string $style) use ($body): RenderingResult {
            $session = (new HtmlRenderer())->createSession('<style>'.$style.'</style>'.$body, new RenderingContext(240, 160));
            $session->render();
            $session->scroll($session->getDocument()->getElementById('s'), 0, 70);

            return $session->render();
        };
        $pruned = $render('');

        $this->assertNotEmpty(self::pruned($pruned));
        $this->assertEquals($render('html{text-overflow:ellipsis}')->getDisplayList()->getOperations(), $pruned->getDisplayList()->getOperations());
    }

    public static function provideDocuments(): iterable
    {
        $paragraphs = static fn (int $from, int $to): string => implode('', \array_map(static fn (int $i): string => '<p>P '.$i.'</p>', range($from, $to)));

        yield 'paragraphs below the view' => [$paragraphs(1, 20), 0.0];
        // Glyphs reach past the boxes of the lines next to the view
        yield 'paragraphs on both sides of the view' => [$paragraphs(1, 20), 64.0];
        // The clip of the box after the paragraphs is pushed again after their steps
        yield 'a clipped box after paragraphs above the view' => [$paragraphs(1, 6).'<div class="h"><div>inside</div></div>'.$paragraphs(7, 9), 96.0];
        yield 'an outline outside the view' => [$paragraphs(1, 6).'<p><span style="outline:1px solid red">P 7</span></p>', 0.0];
        yield 'a clip inside paragraphs below the view' => [$paragraphs(1, 3).'<div class="h"><p>P 4</p></div>'.$paragraphs(5, 9), 0.0];
        // Only the subtree of an ellipsis keeps its steps
        yield 'an ellipsis above paragraphs below the view' => ['<p class="e">abcdefghijkl</p>'.$paragraphs(1, 20), 0.0];
        // The marker follows the step before the layer of the positioned text, which takes the place of the last paragraphs
        yield 'an ellipsis marker after paragraphs below the view' => ['<p class="e">abc<span style="position:relative">defghijkl</span></p>'.$paragraphs(1, 20), 0.0];
    }

    /**
     * Finds the fragment of an element without reading the fragments below it.
     */
    private static function fragmentOf(Fragment $fragment, \Dom\Element $element): ?Fragment
    {
        if ($fragment->node === $element) {
            return $fragment;
        }
        foreach ($fragment->children as $child) {
            if (null !== $found = self::fragmentOf($child, $element)) {
                return $found;
            }
        }

        return null;
    }

    private static function pruned(RenderingResult $result): array
    {
        return array_filter(PaintOrder::build($result->getLayout(), true), static fn (array $step): bool => 'pruned' === $step['type']);
    }

    private static function render(string $body, string $style, float $scroll): RenderingResult
    {
        $html = '<!doctype html><style>body{margin:0}#s{height:32px;overflow:hidden}p{margin:0}.h{overflow:hidden;height:16px}.e{width:40px;overflow:hidden;white-space:nowrap;text-overflow:ellipsis}'.$style.'</style><div id="s">'.$body.'</div>';
        $session = (new HtmlRenderer())->createSession(\Dom\HTMLDocument::createFromString($html), new RenderingContext(200, 100));
        $session->render();
        $session->scroll($session->getDocument()->getElementById('s'), 0, $scroll);

        return $session->render();
    }
}
