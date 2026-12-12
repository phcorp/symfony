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

final class ShapeFitPhysicalTest extends TestCase
{
    #[DataProvider('devicesAndShapes')]
    public function testUnbreakableWordRetainsItsExistingWholeRowOpportunity(Density $density, int $cellWidth, int $cellHeight, string $shape, int $row, int $column)
    {
        if (str_starts_with($shape, 'url(') && !\function_exists('imagecreatefromstring')) {
            self::markTestSkipped('GD is not installed.');
        }
        $html = '<style>p{margin:0}</style><div style="float:left;width:12ch;height:6lh;shape-outside:'.$shape.'"></div><p>ABCDEFGHIJKL</p>';
        $view = (new HtmlBuilder(null, new HtmlRenderer(), new TerminalTextMeasurer($cellWidth, $cellHeight)))->build($html);
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $owner = $document->querySelector('div');
        $view->getRoot()->setMediaContext(new MediaContext(16, 12, ColorScheme::Dark, $density, false, false));
        $terminal = new VirtualTerminal(16, 12);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(16, 12);
            $screen->write($terminal->consumeOutput());
            $lines = explode("\n", $screen->getScreen());
            self::assertSame(str_repeat(' ', $column).'ABCDEFGHIJKL', rtrim($lines[$row]));
            self::assertSame(1, substr_count($screen->getScreen(), 'ABCDEFGHIJKL'));
            self::assertSame($source, $document->saveHtml());
            self::assertSame($owner, $document->querySelector('div'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function devicesAndShapes(): iterable
    {
        $image = 'url(data:image/png;base64,'.base64_encode(file_get_contents(__DIR__.'/../Fixtures/shape-fit-triangle.png')).')';
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([[8, 16], [8, 32], [16, 32]] as [$width, $height]) {
                foreach ([['circle(50% at 0 0)', 3, 0], ['polygon(0 0,100% 0,0 100%)', 5, 3], ['inset(0 0 50% 0)', 3, 0], [$image, 5, 4]] as [$shape, $row, $column]) {
                    yield [$density, $width, $height, $shape, $row, $column];
                }
            }
        }
    }
}
