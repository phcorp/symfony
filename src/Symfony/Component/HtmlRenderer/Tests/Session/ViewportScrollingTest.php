<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Session;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Event\WheelEvent;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

final class ViewportScrollingTest extends TestCase
{
    private const TALL = '<style>html,body{margin:0}p{margin:0;height:20px}</style><p id="top">Top</p><div style="height:1000px"></div><p id="bottom">Bottom</p>';

    public function testTheWheelScrollsATallPageAlsoOverTheBareCanvas()
    {
        $session = self::session(self::TALL);
        $root = $session->getDocument()->documentElement;
        $geometry = $session->render()->getScrollGeometry($root);
        $this->assertSame([0.0, 0.0, 200.0, 100.0], [$geometry->port->x, $geometry->port->y, $geometry->port->width, $geometry->port->height]);
        $this->assertSame(940.0, $geometry->maxY);
        $this->assertTrue($session->handleWheel(new WheelEvent(10, 10, 0, 50)));
        $this->assertSame([0.0, 50.0], $session->getScroll($root));
        $this->assertSame(-50.0, $session->render()->getBounds($session->getDocument()->getElementById('top'))[0]->y);

        $session = self::session('<style>html{width:100px}body{margin:0}</style><div style="height:500px"></div>');
        $root = $session->getDocument()->documentElement;
        // Like Chrome, the bare canvas hits the root element
        $this->assertSame($root, $session->render()->getElementAt(150, 10));
        $this->assertTrue($session->handleWheel(new WheelEvent(150, 10, 0, 30)));
        $this->assertSame([0.0, 30.0], $session->getScroll($root));
    }

    public function testNothingIsHitPastTheViewport()
    {
        $session = self::session('<style>html{background:#eee}</style>'.self::TALL);
        $result = $session->render();
        $this->assertNotNull($result->getElementAt(10, 50));
        // The root's box goes on below the viewport, but like elementFromPoint() the hit test ends at its edge
        $this->assertNull($result->getElementAt(10, 150));
        $this->assertNull($result->getElementAt(250, 50));

        // Nor past the viewport of a page that fits, where boxes overflow it with nothing to scroll
        $session = self::session('<div id="fixed" style="position:fixed;right:-50px;bottom:-50px;width:100px;height:100px"></div><a href="#" style="position:absolute;top:-30px;left:-30px;width:100px;height:100px">x</a>');
        $result = $session->render();
        $this->assertSame($session->getDocument()->getElementById('fixed'), $result->getElementAt(190, 90));
        $this->assertNull($result->getElementAt(230, 120));
        $this->assertNull($result->getElementAt(-8, -16));

        // The scrollbar of the viewport is in its gutter, outside the root's box
        $session = self::session(self::TALL, self::metrics());
        $session->handleWheel(new WheelEvent(10, 10, 0, 50));
        $this->assertSame(['element' => $session->getDocument()->documentElement, 'axis' => 'y'], $session->render()->getScrollbarAt(195, 50));

        // The viewport does not scale with the root
        $session = self::session('<style>html{transform:scale(.5);transform-origin:0 0}body{margin:0;width:50px}</style><div style="height:1000px"></div>');
        $this->assertSame($session->getDocument()->documentElement, $session->render()->getElementAt(80, 80));
    }

    public function testPageDownScrollsThePageAndPrefersItToANestedPortThatFits()
    {
        $session = self::session(self::TALL);
        $root = $session->getDocument()->documentElement;
        $this->assertNotFalse($session->handleKey(new KeyboardEvent('PageDown')));
        $offset = $session->getScroll($root)[1];
        $this->assertGreaterThan(50.0, $offset);
        $this->assertLessThan(100.0, $offset);
        $session->handleKey(new KeyboardEvent('PageUp'));
        $this->assertSame([0.0, 0.0], $session->getScroll($root));

        // A page that fits leaves the keys to the first port inside it that can move
        $session = self::session('<div id="box" style="height:50px;overflow:auto"><div style="height:200px"></div></div>');
        $session->handleKey(new KeyboardEvent('PageDown'));
        $this->assertSame([0.0, 0.0], $session->getScroll($session->getDocument()->documentElement));
        $this->assertGreaterThan(0.0, $session->getScroll($session->getDocument()->getElementById('box'))[1]);
    }

    public function testFocusRevealsAControlBelowTheFold()
    {
        $session = self::session(self::TALL.'<button id="go" style="height:20px">Go</button>');
        $button = $session->getDocument()->getElementById('go');
        $session->focus($button);
        $bounds = $session->render()->getBounds($button)[0];
        $this->assertGreaterThanOrEqual(0.0, $bounds->y);
        $this->assertLessThanOrEqual(100.0, $bounds->y + $bounds->height);
        $this->assertGreaterThan(0.0, $session->getScroll($session->getDocument()->documentElement)[1]);
    }

