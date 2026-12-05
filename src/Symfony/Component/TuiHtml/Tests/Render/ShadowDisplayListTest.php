<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class ShadowDisplayListTest extends TestCase
{
    public function testCellQuantizationRetainsVisiblePositiveLengthsAndWholeCellThresholds()
    {
        foreach ([[0.0, 0, 0], [0.01, 1, 0], [0.74, 1, 0], [0.75, 1, 1], [-0.01, 0, 0], [-0.75, -1, -1], [\INF, 10000, 10000], [-\INF, -10000, -10000], [\NAN, 0, 0]] as [$value,$visible,$whole]) {
            self::assertSame($visible, \Symfony\Component\TuiHtml\Internal\CellQuantization::quantize($value));
            self::assertSame($whole, \Symfony\Component\TuiHtml\Internal\CellQuantization::quantize($value, true));
        }
    }

    public function testUnitlessShadowOffsetsUseTheExplicitTerminalMetrics()
    {
        foreach ([\Symfony\Component\TuiHtml\Style\Density::Regular, \Symfony\Component\TuiHtml\Style\Density::Condensed] as $density) {
            $view = new \Symfony\Component\TuiHtml\Html\HtmlBuilder()->build('<style>html,body{margin:0}</style><div style="height:2000;box-shadow:inset -1ch -1 #600"></div>');
            $view->getRoot()->setMediaContext(new \Symfony\Component\TuiHtml\Style\MediaContext(10, 5, \Symfony\Component\TuiHtml\Style\ColorScheme::Dark, $density));
            $lines = $view->getRoot()->render(new \Symfony\Component\Tui\Render\RenderContext(10, 5));
            $shadows = array_values(array_filter($view->getSession()->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'box-shadow' === $operation['type']));
            self::assertNotEmpty($shadows);
            self::assertSame(-8.0, $shadows[0]['layers'][0]['x']);
            self::assertSame(-16.0, $shadows[0]['layers'][0]['y']);
            $screen = new \Symfony\Component\Tui\Terminal\ScreenBuffer(10, 5);
            $screen->write(implode("\r\n", $lines));
            self::assertStringContainsString('48;2;102;0;0', $screen->getCells()[2][9]['style']);
        }
    }

    public function testTransparentTextCastsWholeWideAndCombiningGlyphsWithoutReservingRoom()
    {
        $metrics = new TerminalTextMeasurer();
        $result = new HtmlRenderer()->render('<style>html,body,p{margin:0}p{color:transparent;text-shadow:1ch 1em red}</style><p>á界</p>', new RenderingContext(80, 64, $metrics, null, new TerminalLayoutMetrics($metrics)));
        $lines = new DisplayListRenderer($metrics)->render($result->getDisplayList(), 10, 4);
        self::assertSame('', rtrim(AnsiUtils::stripAnsiCodes($lines[0])));
        self::assertSame(' á界', rtrim(AnsiUtils::stripAnsiCodes($lines[1])));
    }

    public function testOmissionAndExplicitCurrentColorRetainDistinctTerminalApproximation()
    {
        $frames = [];
        $layers = [];
        foreach (['', ' currentColor'] as $color) {
            $metrics = new TerminalTextMeasurer();
            $result = new HtmlRenderer()->render('<style>html,body{margin:0}div{width:16px;height:16px;color:red;box-shadow:1ch 1em'.$color.'}</style><div></div>', new RenderingContext(80, 64, $metrics, null, new TerminalLayoutMetrics($metrics)));
            $shadow = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'box-shadow' === $op['type']))[0];
            $layers[] = $shadow['layers'][0];
            $frames[] = new DisplayListRenderer($metrics)->render($result->getDisplayList(), 10, 4);
        }
        self::assertSame($layers[0]['color'], $layers[1]['color']);
        self::assertTrue($layers[0]['color-omitted']);
        self::assertArrayNotHasKey('color-omitted', $layers[1]);
        self::assertNotSame($frames[0], $frames[1]);
    }

    public function testLogicalVerticalOffsetsMatchActualNativeRowsInBothDensities()
    {
        foreach ([\Symfony\Component\TuiHtml\Style\Density::Regular, \Symfony\Component\TuiHtml\Style\Density::Condensed] as $density) {
            foreach ([2, 3] as $rows) {
                $html = '<style>html,body,p{margin:0}p{line-height:16px;text-shadow:1ch '.$rows.'lh red}</style><p>a</p>';
                $terminal = new \Symfony\Component\Tui\Terminal\VirtualTerminal(10, 6);
                $tui = new \Symfony\Component\Tui\Tui(null, $terminal);
                $view = new \Symfony\Component\TuiHtml\Html\HtmlBuilder()->build($html);
                $view->getRoot()->setMediaContext(new \Symfony\Component\TuiHtml\Style\MediaContext(10, 6, \Symfony\Component\TuiHtml\Style\ColorScheme::Dark, $density));
                $view->mount($tui);
                $tui->start();
                $tui->processRender();
                $screen = new \Symfony\Component\Tui\Terminal\ScreenBuffer(10, 6);
                $screen->write($terminal->consumeOutput());
                $native = explode("\n", $screen->getScreen());
                $paintRow = min(2, $rows);
                self::assertSame(' a', rtrim($native[$paintRow]));
                $metrics = new TerminalTextMeasurer();
                $result = new HtmlRenderer()->render($html, new RenderingContext(80, 96, $metrics, null, new TerminalLayoutMetrics($metrics)));
                $lines = new DisplayListRenderer($metrics, new \Symfony\Component\TuiHtml\Style\MediaContext(10, 6, \Symfony\Component\TuiHtml\Style\ColorScheme::Dark, $density))->render($result->getDisplayList(), 10, 6);
                self::assertSame(rtrim($native[$paintRow]), rtrim(AnsiUtils::stripAnsiCodes($lines[$paintRow])));
                $shadow = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text-shadow' === $op['type']))[0];
                self::assertSame((float) ($rows * 16), $shadow['layers'][0]['y']);
            }
        }
    }

    public function testMountedNativeHostKeepsItsExistingPaintEnvelopeWhileCoreFlowIgnoresShadows()
    {
        $terminal = new \Symfony\Component\Tui\Terminal\VirtualTerminal(20, 8);
        $tui = new \Symfony\Component\Tui\Tui(null, $terminal);
        $host = new \Symfony\Component\Tui\Widget\ContainerWidget();
        $tui->add($host);
        $view = new \Symfony\Component\TuiHtml\Html\HtmlBuilder()->build('<style>p{margin:0;text-shadow:1ch 2lh red}</style><p id="p">a</p>');
        $view->mount($tui, $host);
        $after = new \Symfony\Component\Tui\Widget\TextWidget('SIBLING');
        $host->add($after);
        $tui->start();
        $tui->processRender();
        self::assertSame(3, $tui->getRenderer()->getWidgetRect($after)->row);
        self::assertSame(16.0, $view->getSession()->render()->getBounds($view->getById('p'))[0]->height);
        $screen = new \Symfony\Component\Tui\Terminal\ScreenBuffer(20, 8);
        $screen->write($terminal->consumeOutput());
        $frame = array_map('rtrim', explode("\n", $screen->getScreen()));
        self::assertSame(['a', '', ' a', 'SIBLING'], \array_slice($frame, 0, 4));
        $metrics = new TerminalTextMeasurer();
        $result = new HtmlRenderer()->render('<style>html,body,p{margin:0}#a{text-shadow:1ch 2lh red}</style><p id="a">a</p><p id="b">b</p>', new RenderingContext(80, 96, $metrics, null, new TerminalLayoutMetrics($metrics)));
        self::assertSame(16.0, $result->getBounds($result->getDocument()->getElementById('b'))[0]->y);
    }

    public function testPositiveSubcellTextOffsetsUseTheExistingVisibleCellPolicy()
    {
        $metrics = new TerminalTextMeasurer();
        $result = new HtmlRenderer()->render('<style>html,body,p{margin:0}p{text-shadow:.1ch .1lh red}</style><p>a</p>', new RenderingContext(80, 64, $metrics, null, new TerminalLayoutMetrics($metrics)));
        $lines = new DisplayListRenderer($metrics)->render($result->getDisplayList(), 10, 4);
        self::assertSame(' a', rtrim(AnsiUtils::stripAnsiCodes($lines[1])));
        self::assertSame(1, \Symfony\Component\TuiHtml\Internal\CellQuantization::quantize(.1));
    }
}
