<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedRangePointerTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testRangePointerCaptureClampsAndReleasesWithoutChangingItsSource(Density $density, bool $commitNewValue)
    {
        $tui = new Tui(null, new VirtualTerminal(50, 4));
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<p>Intro</p><input id="level" type="range" min="0" max="10" value="5"><input id="off" type="range" min="0" max="10" value="5" disabled>');
        $widget = $view->getRoot();
        $widget->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $session = $view->getSession();
            $level = $view->getById('level');
            $source = $view->getDocument()->saveHtml();
            $inputs = $changes = [];
            $session->on('input', static function ($event) use ($session, &$inputs): void { $inputs[] = $session->getValue($event->target); });
            $session->on('change', static function ($event) use ($session, &$changes): void { $changes[] = $session->getValue($event->target); });
            $track = $session->render()->getBounds($level, 'track')[0];
            $row = (int) floor($track->y / 16);
            $first = (int) floor($track->x / 8);
            $last = (int) floor(($track->x + $track->width - 1) / 8);
            $middle = intdiv($first + $last, 2);
            $this->assertSame($level, $view->getElementAt($row, $first));
            $widget->handlePointerGesture('down', $row, $first);
            $this->assertSame('0', $session->getValue($level));
            $this->assertSame($level, $session->getFocusedElement());
            $this->assertSame($widget, $tui->getFocus());
            $widget->handlePointerGesture('move', $row + 2, $last);
            $this->assertSame('10', $session->getValue($level));
            $widget->handlePointerGesture('move', $row, $first + 200);
            $this->assertSame('10', $session->getValue($level));
            $widget->handlePointerGesture('move', $row, $middle);
            $this->assertEqualsWithDelta(5.0, (float) $session->getValue($level), 1.0);
            $this->assertSame(['0', '10', $session->getValue($level)], $inputs);
            $widget->handlePointerGesture('up', $row, $middle);
            $value = $session->getValue($level);
            $widget->handlePointerGesture('move', $row, $first);
            $this->assertSame($value, $session->getValue($level));
            $expectedInputs = ['0', '10', $value];
            $expectedChanges = [];
            if ($commitNewValue) {
                $widget->handlePointerGesture('down', $row, $middle);
                $widget->handlePointerGesture('move', $row, $last);
                $widget->handlePointerGesture('up', $row, $last);
                $value = '10';
                $expectedInputs[] = $value;
                $expectedChanges[] = $value;
                $this->assertSame($value, $session->getValue($level));
            }
            $off = $view->getById('off');
            $bounds = $session->render()->getBounds($off)[0];
            $offRow = (int) floor($bounds->y / 16);
            $offColumn = (int) floor($bounds->x / 8);
            $widget->handlePointerGesture('down', $offRow, $offColumn);
            $widget->handlePointerGesture('move', $offRow, $offColumn + 1);
            $this->assertSame('5', $session->getValue($off));
            $this->assertNull($session->getFocusedElement());
            $this->assertSame($widget, $tui->getFocus());
            $widget->handlePointerGesture('up', $offRow, $offColumn + 1);
            $widget->handlePointerGesture('down', 0, 1);
            $widget->handlePointerGesture('move', 0, 3);
            $this->assertSame($value, $session->getValue($level));
            $this->assertSame('5', $session->getValue($off));
            $this->assertSame($expectedInputs, $inputs);
            $this->assertSame($expectedChanges, $changes);
            $this->assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            yield $density->value.' return to start' => [$density, false];
            yield $density->value.' commit changed value' => [$density, true];
        }
    }
}
