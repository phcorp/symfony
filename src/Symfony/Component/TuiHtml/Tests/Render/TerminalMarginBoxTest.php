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
        $view->getRoot()->setMediaContext(new MediaContext())->setDensity($density);
        $lines = $view->getRoot()->render(new RenderContext(30, 4));
        self::assertSame($expected, rtrim(AnsiUtils::stripAnsiCodes($lines[0])));
        self::assertSame($expectedWidth, $view->getSession()->render()->getBounds($view->getById('x'))[0]->width);
    }

    public function testExistingDistributionCannotKeepTheAlreadyConstrainedWidth()
    {
        $metrics = new TerminalLayoutMetrics();
        self::assertSame(104.0, $metrics->constrainLength(107, 'width', false));
        self::assertSame([0.0, 0.0], $metrics->distribute([1.0, 1.0], false));
        self::assertSame([112.0, 0.0, 0.0], $metrics->distribute([107.0, 1.0, 1.0], false));
        self::assertSame([8.0, 0.0], $metrics->constrainMarginBox(107, 104, [1.0, 1.0], [8.0, 8.0], false));
    }

    public function testMarginAllocationUsesCellCountsAndPreservesSideCaps()
    {
        foreach ([[8.0, 16.0], [8.0, 32.0], [6.0, 13.0], [12.0, 24.0]] as [$width, $height]) {
            $metrics = new TerminalLayoutMetrics(new TerminalTextMeasurer($width, $height));
            self::assertSame([$width, 0.0], $metrics->constrainMarginBox(2.5 * $width, 3 * $width, [.5 * $width, .5 * $width], [$width, $width], false));
            self::assertSame([0.0, 0.0], $metrics->constrainMarginBox(2.5 * $width, 3 * $width, [.49 * $width, .01 * $width], [$width, $width], false));
            self::assertSame([0.0, $width], $metrics->constrainMarginBox(2 * $width, 2 * $width, [.1 * $width, 1.9 * $width], [0.0, $width], false));
            self::assertSame([0.0, $width], $metrics->constrainMarginBox(2 * $width, 2 * $width, [1.9 * $width, .1 * $width], [0.0, $width], false));
            self::assertSame([$height, $height], $metrics->constrainMarginBox(2.5 * $height, 3 * $height, [.5 * $height, .5 * $height], [$height, $height], true));
        }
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
