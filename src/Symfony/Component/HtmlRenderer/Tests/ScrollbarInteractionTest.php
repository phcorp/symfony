<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\Event\WheelEvent;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ScrollbarInteractionTest extends TestCase
{
    public function testScrollbarTracksAndCornerNeverActivateTheirAnchorOwner()
    {
        foreach ([[76, 8, 'y'], [4, 24, 'x'], [76, 24, 'corner']] as [$x, $y, $axis]) {
            $session = $this->document();
            $result = $session->render();
            $this->assertSame($axis, $result->getScrollbarAt($x, $y)['axis']);
            $session->handlePointer(new PointerEvent('down', $x, $y));
            $session->handlePointer(new PointerEvent('up', $x, $y));
            $this->assertNull($session->getTarget());
            $session->handlePointerAt($x, $y, true);
            $this->assertNull($session->getTarget());
            $session->handlePointer(new PointerEvent('up', $x, $y));
            $this->assertNull($session->getTarget());
        }
        $session = $this->document();
        $session->handlePointer(new PointerEvent('down', 4, 8));
        $session->handlePointer(new PointerEvent('up', 4, 8));
        $this->assertSame('target', $session->getTarget()->id, 'The actual link content still activates.');
    }

    public function testTranslatedAndClippedChromeUsesTheSamePaintWitnessAsContent()
    {
        $session = $this->document('transform:translate(20px,10px)');
        $this->assertSame('y', $session->render()->getScrollbarAt(96, 18)['axis']);
        $session->handlePointerAt(96, 18, true);
        $this->assertNull($session->getTarget());
        $session = $this->document('', '<div style="width:60px;height:32px;overflow:hidden">', '</div>');
        $this->assertNull($session->render()->getScrollbarAt(76, 8));
        $session->handlePointerAt(76, 8, true);
        $this->assertNull($session->getTarget());
    }

    public function testAnOverlayOccludesScrollbarChromeAndReleaseWithoutPressDoesNotClick()
    {
        $session = $this->document('', '', '<button id="overlay" style="position:absolute;left:72px;top:0;width:8px;height:16px;padding:0;border:0;z-index:10">X</button>');
        $overlay = $session->getDocument()->getElementById('overlay');
        $this->assertNull($session->render()->getScrollbarAt(76, 8));
        $this->assertSame($overlay, $session->render()->getElementAt(76, 8));
        $clicks = 0;
        $session->on('click', static function () use (&$clicks): void { ++$clicks; }, $overlay);
        $session->handlePointer(new PointerEvent('up', 76, 8));
        $this->assertSame(0, $clicks);
        $session->handlePointer(new PointerEvent('down', 76, 8));
        $session->handlePointer(new PointerEvent('up', 76, 8));
        $this->assertSame(1, $clicks);
        $this->assertNull($session->getTarget());
    }

    public function testDraggingAThumbScrollsWithThePointerUntilItIsReleased()
    {
        // A 25px thumb travels the 75px left of its track over the 300px the content scrolls: 4px per pixel
        $session = new HtmlRenderer()->createSession('<div id="scroller" style="width:100px;height:100px;overflow:auto"><div style="height:400px"></div></div>', new RenderingContext(300, 200, null, null, self::metrics(), null, [], ''));
        $scroller = $session->getDocument()->getElementById('scroller');
        $this->assertSame([0.0, 0.0], $session->getScroll($scroller));

        $session->handlePointer(new PointerEvent('down', 96, 5));
        $session->handlePointer(new PointerEvent('move', 96, 15));
        $this->assertSame([0.0, 40.0], $session->getScroll($scroller));
        // The drag goes on past the bar
        $session->handlePointer(new PointerEvent('move', 250, 35));
        $this->assertSame([0.0, 120.0], $session->getScroll($scroller));
        $session->handlePointer(new PointerEvent('move', 250, -500));
        $this->assertSame([0.0, 0.0], $session->getScroll($scroller));
        $session->handlePointer(new PointerEvent('move', 250, 35));
        $session->handlePointer(new PointerEvent('up', 250, 35));
        $session->handlePointer(new PointerEvent('move', 96, 5));
        $this->assertSame([0.0, 120.0], $session->getScroll($scroller), 'A released thumb stays.');
    }

    public function testAPressOnATrackPagesTowardThePress()
    {
        $session = new HtmlRenderer()->createSession('<div id="scroller" style="width:100px;height:100px;overflow:auto"><div style="height:400px"></div></div>', new RenderingContext(300, 200, null, null, self::metrics(), null, [], ''));
        $scroller = $session->getDocument()->getElementById('scroller');

        $session->handlePointer(new PointerEvent('down', 96, 95));
        $session->handlePointer(new PointerEvent('up', 96, 95));
        $this->assertSame([0.0, 100.0], $session->getScroll($scroller));
        $session->handlePointer(new PointerEvent('down', 96, 95));
        $session->handlePointer(new PointerEvent('move', 96, 60));
        $session->handlePointer(new PointerEvent('up', 96, 60));
        $this->assertSame([0.0, 200.0], $session->getScroll($scroller), 'A press on the track drags nothing.');
        $session->handlePointer(new PointerEvent('down', 96, 5));
        $session->handlePointer(new PointerEvent('up', 96, 5));
        $this->assertSame([0.0, 100.0], $session->getScroll($scroller));
    }

    public function testDraggingTheThumbOfTheViewportScrollsThePage()
    {
        $session = new HtmlRenderer()->createSession('<style>html{overflow-y:auto}body{margin:0}</style><div style="height:800px"></div>', new RenderingContext(300, 200, null, null, self::metrics(), null, [], ''));
        $root = $session->getDocument()->documentElement;

        // A 50px thumb travels 150px over 600px
        $session->handlePointer(new PointerEvent('down', 296, 10));
        $session->handlePointer(new PointerEvent('move', 296, 20));
        $session->handlePointer(new PointerEvent('up', 296, 20));
        $this->assertSame([0.0, 40.0], $session->getScroll($root));
    }

    public function testAPressOnTheTrackOfASmoothScrollerPagesOnceReleased()
    {
        $session = new HtmlRenderer()->createSession('<div id="scroller" style="width:100px;height:100px;overflow:auto;scroll-behavior:smooth"><div style="height:400px"></div></div>', new RenderingContext(300, 200, null, null, self::metrics(), null, [], ''));
        $scroller = $session->getDocument()->getElementById('scroller');

        $session->handlePointer(new PointerEvent('down', 96, 95));
        $session->handlePointer(new PointerEvent('up', 96, 95));
        $session->advance(5.0);
        $this->assertSame([0.0, 100.0], $session->getScroll($scroller));
    }

    public function testDraggingTheThumbOfATransformedScrollerFollowsItsBar()
    {
        $session = new HtmlRenderer()->createSession('<div id="scroller" style="width:100px;height:100px;overflow:auto;transform:scale(2);transform-origin:0 0"><div style="height:400px"></div></div>', new RenderingContext(300, 300, null, null, self::metrics(), null, [], ''));
        $scroller = $session->getDocument()->getElementById('scroller');

        // 20 pixels on screen are 10 along the bar
        $session->handlePointer(new PointerEvent('down', 192, 10));
        $session->handlePointer(new PointerEvent('move', 192, 30));
        $session->handlePointer(new PointerEvent('up', 192, 30));
        $this->assertSame([0.0, 40.0], $session->getScroll($scroller));
    }

    public function testADragInAFrameEndsWhenItsReleaseDoesNotReachTheFrame()
    {
        $session = new HtmlRenderer()->createSession('<style>body{margin:0}iframe{display:block;border:0;width:100px;height:100px}</style><iframe srcdoc="&lt;style&gt;html{overflow-y:auto}body{margin:0}&lt;/style&gt;&lt;div style=&quot;height:800px&quot;&gt;&lt;/div&gt;"></iframe>', new RenderingContext(300, 200, null, null, self::metrics(), null, [], ''));
        $session->render();
        $session->on('pointerup', static fn ($event) => $event->preventDefault());
        $frame = $session->getDocument()->querySelector('iframe');

        $session->handlePointer(new PointerEvent('down', 96, 5));
        $session->handlePointer(new PointerEvent('move', 96, 15));
        $child = $session->getEmbeddedSession($frame);
        $scroll = static fn (): array => $child->getScroll($child->getDocument()->documentElement);
        $this->assertGreaterThan(0.0, $scroll()[1]);
        $session->handlePointer(new PointerEvent('up', 96, 15));
        $released = $scroll();
        $session->handlePointer(new PointerEvent('move', 50, 60));
        $this->assertSame($released, $scroll());
    }

    public function testADraggedThumbStaysUnderThePointerWhileTheContentGrows()
    {
        $session = new HtmlRenderer()->createSession('<div id="scroller" style="width:100px;height:100px;overflow:auto"><div id="content" style="height:400px"></div></div>', new RenderingContext(300, 200, null, null, self::metrics(), null, [], ''));
        $scroller = $session->getDocument()->getElementById('scroller');

        $session->handlePointer(new PointerEvent('down', 96, 5));
        $session->handlePointer(new PointerEvent('move', 96, 15));
        $this->assertSame([0.0, 40.0], $session->getScroll($scroller));
        $session->getDocument()->getElementById('content')->setAttribute('style', 'height:900px');
        $session->handlePointer(new PointerEvent('move', 96, 16));
        $thumb = $session->render()->getHitWitness(96, 16)['bar']['thumb'];
        $this->assertEqualsWithDelta(11.0, $thumb->y, 0.001, 'The thumb is where the pointer holds it.');
        $this->assertEqualsWithDelta(800 / (100 - 100 * 100 / 900) * 11, $session->getScroll($scroller)[1], 0.001);
    }

    public function testARightToLeftScrollerScrollsOverflowPastItsLeftEdge()
    {
        $session = new HtmlRenderer()->createSession('<div id="scroller" dir="rtl" style="width:100px;height:100px;overflow:auto"><div style="width:400px;height:10px"></div></div>', new RenderingContext(300, 200, null, null, self::metrics(), null, [], ''));
        $scroller = $session->getDocument()->getElementById('scroller');
        $geometry = $session->render()->getScrollGeometry($scroller);
        // As `scrollLeft`, the offset starts at zero, on the right, and goes below it
        $this->assertSame([-300.0, 0.0, 0.0], [$geometry->minX, $geometry->maxX, $geometry->offsetX]);
        $this->assertTrue($geometry->horizontalBar);

        $session->scroll($scroller, -1000.0, 0.0);
        $this->assertSame([-300.0, 0.0], $session->getScroll($scroller));
        $session->handleWheel(new WheelEvent(50, 40, 120.0, 0.0));
        $this->assertSame([-180.0, 0.0], $session->getScroll($scroller));
    }

    public function testARightToLeftPageScrollsOverflowPastItsLeftEdge()
    {
        $session = new HtmlRenderer()->createSession('<html dir="rtl"><style>html{overflow:auto}body{margin:0}</style><div style="width:900px;height:10px"></div>', new RenderingContext(300, 200, null, null, self::metrics(), null, [], ''));
        $root = $session->getDocument()->documentElement;
        $this->assertSame(-600.0, $session->render()->getScrollGeometry($root)->minX);
        $session->scroll($root, -250.0, 0.0);
        $this->assertSame([-250.0, 0.0], $session->getScroll($root));
    }

    public function testTheThumbOfARightToLeftScrollerFollowsThePointer()
    {
        $session = new HtmlRenderer()->createSession('<div id="scroller" dir="rtl" style="width:100px;height:100px;overflow:auto"><div style="width:400px;height:10px"></div></div>', new RenderingContext(300, 200, null, null, self::metrics(), null, [], ''));
        $scroller = $session->getDocument()->getElementById('scroller');
        // The thumb starts on the right, a quarter of the 100px track
        $thumb = $session->render()->getHitWitness(90, 92)['bar']['thumb'];
        $this->assertSame([75.0, 25.0], [$thumb->x, $thumb->width]);

        $session->handlePointer(new PointerEvent('down', 90, 92));
        $session->handlePointer(new PointerEvent('move', 80, 92));
        $session->handlePointer(new PointerEvent('up', 80, 92));
        $this->assertSame([-40.0, 0.0], $session->getScroll($scroller));
        $this->assertSame(65.0, $session->render()->getHitWitness(80, 92)['bar']['thumb']->x);

        $session->handlePointer(new PointerEvent('down', 10, 92));
        $session->handlePointer(new PointerEvent('up', 10, 92));
        $this->assertSame([-140.0, 0.0], $session->getScroll($scroller), 'A press left of the thumb pages left.');
    }

    public function testARightToLeftScrollerDoesNotScrollPastItsRightEdge()
    {
        $context = new RenderingContext(300, 200, null, null, self::metrics(), null, [], '');
        $session = new HtmlRenderer()->createSession('<div id="scroller" dir="rtl" style="width:100px;height:60px;overflow:auto"><div style="width:400px;height:10px;position:relative"><a id="far" href="#" style="position:absolute;left:10px;top:0;width:20px;height:10px">x</a><span style="position:relative;left:50px">y</span></div></div>', $context);
        $scroller = $session->getDocument()->getElementById('scroller');
        // Nothing past the right edge, where the box starts, is in reach
        $this->assertSame(0.0, $session->render()->getScrollGeometry($scroller)->maxX);
    }

    public function testARightToLeftScrollerRevealsItsLeftOverflow()
    {
        $context = new RenderingContext(300, 200, null, null, self::metrics(), null, [], '');
        $session = new HtmlRenderer()->createSession('<div id="scroller" dir="rtl" style="width:100px;height:60px;overflow:auto"><div style="width:400px;height:10px;position:relative"><a id="far" href="#" style="position:absolute;left:10px;top:0;width:20px;height:10px">x</a></div></div>', $context);
        $scroller = $session->getDocument()->getElementById('scroller');
        $session->scrollIntoView($session->getDocument()->getElementById('far'));
        $this->assertSame(-290.0, $session->getScroll($scroller)[0]);

        // Its inline start is its right edge
        $session = new HtmlRenderer()->createSession('<div id="scroller" dir="rtl" style="width:100px;height:60px;overflow:auto"><div style="width:400px;height:10px;position:relative"><a id="mid" href="#" style="position:absolute;left:200px;top:0;width:20px;height:10px">x</a></div></div>', $context);
        $document = $session->getDocument();
        $this->assertSame([-180.0, 0.0], $session->render()->getScrollOffsetToReveal($document->getElementById('mid'), $document->getElementById('scroller'), false, ['start', 'start']));
    }

    public function testARightToLeftScrollerSnapsItsLeftOverflow()
    {
        $context = new RenderingContext(300, 200, null, null, self::metrics(), null, [], '');

        $session = new HtmlRenderer()->createSession('<style>#scroller>div>div{display:inline-block;width:100px;height:10px;scroll-snap-align:start}</style><div id="scroller" dir="rtl" style="width:100px;height:60px;overflow:auto;scroll-snap-type:x mandatory"><div style="width:400px;white-space:nowrap"><div></div><div></div><div></div><div></div></div></div>', $context);
        $scroller = $session->getDocument()->getElementById('scroller');
        $session->scroll($scroller, -130.0, 0.0);
        $this->assertSame(-100.0, $session->getScroll($scroller)[0]);
    }

    public function testTheScrollTimelineOfARightToLeftScrollerStartsAtItsRightEdge()
    {
        $context = new RenderingContext(300, 200, null, null, self::metrics(), null, [], '');

        $session = new HtmlRenderer()->createSession('<style>@keyframes fade{from{opacity:0}to{opacity:1}}#bar{animation:fade linear;animation-timeline:scroll(nearest x)}</style><div id="scroller" dir="rtl" style="width:100px;height:60px;overflow:auto"><div id="bar" style="width:400px;height:10px"></div></div>', $context);
        $scroller = $session->getDocument()->getElementById('scroller');
        $bar = $session->getDocument()->getElementById('bar');
        $this->assertSame('0', $session->render()->getComputedStyle($bar)['opacity']);
        $session->scroll($scroller, -300.0, 0.0);
        $this->assertSame('1', $session->render()->getComputedStyle($bar)['opacity']);
    }

    public function testPressingAThumbPaintedAtARoundedPositionMovesNothing()
    {
        $metrics = new class(self::metrics()) implements LayoutMetricsInterface {
            public function __construct(private readonly LayoutMetricsInterface $inner)
            {
            }

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                // Thumbs are painted on whole cells of 10 pixels
                return str_starts_with($property, 'scrollbar-thumb') ? round($length / 10) * 10 : $length;
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0.0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return $this->inner->scrollbarThickness($vertical, $thin);
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
        $session = new HtmlRenderer()->createSession('<div id="scroller" style="width:100px;height:100px;overflow:auto"><div style="height:400px"></div></div>', new RenderingContext(300, 200, null, null, $metrics, null, [], ''));
        $scroller = $session->getDocument()->getElementById('scroller');
        $session->scroll($scroller, 0.0, 30.0);
        // The thumb is at 7.5, painted at 10
        $this->assertSame(10.0, $session->render()->getHitWitness(96, 12)['bar']['thumb']->y);

        $session->handlePointer(new PointerEvent('down', 96, 12));
        $session->handlePointer(new PointerEvent('move', 93, 12));
        $this->assertSame([0.0, 30.0], $session->getScroll($scroller));
    }

    public function testADraggedThumbFollowsItsTrackWhenTheOtherBarAppears()
    {
        $session = new HtmlRenderer()->createSession('<div id="scroller" style="width:100px;height:100px;overflow:auto"><div id="content" style="width:50px;height:400px"></div></div>', new RenderingContext(300, 200, null, null, self::metrics(), null, [], ''));
        $scroller = $session->getDocument()->getElementById('scroller');
        $session->handlePointer(new PointerEvent('down', 96, 5));
        $session->getDocument()->getElementById('content')->setAttribute('style', 'width:300px;height:400px');
        $session->handlePointer(new PointerEvent('move', 96, 25));
        $this->assertTrue($session->render()->getScrollGeometry($scroller)->horizontalBar);
        $this->assertEqualsWithDelta(20.0, $session->render()->getHitWitness(96, 25)['bar']['thumb']->y, 0.001);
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
                return $vertical ? 8.0 : 16.0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
    }

    private function document(string $extra = '', string $before = '', string $after = '')
    {
        $metrics = self::metrics();

        return new HtmlRenderer()->createSession($before.'<a href="#target" style="display:block;width:80px;height:32px;overflow:scroll;line-height:16px;'.$extra.'">one<br>two<br>three<br>four</a>'.$after.'<p id="target">Target</p>', new RenderingContext(300, 200, null, null, $metrics, null, [], ''));
    }
}
