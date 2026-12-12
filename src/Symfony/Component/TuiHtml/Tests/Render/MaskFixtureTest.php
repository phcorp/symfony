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

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\FilesystemResourceLoader;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\CellBuffer;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

#[RequiresPhpExtension('gd')]
final class MaskFixtureTest extends TestCase
{
    public function testOriginalMaskFixtureKeepsItsDiscStrokesAndMissingResourceInBothDensities()
    {
        $directory = __DIR__.'/../Fixtures/Compat';
        $html = file_get_contents($directory.'/css-mask-image.html');
        $red = [255, 0, 0];
        $empty = [null, null];
        $expected = [
            '.disc' => [[[null, $red], [$red, $red], [$red, $red], [null, $red]], [[$red, null], [$red, $red], [$red, $red], [$red, null]]],
            '.chevron' => [[$empty, [null, $red], [null, $red], $empty], [$empty, [$red, null], [$red, null], $empty]],
            '.missing' => [array_fill(0, 4, $empty), array_fill(0, 4, $empty)],
        ];
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                $metrics = new TerminalTextMeasurer(8 * $scale, 16 * $scale);
                $resources = new ResourceLoader(new FilesystemResourceLoader([$directory])->load(...));
                $context = new RenderingContext(480 * $scale, 1280 * $scale, $metrics, $resources, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16 * $scale), [], '');
                $view = (new HtmlBuilder($context, new HtmlRenderer(), $metrics))->build($html);
                $view->getRoot()->setMediaContext(new MediaContext(60, 80, ColorScheme::Dark, $density, false, false, false, new CellSize($metrics->cellWidth, $metrics->cellHeight)))->setDensity($density);
                $document = $view->getDocument();
                $before = $document->saveHtml();
                $terminal = new VirtualTerminal(60, 80);
                $tui = new Tui(null, $terminal);
                try {
                    $view->mount($tui);
                    $tui->setFocus(null);
                    $tui->start();
                    $tui->processRender();
                    $screen = new ScreenBuffer(60, 80);
                    $screen->write($terminal->getOutput());
                    $buffer = new CellBuffer(60, 80, true, true);
                    $buffer->writeAnsiLines(explode("\n", $screen->getStyledScreen()));
                    $result = $view->getSession()->render();
                    foreach ($expected as $selector => $pixels) {
                        $element = $document->querySelector($selector);
                        $bounds = $result->getBounds($element)[0];
                        self::assertSame(32.0 * $scale, $bounds->width);
                        self::assertSame(32.0 * $scale, $bounds->height);
                        $left = (int) floor($bounds->x / $metrics->cellWidth);
                        $top = (int) floor($bounds->y / $metrics->cellHeight);
                        $actual = [];
                        for ($row = 0; $row < 2; ++$row) {
                            $actual[$row] = [];
                            for ($column = 0; $column < 4; ++$column) {
                                $actual[$row][] = $buffer->getPaintedPixels($top + $row, $left + $column);
                            }
                        }
                        self::assertSame($pixels, $actual, $selector.' '.$density->value.' '.$scale);
                    }
                    self::assertSame($before, $document->saveHtml());
                } finally {
                    $view->unmount();
                    $tui->stop();
                }
            }
        }
    }
}