    public function testFixedBoxesAndTopLayersStayWhileStickyOnesStick()
    {
        $session = self::session('<style>html,body{margin:0}</style><header id="fixed" style="position:fixed;top:0;left:0;height:10px;width:50px"></header><div style="height:300px"></div><h2 id="sticky" style="position:sticky;top:0;margin:0;height:10px">Sticky</h2><div style="height:1000px"></div><dialog id="dialog" style="height:20px;padding:0">Dialog</dialog>');
        $document = $session->getDocument();
        $session->showModal($document->getElementById('dialog'));
        $dialogBefore = $session->render()->getBounds($document->getElementById('dialog'))[0];
        $session->scroll($document->documentElement, 0, 500);
        $result = $session->render();
        $this->assertSame([0.0, 500.0], $session->getScroll($document->documentElement));
        $this->assertSame(0.0, $result->getBounds($document->getElementById('fixed'))[0]->y);
        $this->assertSame(0.0, $result->getBounds($document->getElementById('sticky'))[0]->y);
        $this->assertEquals($dialogBefore, $result->getBounds($document->getElementById('dialog'))[0]);
        $session->scroll($document->documentElement, 0, 100);
        $this->assertSame(200.0, $session->render()->getBounds($document->getElementById('sticky'))[0]->y);
    }

    public function testFragmentAndTextNavigationScrollTheViewport()
    {
        $session = self::session(self::TALL);
        $root = $session->getDocument()->documentElement;
        $this->assertTrue($session->navigate('#bottom'));
        $this->assertSame([0.0, 940.0], $session->getScroll($root));
        $this->assertTrue($session->navigate('#top'));
        $this->assertSame([0.0, 0.0], $session->getScroll($root));
        $this->assertTrue($session->navigate(':~:text=Bottom'));
        $this->assertGreaterThan(900.0, $session->getScroll($root)[1]);
    }

    public function testTheRootElementReportsAndSetsTheViewportScroll()
    {
        $session = self::session(self::TALL);
        $root = $session->getDocument()->documentElement;
        $this->assertSame([0.0, 0.0], $session->getScroll($root));
        $session->scroll($root, 0, 300);
        $this->assertSame([0.0, 300.0], $session->getScroll($root));
        $session->scroll($root, 0, 5000);
        $this->assertSame([0.0, 940.0], $session->getScroll($root));
        // The body scrolls nothing of its own
        $this->assertNull($session->render()->getScrollGeometry($session->getDocument()->body));
    }

    public function testHiddenOverflowPropagatedFromTheBodyAllowsOnlyProgrammaticScrolling()
    {
        foreach (['body{overflow:hidden}', 'html{overflow:hidden}', 'html{overflow:clip}'] as $rule) {
            $session = self::session('<style>'.$rule.'</style>'.self::TALL);
            $document = $session->getDocument();
            $root = $document->documentElement;
            $this->assertFalse($session->handleWheel(new WheelEvent(10, 10, 0, 50)), $rule);
            $this->assertFalse($session->handleKey(new KeyboardEvent('PageDown')), $rule);
            $this->assertSame([0.0, 0.0], $session->getScroll($root), $rule);
            $session->scroll($root, 0, 40);
            $this->assertSame([0.0, 40.0], $session->getScroll($root), $rule);
        }
        // The computed values stay those authored, though the body uses visible
        $result = $session->render();
        $this->assertSame('clip', $result->getComputedStyle($root)['overflow-y']);
        $session = self::session('<style>body{overflow:hidden;margin:0}</style><p style="margin:8px 0 0">After</p>');
        $result = $session->render();
        $this->assertSame('hidden', $result->getComputedStyle($session->getDocument()->body)['overflow-y']);
        // A body that used hidden would establish a formatting context and keep the margin of its child inside it
        $this->assertSame(8.0, $result->getBounds($session->getDocument()->body)[0]->y);
    }

    public function testRootScrollTimelinesFollowTheViewport()
    {
        $session = self::session('<style>@keyframes fade{from{opacity:0}to{opacity:1}}html,body{margin:0}#bar{position:fixed;animation:fade linear;animation-timeline:scroll(root)}#nearest{height:20px;animation:fade linear;animation-timeline:scroll()}</style><div id="bar">Bar</div><p id="nearest" style="margin:0">Nearest</p><div style="height:300px"></div>');
        $document = $session->getDocument();
        $this->assertSame('0', $session->render()->getComputedStyle($document->getElementById('bar'))['opacity']);
        $session->scroll($document->documentElement, 0, 55);
        $result = $session->render();
        $this->assertSame('0.25', $result->getComputedStyle($document->getElementById('bar'))['opacity']);
        $this->assertSame('0.25', $result->getComputedStyle($document->getElementById('nearest'))['opacity']);
    }

    public function testAPageThatFitsKeepsTheDisplayListOfAPageWithoutViewportScrolling()
    {
        $session = self::session('<p>Short</p>');
        $result = $session->render();
        $geometry = $result->getScrollGeometry($session->getDocument()->documentElement);
        $this->assertSame([0.0, 0.0], [$geometry->maxX, $geometry->maxY]);
        $this->assertSame(['text'], array_column($result->getDisplayList()->getOperations(), 'type'));
        $this->assertFalse($session->handleWheel(new WheelEvent(10, 10, 0, 50)));
    }

