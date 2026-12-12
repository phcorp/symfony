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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedRangeContentBoxTest extends TestCase
{
    #[DataProvider('devices')]
    public function testPaddedTrackGeometryAndPhysicalInput(Density $density, float $cellWidth, float $cellHeight)
    {
        $html = '<style>html,body,p{margin:0}input{height:3lh}</style><input id="level" type="range" min="0" max="10" value="5" style="padding: 0 3ch 0 4ch; border: 1px solid">';
        [$tui, $view, $terminal] = $this->mount($html, $density, $cellWidth, $cellHeight);
        try {
            $tui->start();
            $tui->processRender();
            $session = $view->getSession();
            $level = $view->getById('level');
            $source = $view->getDocument()->saveHtml();
            $track = $session->render()->getBounds($level, 'track')[0];
            self::assertSame(5 * $cellWidth, $track->x);
            self::assertSame(8 * $cellWidth, $track->width);
            $screen = new ScreenBuffer(30, 6);
            $screen->write($terminal->consumeOutput());
            self::assertStringContainsString('5', explode("\n", $screen->getScreen())[1]);
            self::assertNotSame($screen->getCells()[1][2]['style'], $screen->getCells()[1][5]['style']);
            $view->getRoot()->handlePointerGesture('down', 1, 5);
            self::assertSame('0', $session->getValue($level));
            self::assertSame($level, $session->getFocusedElement());
            self::assertSame($view->getRoot(), $tui->getFocus());
            $view->getRoot()->handlePointerGesture('move', 1, 13);
            self::assertSame('10', $session->getValue($level));
            $view->getRoot()->handlePointerGesture('move', 1, 3);
            self::assertSame('0', $session->getValue($level));
            self::assertSame($source, $view->getDocument()->saveHtml());
            self::assertSame($level, $view->getById('level'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('devices')]
    public function testCustomUserAgentKeepsTheControlWithoutAnInjectedValueLabel(Density $density, float $cellWidth, float $cellHeight)
    {
        [$tui, $view, $terminal] = $this->mount('<input id="level" type="range" min="0" max="10" value="5" style="width:20ch;height:3lh;padding:0 3ch 0 4ch;border:1px solid">', $density, $cellWidth, $cellHeight, true);
        try {
            $tui->start();
            $tui->processRender();
            $session = $view->getSession();
            $level = $view->getById('level');
            self::assertSame([], $session->render()->getBounds($level, 'after'));
            $track = $session->render()->getBounds($level, 'track')[0];
            self::assertSame([5 * $cellWidth, 11 * $cellWidth], [$track->x, $track->width]);
            $screen = new ScreenBuffer(30, 6);
            $screen->write($terminal->consumeOutput());
            self::assertStringNotContainsString('5', $screen->getScreen());
            $view->getRoot()->handlePointerGesture('down', 1, 5);
            self::assertSame('0', $session->getValue($level));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function devices(): iterable
    {
        foreach (Density::cases() as $density) {
            foreach ([[8.0, 16.0], [8.0, 32.0], [16.0, 32.0]] as [$width, $height]) {
                yield $density->name.' '.$width.'x'.$height => [$density, $width, $height];
            }
        }
    }

    private function mount(string $html, Density $density, float $cellWidth, float $cellHeight, bool $custom = false): array
    {
        $metrics = new TerminalTextMeasurer($cellWidth, $cellHeight);
        $context = $custom ? new RenderingContext(30 * $cellWidth, 6 * $cellHeight, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, $cellHeight), [], '*{box-sizing:border-box}input{display:inline-block}') : null;
        $view = (new HtmlBuilder($context, new HtmlRenderer(), $metrics))->build($html);
        $terminal = new VirtualTerminal(30, 6);
        $tui = new Tui(null, $terminal);
        $view->getRoot()->setDensity($density)->setMediaContext(new MediaContext(30, 6, ColorScheme::Dark, $density, false, false, false, new CellSize($cellWidth, $cellHeight)));
        $view->mount($tui);

        return [$tui, $view, $terminal];
    }
}
