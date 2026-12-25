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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class SmoothScrollTest extends TestCase
{
    #[DataProvider('provideOffsets')]
    public function testRequestedOffsetIsIndependentOfExplicitlyAdvancedUsedOffset(bool $horizontal, float $time, string $claim, float|bool $expected)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><div id="box" style="width:10px;height:4px;overflow:auto;scroll-behavior:smooth"><div style="width:40px;height:40px;background:red"></div></div>', new RenderingContext(100, 100));
        $box = $session->getDocument()->getElementById('box');
        $events = [];
        $session->on('scroll', static function ($event) use (&$events, $box): void { if ($event->target === $box) { $events[] = $event->data; } });
        $session->render();
        $session->scroll($box, $horizontal ? 20 : 0, $horizontal ? 0 : 20);
        $this->assertSame([['x' => $horizontal ? 20.0 : 0.0, 'y' => $horizontal ? 0.0 : 20.0]], $events);
        $session->advance($time);
        $geometry = $session->render()->getScrollGeometry($box);
        $this->assertNotNull($geometry);
        $this->assertSame([$geometry->offsetX, $geometry->offsetY], $session->getScroll($box));
        $this->assertCount(1, $events);
        $actual = match ($claim) {
            'requested' => $events[0][$horizontal ? 'x' : 'y'],
            'used' => $horizontal ? $geometry->offsetX : $geometry->offsetY,
            'active' => $session->isAnimating(),
        };
        $this->assertSame($expected, $actual);
    }

    public function testReducedMotionKeepsAnImmediateUsedOffset()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><div id="box" style="width:10px;height:4px;overflow:auto;scroll-behavior:smooth"><div style="width:40px;height:40px"></div></div>', new RenderingContext(100, 100, null, null, null, null, ['prefers-reduced-motion' => 'reduce']));
        $box = $session->getDocument()->getElementById('box');
        $session->render();
        $session->scroll($box, 20, 20);
        $this->assertSame([20.0, 20.0], $session->getScroll($box));
        $this->assertSame(20.0, $session->render()->getScrollGeometry($box)->offsetX);
        $this->assertSame(20.0, $session->render()->getScrollGeometry($box)->offsetY);
        $this->assertFalse($session->isAnimating());
    }

    public static function provideOffsets(): iterable
    {
        foreach ([false, true] as $horizontal) {
            foreach ([0.0, .075, .175] as $time) {
                foreach (['requested' => 20.0, 'used' => 0.0 === $time ? 0.0 : ($time < .15 ? 15.0 : 20.0), 'active' => $time < .15] as $claim => $expected) {
                    yield ($horizontal ? 'x' : 'y').' '.$time.' '.$claim => [$horizontal, $time, $claim, $expected];
                }
            }
        }
    }
}
