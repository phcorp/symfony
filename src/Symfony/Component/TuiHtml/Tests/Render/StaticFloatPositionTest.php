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

final class StaticFloatPositionTest extends TestCase
{
    #[DataProvider('sourceOrders')]
    public function testNativeFramePlacesTheSourceOwnedAbsoluteInlineAfterItsFloatPrefix(string $children, int $column, Density $density, int $cellWidth, int $cellHeight)
    {
        $html = '<style>*{box-sizing:border-box}#owner{position:relative;width:20ch;height:4lh;border:1px solid}#a{float:left;width:5ch;height:1lh}#b{float:left;width:4ch;height:1lh;background:blue}#p{position:absolute;width:1ch;height:1lh;background:red}</style><div id="owner">'.$children.'</div>';
        $view = (new HtmlBuilder(null, new HtmlRenderer(), new TerminalTextMeasurer($cellWidth, $cellHeight)))->build($html);
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $owner = $document->getElementById('p');
        $view->getRoot()->setMediaContext(new MediaContext(24, 10, ColorScheme::Dark, $density, false, false));
        $terminal = new VirtualTerminal(24, 10);
        $tui = new Tui(null, $terminal);
        try {
            $view->mount($tui);
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(24, 10);
            $screen->write($terminal->consumeOutput());
            self::assertSame('X', $screen->getCells()[1][$column]['char']);
            self::assertStringContainsString('48;2;255;0;0', $screen->getCells()[1][$column]['style']);
            self::assertSame(1, substr_count($screen->getScreen(), 'X'));
            self::assertSame($source, $document->saveHtml());
            self::assertSame($owner, $document->getElementById('p'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function sourceOrders(): iterable
    {
        $a = '<span id="a"></span>';
        $b = '<span id="b"></span>';
        $p = '<span id="p">X</span>';
        foreach ([[$p.$a.$b, 1], [$a.$p.$b, 7], [$a.$b.$p, 12]] as [$children, $column]) {
            foreach ([Density::Regular, Density::Condensed] as $density) {
                foreach ([[8, 16], [8, 32], [16, 32]] as [$width, $height]) {
                    yield [$children, $column, $density, $width, $height];
                }
            }
        }
    }
}
