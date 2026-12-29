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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedRangePointerCoreTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testCaptureInputAndCommitFollowTheSameNativeRangeAcrossTheViewport(float $width, float $height, float $dpr, bool $commitNewValue)
    {
        $session = (new HtmlRenderer())->createSession('<p>Intro</p><input id="level" type="range" min="0" max="10" value="5"><input id="off" type="range" min="0" max="10" value="5" disabled>', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $level = $document->getElementById('level');
        $inputs = $changes = [];
        $session->on('input', static function ($event) use ($session, &$inputs): void { $inputs[] = [$event->target, $session->getValue($event->target)]; });
        $session->on('change', static function ($event) use ($session, &$changes): void { $changes[] = [$event->target, $session->getValue($event->target)]; });
        $track = $session->render()->getBounds($level, 'track')[0];
        $y = $track->y + $track->height / 2;
        $session->handlePointer(new PointerEvent('down', $track->x, $y));
        $this->assertSame('0', $session->getValue($level));
        $this->assertSame($level, $session->getFocusedElement());
        $session->handlePointer(new PointerEvent('move', $track->x + $track->width, $y + 100.5));
        $this->assertSame('10', $session->getValue($level));
        $session->handlePointer(new PointerEvent('move', $track->x + $track->width + 200.5, $y));
        $this->assertSame('10', $session->getValue($level));
        $middle = $track->x + $track->width / 2;
        $session->handlePointer(new PointerEvent('move', $middle, $y));
        $this->assertSame('5', $session->getValue($level));
        $session->handlePointer(new PointerEvent('up', $middle, $y));
        $session->handlePointer(new PointerEvent('move', $track->x, $y));
        $this->assertSame('5', $session->getValue($level));
        $expectedInputs = [[$level, '0'], [$level, '10'], [$level, '5']];
        $expectedChanges = [];
        if ($commitNewValue) {
            $session->handlePointer(new PointerEvent('down', $middle, $y));
            $session->handlePointer(new PointerEvent('move', $track->x + $track->width, $y));
            $session->handlePointer(new PointerEvent('up', $track->x + $track->width, $y));
            $expectedInputs[] = [$level, '10'];
            $expectedChanges[] = [$level, '10'];
        }
        $off = $document->getElementById('off');
        $bounds = $session->render()->getBounds($off)[0];
        $session->handlePointer(new PointerEvent('down', $bounds->x + 1, $bounds->y + 1));
        $session->handlePointer(new PointerEvent('move', $bounds->x + $bounds->width, $bounds->y + 1));
        $session->handlePointer(new PointerEvent('up', $bounds->x + $bounds->width, $bounds->y + 1));
        $this->assertSame('5', $session->getValue($off));
        $this->assertNull($session->getFocusedElement());
        $this->assertSame($commitNewValue ? '10' : '5', $session->getValue($level));
        $this->assertSame($expectedInputs, $inputs);
        $this->assertSame($expectedChanges, $changes);
        $this->assertSame($source, $document->saveHtml());
    }

    public static function profiles(): iterable
    {
        foreach ([[390.0, 844.0], [768.0, 1024.0], [1440.0, 900.0]] as [$width, $height]) {
            foreach ([1.0, 2.0] as $dpr) {
                foreach ([false, true] as $commit) {
                    yield $width.' '.$dpr.' '.($commit ? 'changed' : 'restored') => [$width, $height, $dpr, $commit];
                }
            }
        }
    }
}
