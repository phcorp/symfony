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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class FloatIntrinsicPhysicalTest extends TestCase
{
    #[DataProvider('originalFrames')]
    public function testOriginalPositionedFloatRows(string $html, array $expected, Density $density, int $cellWidth, int $cellHeight)
    {
        $metrics = new TerminalTextMeasurer($cellWidth, $cellHeight);
        $ua = file_get_contents(\dirname(__DIR__, 2).'/Html/Resources/ua.css');
        $context = new RenderingContext(20 * $cellWidth, 10 * $cellHeight, $metrics, null, null, new FontStyle('monospace', 16, 16), [], '*{box-sizing:border-box}'.$ua);
        $view = (new HtmlBuilder($context))->build($html);
        $source = $view->getDocument()->saveHtml();
        $owner = $view->getDocument()->querySelector('div div');
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density, false, false));
        $terminal = new VirtualTerminal(20, 10);
        $tui = new Tui(null, $terminal);
        try {
            $view->mount($tui);
            $tui->start();
            $tui->processRender();
            $buffer = new ScreenBuffer(20, 10);
            $buffer->write($terminal->consumeOutput());
            $this->assertSame($expected, \array_map(rtrim(...), \array_slice(explode("\n", $buffer->getScreen()), 0, \count($expected))));
            $this->assertSame($source, $view->getDocument()->saveHtml());
            $this->assertSame($owner, $view->getDocument()->querySelector('div div'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function originalFrames(): iterable
    {
        foreach (['left', 'right'] as $side) {
            foreach ([false, true] as $clear) {
                $html = '<div style="position: relative; height: 4"><div style="position: absolute; top: 0; left: 0; border: 1px solid"><span style="float: '.$side.'">alpha</span><span style="float: '.$side.'">beta</span><span style="float: '.$side.($clear ? '; clear: '.$side : '').'">gamma</span></div></div>';
                $expected = $clear
                    ? [
                        '┌──────────┐',
                        'left' === $side ? '│alpha beta│' : '│beta alpha│',
                        'left' === $side ? '│gamma     │' : '│     gamma│',
                        '└──────────┘',
                    ] : [
                        '┌────────────────┐',
                        'left' === $side ? '│alpha beta gamma│' : '│gamma beta alpha│',
                        '└────────────────┘',
                    ];
                foreach ([Density::Regular, Density::Condensed] as $density) {
                    foreach ([[8, 16], [8, 32], [16, 32]] as [$width, $height]) {
                        yield $side.($clear ? '-clear-' : '-plain-').$density->value.'-'.$width.'x'.$height => [$html, $expected, $density, $width, $height];
                    }
                }
            }
        }
    }
}