    public function testTheViewportScrollbarTakesItsGutterFromTheInitialContainingBlock()
    {
        $session = self::session(self::TALL.'<div id="fixed" style="position:fixed;top:0;right:0;width:10px;height:10px"></div>', self::metrics());
        $document = $session->getDocument();
        $result = $session->render();
        $geometry = $result->getScrollGeometry($document->documentElement);
        $this->assertSame(190.0, $geometry->port->width);
        $this->assertTrue($geometry->verticalBar);
        $this->assertSame(190.0, $result->getBounds($document->documentElement)[0]->width);
        $this->assertSame(180.0, $result->getBounds($document->getElementById('fixed'))[0]->x);
        $bars = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'scrollbar' === $operation['type']));
        $this->assertCount(1, $bars);
        $this->assertSame('y', $bars[0]['axis']);
        $this->assertSame(190.0, $bars[0]['track']['x']);

        // Without a bar of its own, the viewport still scrolls
        $session = self::session('<style>html{scrollbar-width:none}</style>'.self::TALL, self::metrics());
        $result = $session->render();
        $this->assertSame(200.0, $result->getScrollGeometry($session->getDocument()->documentElement)->port->width);
        $this->assertSame([], array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'scrollbar' === $operation['type']));
        $session->handleWheel(new WheelEvent(10, 10, 0, 50));
        $this->assertSame([0.0, 50.0], $session->getScroll($session->getDocument()->documentElement));

        // A stable gutter is kept on a page that fits, and a short page has no bar
        $session = self::session('<style>html{scrollbar-gutter:stable}</style><p>Short</p>', self::metrics());
        $result = $session->render();
        $this->assertSame(190.0, $result->getBounds($session->getDocument()->documentElement)[0]->width);
        $this->assertSame([], array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'scrollbar' === $operation['type']));
        $session = self::session('<p>Short</p>', self::metrics());
        $this->assertSame(200.0, $session->render()->getBounds($session->getDocument()->documentElement)[0]->width);
    }

    public function testTheViewportScrollbarOfARightToLeftPageIsOnTheLeft()
    {
        $session = self::session('<html dir="rtl">'.self::TALL, self::metrics());
        $document = $session->getDocument();
        $result = $session->render();
        $geometry = $result->getScrollGeometry($document->documentElement);
        $this->assertSame(10.0, $geometry->port->x);
        $this->assertSame(190.0, $geometry->port->width);
        $this->assertSame(10.0, $result->getBounds($document->getElementById('top'))[0]->x);
        $bars = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'scrollbar' === $operation['type']));
        $this->assertCount(1, $bars);
        $this->assertSame(0.0, $bars[0]['track']['x']);
    }

    public function testAnchoredBoxesStayOutOfTheViewportScrollbar()
    {
        $session = self::session(self::TALL.'<span id="a" style="anchor-name:--a">A</span><div id="fixed" style="position:fixed;position-anchor:--a;top:anchor(bottom);right:0;width:10px;height:10px"></div><div id="pushed" style="position:absolute;position-anchor:--a;top:anchor(bottom);left:calc(anchor(left) + 500px);width:30px;height:10px"></div>', self::metrics());
        $document = $session->getDocument();
        $result = $session->render();

        $this->assertSame(180.0, $result->getBounds($document->getElementById('fixed'))[0]->x);
        $this->assertLessThanOrEqual(160.0, $result->getBounds($document->getElementById('pushed'))[0]->x);
    }

    public function testAnchoredBoxesStayOutOfTheViewportScrollbarOfARightToLeftPage()
    {
        $session = self::session(
            '<html dir="rtl">'
            .self::TALL
            .'<span id="a" style="position:fixed;top:30px;left:0;width:20px;anchor-name:--a">A</span>'
            .'<div id="beside" style="position:fixed;position-anchor:--a;top:anchor(top);right:anchor(left);'
            .'width:8px;height:10px"></div>'
            .'<div id="area" style="position:fixed;position-anchor:--a;position-area:center left;width:8px;'
            .'height:10px"></div>',
            self::metrics(),
        );
        $document = $session->getDocument();
        $result = $session->render();

        $this->assertSame(10.0, $result->getBounds($document->getElementById('a'))[0]->x);
        $this->assertGreaterThanOrEqual(10.0, $result->getBounds($document->getElementById('beside'))[0]->x);
        $this->assertGreaterThanOrEqual(10.0, $result->getBounds($document->getElementById('area'))[0]->x);
    }

    private static function session(string $html, ?LayoutMetricsInterface $metrics = null): RenderSession
    {
        return new HtmlRenderer()->createSession('<!DOCTYPE html>'.$html, new RenderingContext(200, 100, null, null, $metrics));
    }

    private static function metrics(): LayoutMetricsInterface
    {
        return new class implements LayoutMetricsInterface {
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
                return 10.0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
    }
}
