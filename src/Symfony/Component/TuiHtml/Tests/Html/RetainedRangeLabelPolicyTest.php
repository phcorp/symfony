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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedRangeLabelPolicyTest extends TestCase
{
    public function testOriginalValueLabelPressUsesTheNativeRangeDefaultAction()
    {
        foreach (Density::cases() as $density) {
            $html = '<input id="level" type="range" min="0" max="100" value="5">';
            $terminal = new VirtualTerminal(30, 4);
            $tui = new Tui(null, $terminal);
            $view = (new HtmlBuilder())->build('<style>html,body{margin:0}</style>'.$html);
            $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16)));
            $view->mount($tui);
            try {
                $tui->start();
                $tui->processRender();
                $session = $view->getSession();
                $level = $view->getById('level');
                $source = $view->getDocument()->saveHtml();
                $events = [];
                foreach (['input', 'change', 'click'] as $type) {
                    $session->on($type, static function ($event) use (&$events, $type, $session, $level): void { $events[] = [$type, $event->target === $level, $session->getValue($level)]; }, $level);
                }
                $bounds = $session->render()->getBounds($level)[0];
                $this->assertSame(0.0, fmod($bounds->x, 8));
                $this->assertSame(0.0, fmod($bounds->y, 16));
                $this->assertSame(0.0, fmod($bounds->width, 8));
                $row = (int) ($bounds->y / 16);
                $column = (int) (($bounds->x + $bounds->width) / 8) - 1;
                $view->getRoot()->handlePointerGesture('down', $row, $column);
                $this->assertSame('100', $session->getValue($level));
                $this->assertSame($level, $session->getFocusedElement());
                $this->assertSame($view->getRoot(), $tui->getFocus());
                $this->assertSame([['input', true, '100']], $events);
                $view->getRoot()->handlePointerGesture('move', $row, $column);
                $this->assertSame('100', $session->getValue($level));
                $this->assertSame([['input', true, '100']], $events);
                $view->getRoot()->handlePointerGesture('move', $row + 2, (int) ($bounds->x / 8));
                $this->assertSame('0', $session->getValue($level));
                $view->getRoot()->handlePointerGesture('move', $row + 2, $column);
                $this->assertSame('100', $session->getValue($level));
                $this->assertSame([['input', true, '100'], ['input', true, '0'], ['input', true, '100']], $events);
                $view->getRoot()->handlePointerGesture('up', $row, $column);
                $this->assertSame([['input', true, '100'], ['input', true, '0'], ['input', true, '100'], ['change', true, '100'], ['click', true, '100']], $events);
                $this->assertSame($source, $view->getDocument()->saveHtml());
                $this->assertSame($level, $view->getDocument()->getElementById('level'));
            } finally {
                $view->unmount();
                $tui->stop();
            }
        }
    }
}
