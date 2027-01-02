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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class TerminalMarginBoxTest extends TestCase
{
    #[DataProvider('provideFrames')]
    public function testFixedWidthKeepsItsUsedSizeWhileMarginsShareTheRoundedEnvelope(string $css, string $expected, float $expectedWidth, Density $density)
    {
        $view = (new HtmlBuilder())->build('<div style="display:flex"><div id="x" style="'.$css.'">X</div><span>Y</span></div>');
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));
        $lines = $view->getRoot()->render(new RenderContext(30, 4));
        $this->assertSame($expected, rtrim(AnsiUtils::stripAnsiCodes($lines[0])));
        $this->assertSame($expectedWidth, $view->getSession()->render()->getBounds($view->getById('x'))[0]->width);
    }

    public function testExistingDistributionCannotKeepTheAlreadyConstrainedWidth()
    {
        $metrics = new TerminalLayoutMetrics();
        $this->assertSame(104.0, $metrics->constrainLength(107, 'width', false));
        $this->assertSame([0.0, 0.0], $metrics->distribute([1.0, 1.0], false));
        $this->assertSame([112.0, 0.0, 0.0], $metrics->distribute([107.0, 1.0, 1.0], false));
        $this->assertSame([8.0, 0.0], $metrics->constrainMarginBox(107, 104, [1.0, 1.0], [8.0, 8.0], false));
    }

    public function testMarginAllocationUsesCellCountsAndPreservesSideCaps()
    {
        foreach ([[8.0, 16.0], [8.0, 32.0], [6.0, 13.0], [12.0, 24.0]] as [$width, $height]) {
            $metrics = new TerminalLayoutMetrics(new TerminalTextMeasurer($width, $height));
            $this->assertSame([$width, 0.0], $metrics->constrainMarginBox(2.5 * $width, 3 * $width, [.5 * $width, .5 * $width], [$width, $width], false));
            $this->assertSame([0.0, 0.0], $metrics->constrainMarginBox(2.5 * $width, 3 * $width, [.49 * $width, .01 * $width], [$width, $width], false));
            $this->assertSame([0.0, $width], $metrics->constrainMarginBox(2 * $width, 2 * $width, [.1 * $width, 1.9 * $width], [0.0, $width], false));
            $this->assertSame([0.0, $width], $metrics->constrainMarginBox(2 * $width, 2 * $width, [1.9 * $width, .1 * $width], [0.0, $width], false));
            $this->assertSame([$height, $height], $metrics->constrainMarginBox(2.5 * $height, 3 * $height, [.5 * $height, .5 * $height], [$height, $height], true));
        }
    }

    public function testPercentageFloatsThatFitSideBySideStillFitOnceRoundedToCells()
    {
        // 20% + 5% + 70% + 5% of 58 columns: each part rounded on its own would take 12 + 3 + 41 + 3 = 59
        $view = (new HtmlBuilder())->build('<div style="width:58ch"><div id="a" style="float:left;width:20%">AA AA AA AA AA</div><div id="b" style="float:left;width:70%;margin:0 5%">BBBB BBBB BBBB BBBB BBBB BBBB BBBB BBBB BBBB BBBB</div></div>');
        $lines = $view->getRoot()->render(new RenderContext(60, 4));
        $this->assertSame(['AA AA AA AA    BBBB BBBB BBBB BBBB BBBB BBBB BBBB BBBB', 'AA             BBBB BBBB'], \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), \array_slice($lines, 0, 2)));
        $bounds = $view->getSession()->render();
        $a = $bounds->getBounds($view->getById('a'))[0];
        $b = $bounds->getBounds($view->getById('b'))[0];
        $this->assertSame($a->y, $b->y);
        $cell = (new TerminalTextMeasurer())->cellWidth;
        $this->assertSame([12.0, 15.0, 41.0], [$a->width / $cell, $b->x / $cell, $b->width / $cell]);
    }

    public function testFloatMarginBoxKeepsWholeCellsOfItsUnconstrainedSize()
    {
        $metrics = new TerminalLayoutMetrics();
        $cell = (new TerminalTextMeasurer())->cellWidth;
        $this->assertSame(46 * $cell, $metrics->constrainLength(46.4 * $cell, 'float-margin-box', false));
        $this->assertSame(12 * $cell, $metrics->constrainLength(12 * $cell - 1e-9, 'float-margin-box', false));
        $this->assertSame(0.0, $metrics->constrainLength(-$cell, 'float-margin-box', false));
    }

    public static function provideFrames(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([
                ['width:1.25rem;margin-inline:.25rem', ' X  Y', 24.0],
                ['width:10px;margin:3px 2px 6px', ' XY', 8.0],
                ['width:107px;margin:1px', ' X            Y', 104.0],
                ['width:2ch;margin:0 1ch;margin-left:2ch', '  X  Y', 16.0],
                ['width:100px;max-width:10px;margin-inline:6px', ' X Y', 8.0],
                ['width:2px;min-width:10px;margin-inline:6px', ' X Y', 8.0],
            ] as $index => [$css, $expected, $width]) {
                yield $density->value.' '.$index => [$css, $expected, $width, $density];
            }
        }
    }
}
