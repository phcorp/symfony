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

final class PolygonEndpointPhysicalTest extends TestCase
{
    #[DataProvider('devices')]
    public function testOnlyTheInteriorOfTheBandExcludesCells(Density $density, int $cellWidth, int $cellHeight)
    {
        $html = '<style>p{margin:0}</style><div style="float:left;width:6ch;height:6lh;shape-outside:polygon(0 0,6ch 0,6ch 1lh,1ch 1lh,1ch 2lh,6ch 2lh,6ch 6lh,0 6lh)"></div><p>X</p><p>X</p><p>X</p>';
        $view = (new HtmlBuilder(null, new HtmlRenderer(), new TerminalTextMeasurer($cellWidth, $cellHeight)))->build($html);
        $document = $view->getDocument();
        $owner = $document->querySelector('div');
        $source = $document->saveHtml();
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
            self::assertSame([7, 2, 7], array_map(static fn (string $line): int|false => strpos($line, 'X'), \array_slice($lines, 0, 3)));
            self::assertSame($source, $document->saveHtml());
            self::assertSame($owner, $document->querySelector('div'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function devices(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([[8, 16], [8, 32], [16, 32]] as [$width, $height]) {
                yield [$density, $width, $height];
            }
        }
    }
}
