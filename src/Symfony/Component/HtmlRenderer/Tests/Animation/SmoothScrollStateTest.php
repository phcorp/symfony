<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Animation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\WheelEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class SmoothScrollStateTest extends TestCase
{
    public function testSnapDestinationIsSelectedBeforeInterpolationAndFinalization()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>#box{height:16px;overflow:auto;scroll-snap-type:y mandatory;scroll-behavior:smooth}.item{height:32px;scroll-snap-align:start}</style><div id="box"><div class="item" id="a">A</div><div class="item" id="b">B</div><div class="item" id="c">C</div></div>', new RenderingContext(200, 200));
        $box = $session->getDocument()->getElementById('box');
        $events = [];
        $session->on('scroll', static function ($event) use (&$events): void { $events[] = $event->data; });
        $session->scroll($box, 0, 20);
        foreach ([[0.0, 0.0, ['a']], [.075, 24.0, []], [.1, 32.0, ['b']]] as [$elapsed, $used, $snapped]) {
            $session->advance($elapsed);
            $geometry = $session->render()->getScrollGeometry($box);
            $this->assertSame([0.0, $used], $session->getScroll($box));
            $this->assertSame($snapped, \array_map(static fn ($element): string => $element->id, $geometry->snapped['y'] ?? []));
        }
        $this->assertSame([['x' => 0.0, 'y' => 20.0]], $events);
        $this->assertFalse($session->isAnimating());
        $session->render();
        $this->assertSame([0.0, 32.0], $session->getScroll($box));
    }

    public function testRepeatedTargetDoesNotRestartAndARequestAtUsedOffsetCancels()
    {
        [$session, $box] = self::session();
        $events = [];
        $session->on('scroll', static function ($event) use (&$events): void { $events[] = $event->data; });
        $session->scroll($box, 20, 0);
        $session->advance(.075);
        $this->assertSame([15.0, 0.0], $session->getScroll($box));
        $session->scroll($box, 20, 0);
        $session->advance(.1);
        $this->assertSame([20.0, 0.0], $session->getScroll($box));
        $this->assertCount(1, $events);
        $session->scroll($box, 0, 0);
        $session->advance(.075);
        $used = $session->getScroll($box);
        $this->assertEqualsWithDelta(5.0, $used[0], .000000000001);
        $this->assertSame(0.0, $used[1]);
        $session->scroll($box, $used[0], 0);
        $this->assertFalse($session->isAnimating());
        $session->advance(1);
        $this->assertSame($used, $session->getScroll($box));
        $this->assertSame(['x' => $used[0], 'y' => 0.0], $events[2]);
    }

    public function testRequestListenersObserveUsedOffsetsAndCanReplaceTheRequest()
    {
        [$session, $box] = self::session();
        $events = [];
        $session->on('scroll', static function ($event) use ($session, $box, &$events): void {
            $events[] = [$event->data, $session->getScroll($box)];
            if (20.0 === $event->data['x']) {
                $session->scroll($box, 10, 0);
            }
        });
        $session->scroll($box, 20, 0);
        $this->assertSame([[['x' => 20.0, 'y' => 0.0], [0.0, 0.0]], [['x' => 10.0, 'y' => 0.0], [0.0, 0.0]]], $events);
        $session->advance(.075);
        $this->assertSame([7.5, 0.0], $session->getScroll($box));
        $session->advance(.1);
        $this->assertSame([10.0, 0.0], $session->getScroll($box));
        $this->assertFalse($session->isAnimating());
    }

    public function testAcceptedWheelCancelsEvenWhenItsTargetMatchesTheOldDestination()
    {
        [$session, $box] = self::session();
        $session->scroll($box, 20, 0);
        $session->advance(.075);
        $port = $session->render()->getScrollGeometry($box)->port;
        $this->assertTrue($session->handleWheel(new WheelEvent($port->x + 1, $port->y + 1, 5, 0)));
        $this->assertSame([20.0, 0.0], $session->getScroll($box));
        $this->assertFalse($session->isAnimating());
        $session->advance(.1);
        $this->assertSame([20.0, 0.0], $session->getScroll($box));
    }

    public function testPreventedWheelDoesNotCancelThePendingRequest()
    {
        [$session, $box] = self::session();
        $session->scroll($box, 20, 0);
        $session->advance(.075);
        $port = $session->render()->getScrollGeometry($box)->port;
        $session->on('wheel', static function ($event): void { $event->preventDefault(); });
        $this->assertFalse($session->handleWheel(new WheelEvent($port->x + 1, $port->y + 1, 5, 0)));
        $this->assertSame([15.0, 0.0], $session->getScroll($box));
        $this->assertTrue($session->isAnimating());
        $session->advance(.1);
        $this->assertSame([20.0, 0.0], $session->getScroll($box));
    }

    public function testContextAndSourceRangeChangesFinishThroughFreshClamping()
    {
        foreach ([false, true] as $reduced) {
            [$session, $box] = self::session();
            $session->scroll($box, 20, 0);
            $session->advance(.075);
            $session->setContext(new RenderingContext(400, 200, null, null, null, null, ['prefers-reduced-motion' => $reduced ? 'reduce' : 'no-preference']));
            $this->assertSame([20.0, 0.0], $session->getScroll($box));
            $this->assertFalse($session->isAnimating());
        }
        [$session, $box] = self::session();
        $session->scroll($box, 200, 0);
        $session->advance(.075);
        $session->getDocument()->getElementById('content')->setAttribute('style', 'width:110px;height:16px');
        $this->assertSame([10.0, 0.0], $session->getScroll($box));
        $this->assertFalse($session->isAnimating());
    }

    public function testDetachStopsActivityWithoutChangingTheDetachedTargetContract()
    {
        [$session, $box] = self::session();
        $session->scroll($box, 20, 0);
        $box->remove();
        $this->assertFalse($session->isAnimating());
        $this->expectException(\InvalidArgumentException::class);
        $session->getScroll($box);
    }

    public function testStickyAndScrollTimelineObserveTheInterpolatedGeometry()
    {
        $session = (new HtmlRenderer())->createSession(
            '<!doctype html><style>@keyframes fade{from{opacity:0}to{opacity:1}}html,body{margin:0}'
            .'#box{height:80px;overflow:auto;scroll-behavior:smooth}#sticky{position:sticky;top:0;height:16px}'
            .'#meter{height:16px;animation:fade 1s linear both;animation-timeline:scroll(nearest y)}</style>'
            .'<div id="box"><div id="sticky">Sticky</div><div style="height:304px"></div>'
            .'<div id="meter">Meter</div><div style="height:320px"></div></div>',
            new RenderingContext(300, 300),
        );
        $document = $session->getDocument();
        $box = $document->getElementById('box');
        $maximum = $session->render()->getScrollGeometry($box)->maxY;
        $session->scroll($box, 0, 320);
        $session->advance(.075);
        $result = $session->render();
        $geometry = $result->getScrollGeometry($box);
        $this->assertSame(240.0, $geometry->offsetY);
        $this->assertSame($maximum, $geometry->maxY);
        $this->assertSame($geometry->port->y, $result->getBounds($document->getElementById('sticky'))[0]->y);
        $this->assertEqualsWithDelta(240 / $maximum, (float) $result->getComputedStyle($document->getElementById('meter'))['opacity'], .000000001);
    }

    public function testFractionalSamplesAndTheirCompletedStorageIgnorePhpPrecision()
    {
        $precision = \ini_get('precision');
        ini_set('precision', '3');
        try {
            [$session, $box] = self::session();
            $target = .123456789012345;
            $session->scroll($box, $target, 0);
            $session->advance(.075);
            $this->assertSame([$target * .75, 0.0], $session->getScroll($box));
            $session->advance(.1);
            $this->assertSame([$target, 0.0], $session->getScroll($box));
            $session->advance(1);
            $this->assertSame([$target, 0.0], $session->getScroll($box));
        } finally {
            ini_set('precision', $precision);
        }
    }

    public function testAuthoredTransportNamesDoNotBecomeAnimationState()
    {
        [$session, $box] = self::session();
        $box->setAttribute('style', 'scroll-behavior:auto;--html-scroll-progress:.5;--html-scroll-from-x:200');
        $session->scroll($box, 20, 0);
        $this->assertSame([20.0, 0.0], $session->getScroll($box));
        $this->assertFalse($session->isAnimating());
        $this->assertSame('.5', $session->render()->getComputedStyle($box)['--html-scroll-progress']);
    }

    public function testEmbeddedMotionUsesExistingParentAdvanceAndOwnership()
    {
        $child = '<!doctype html><style>#box{width:100px;height:40px;overflow:auto;scroll-behavior:smooth}</style><div id="box"><div style="width:400px;height:16px">Content</div></div>';
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><iframe width="200" height="100"></iframe>');
        $frame = $document->querySelector('iframe');
        $frame->setAttribute('srcdoc', $child);
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(300, 200));
        $session->render();
        $embedded = $session->getEmbeddedSession($frame);
        $this->assertNotNull($embedded);
        $box = $embedded->getDocument()->getElementById('box');
        $embedded->scroll($box, 20, 0);
        $this->assertTrue($session->isAnimating());
        $session->advance(.075);
        $this->assertSame([15.0, 0.0], $embedded->getScroll($box));
        $session->advance(.1);
        $this->assertSame([20.0, 0.0], $embedded->getScroll($box));
        $this->assertFalse($session->isAnimating());
        $embedded->scroll($box, 0, 0);
        $frame->remove();
        $session->render();
        $this->assertFalse($session->isAnimating());
        $this->assertNull($session->getEmbeddedSession($frame));
    }

    public function testSnapStopAndProximityKeepTheExistingSelectionRules()
    {
        foreach ([['mandatory', 'always', 80.0, 24.0, 32.0], ['proximity', 'normal', 20.0, 15.0, 20.0]] as [$mode, $stop, $requested, $half, $end]) {
            $session = (new HtmlRenderer())->createSession('<!doctype html><style>#box{height:16px;overflow:auto;scroll-snap-type:y '.$mode.';scroll-behavior:smooth}.item{height:32px;scroll-snap-align:start}#b{scroll-snap-stop:'.$stop.'}</style><div id="box"><div class="item">A</div><div class="item" id="b">B</div><div class="item">C</div></div>', new RenderingContext(200, 200));
            $box = $session->getDocument()->getElementById('box');
            $session->scroll($box, 0, $requested);
            $session->advance(.075);
            $this->assertSame([0.0, $half], $session->getScroll($box));
            $session->advance(.1);
            $this->assertSame([0.0, $end], $session->getScroll($box));
            $this->assertFalse($session->isAnimating());
        }
    }

    public function testStableProvidersRetainFlowDuringChangingProgress()
    {
        $texts = [];
        $metrics = new class($texts) implements \Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface {
            public function __construct(private array &$texts)
            {
            }

            public function measure(string $text, \Symfony\Component\HtmlRenderer\Font\FontStyle $font): \Symfony\Component\HtmlRenderer\Font\TextMetrics
            {
                $this->texts[] = $text;

                return (new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer())->measure($text, $font);
            }
        };
        $session = (new HtmlRenderer())->createSession(
            '<!doctype html><style>#box{height:16px;overflow:auto;scroll-snap-type:y mandatory;'
            .'scroll-behavior:smooth}.item{height:32px;scroll-snap-align:start}</style><div id="box">'
            .'<div class="item">A</div><div class="item">B</div><div class="item">C</div></div>',
            new RenderingContext(200, 200, $metrics, null, null, null, [], null, [], null, null, null, false, true),
        );
        $box = $session->getDocument()->getElementById('box');
        $session->scroll($box, 0, 20);
        $session->render();
        $this->assertContains('A', $texts);
        foreach ([[.075, 24.0], [.1, 32.0]] as [$elapsed, $used]) {
            $texts = [];
            $session->advance($elapsed);
            $this->assertSame([0.0, $used], $session->getScroll($box));
            foreach (['A', 'B', 'C'] as $text) {
                $this->assertNotContains($text, $texts, 'The existing stable-provider flow path must not repeat paragraph measurement.');
            }
        }
    }

    public function testUnstableProvidersStillRefreshBetweenFrames()
    {
        $ratio = .5;
        $metrics = new class($ratio) implements \Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface {
            public function __construct(private float &$ratio)
            {
            }

            public function measure(string $text, \Symfony\Component\HtmlRenderer\Font\FontStyle $font): \Symfony\Component\HtmlRenderer\Font\TextMetrics
            {
                return (new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer($this->ratio))->measure($text, $font);
            }
        };
        $session = (new HtmlRenderer())->createSession('<!doctype html><div id="box" style="width:100px;height:40px;overflow:auto;white-space:nowrap;scroll-behavior:smooth"><span id="text">abcdefghijklmnopqrstuvwxyzabcd</span></div>', new RenderingContext(500, 200, $metrics));
        $box = $session->getDocument()->getElementById('box');
        $text = $session->getDocument()->getElementById('text')->firstChild;
        $session->scroll($box, 100, 0);
        $session->render();
        $ratio = 1.0;
        $session->advance(.075);
        $result = $session->render();
        $this->assertSame([75.0, 0.0], $session->getScroll($box));
        $this->assertSame(480.0, $result->getBounds($text)[0]->width);
    }

    private static function session(): array
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>#box{width:100px;height:40px;overflow:auto;scroll-behavior:smooth}#content{width:400px;height:16px;background:red}</style><div id="box"><div id="content"></div></div>', new RenderingContext(500, 200));

        return [$session, $session->getDocument()->getElementById('box')];
    }
}
