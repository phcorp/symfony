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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class ShapeMarginPhysicalTest extends TestCase
{
    #[DataProvider('devices')]
    public function testOriginalPositivePolygonMarginProfileThroughNativeMount(Density $density, int $width, int $height)
    {
        $lines = $this->screen('<style>p{margin:0;text-align:right}</style><div id="float" style="float:right;width:6ch;height:3lh;shape-outside:polygon(100% 0,100% 100%,0 100%);shape-margin:1ch"></div><p>X</p><p>X</p><p>X</p>', $density, $width, $height);
        $profile = [];
        foreach (\array_slice($lines, 0, 3) as $line) {
            $column = strpos($line, 'X');
            self::assertNotFalse($column);
            $profile[] = 16 - $column - 1 - 1;
        }
        self::assertSame([4, 6, 6], $profile);
    }

    #[DataProvider('devices')]
    public function testZeroRadiusMarginUsesMeasuredBrowserGrowth(Density $density, int $width, int $height)
    {
        $lines = $this->screen('<style>p{margin:0}</style><div id="float" style="float:left;width:6ch;height:4lh;shape-outside:ellipse(0 1.5ch at 0 50%);shape-margin:1ch"></div><p>X</p><p>X</p><p>X</p><p>X</p>', $density, $width, $height);
        $positions = [];
        foreach (\array_slice($lines, 0, 4) as $line) {
            $column = strpos($line, 'X');
            self::assertNotFalse($column);
            $positions[] = $column;
        }
        self::assertSame(32 === $height && 8 === $width ? [0, 2, 2, 0] : [2, 2, 2, 2], $positions);
    }

    public static function devices(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([[8, 16], [8, 32], [16, 32]] as [$width,$height]) {
                yield [$density, $width, $height];
            }
        }
    }

    private function screen(string $html, Density $density, int $width, int $height): array
    {
        $metrics = new TerminalTextMeasurer($width, $height);
        $view = (new HtmlBuilder(null, new HtmlRenderer(), $metrics))->build($html);
        $source = $view->getDocument()->saveHtml();
        $owner = $view->getDocument()->getElementById('float');
        $view->getRoot()->setMediaContext(new MediaContext(16, 12, ColorScheme::Dark, $density, false, false));
        $terminal = new VirtualTerminal(16, 12);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $tui->start();
        $tui->processRender();
        $screen = new ScreenBuffer(16, 12);
        $screen->write($terminal->consumeOutput());
        self::assertSame($source, $view->getDocument()->saveHtml());
        self::assertSame($owner, $view->getDocument()->getElementById('float'));

        return explode("\n", $screen->getScreen());
    }
}
