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
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;

final class AlphaBackdropTest extends TestCase
{
    public function testTextSamplesEachPaintedBackdropAndPreservesGraphemesAndStyles()
    {
        $text = ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => "Ae\u{301}界", 'color' => 'rgba(255, 0, 0, 0.5019607843137255)', 'font-weight' => 700, 'font-style' => 'italic', 'text-decoration-line' => 'underline', 'href' => 'https://example.com', 'link-id' => 'alpha'];
        $cells = self::cells([self::rectangle(0, 16, '#0000ff'), self::rectangle(16, 16, '#00ff00'), $text]);
        $this->assertSame('A', $cells[0][0]['char']);
        $this->assertSame("e\u{301}", $cells[0][1]['char']);
        $this->assertSame('界', $cells[0][2]['char']);
        $this->assertStringContainsString('38;2;128;0;128', $cells[0][0]['style']);
        $this->assertStringContainsString('38;2;128;128;0', $cells[0][2]['style']);
        $this->assertStringContainsString("\x1b[1;", $cells[0][0]['style']);
        $this->assertStringContainsString(';3;', $cells[0][0]['style']);
        $this->assertStringContainsString(';4', $cells[0][0]['style']);
    }

    public function testTranslucentRectangleTintsBackdropWithoutErasingText()
    {
        $text = ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'AB', 'color' => '#ffffff'];
        $cells = self::cells([self::rectangle(0, 8, '#0000ff'), self::rectangle(8, 8, '#00ff00'), $text, self::rectangle(0, 16, 'rgba(255, 0, 255, 0.25098039215686274)')]);
        $this->assertSame('A', $cells[0][0]['char']);
        $this->assertSame('B', $cells[0][1]['char']);
        $this->assertStringContainsString('48;2;64;0;255', $cells[0][0]['style']);
        $this->assertStringContainsString('48;2;64;191;64', $cells[0][1]['style']);
    }

    public function testGradientBackdropIsSampledAtEachGlyph()
    {
        $model = ['kind' => 'linear', 'repeating' => false, 'from' => 0.0, 'center' => [8.0, 8.0], 'direction' => [1.0, 0.0], 'radii' => [0.0, 0.0], 'length' => 16.0, 'stops' => [[[[1.0, 0.0, 0.0], 1.0], 0.0], [[[0.0, 0.0, 1.0], 1.0], 1.0]], 'space' => 'srgb', 'hue' => 'shorter'];
        $cells = self::cells([
            ['type' => 'gradient', 'x' => 0.0, 'y' => 0.0, 'width' => 16.0, 'height' => 16.0, 'gradient' => $model],
            ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'AB', 'color' => 'rgba(0, 255, 0, 0.5019607843137255)'],
        ]);
        $this->assertStringContainsString('38;2;96;128;32', $cells[0][0]['style']);
        $this->assertStringContainsString('38;2;32;128;96', $cells[0][1]['style']);
    }

    public function testLinkMetadataSurvivesSampling()
    {
        $lines = new DisplayListRenderer()->render(new DisplayList([
            self::rectangle(0, 16, '#0000ff'),
            ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'AB', 'color' => 'rgba(255, 0, 0, 0.5019607843137255)', 'href' => 'https://example.com', 'link-id' => 'alpha'],
        ]), 8, 2);
        $this->assertStringContainsString('https://example.com', $lines[0]);
        $this->assertStringContainsString('alpha', $lines[0]);
        $this->assertStringContainsString('38;2;128;0;128', $lines[0]);
    }

    public function testOriginalHtmlBackdrops()
    {
        $metrics = new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer();
        $context = new \Symfony\Component\HtmlRenderer\RenderingContext(80, 48, $metrics, null, new \Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics($metrics), null, [], '', [], null, null, null, true);
        foreach ([
            ['<p style="color:#ff000080;background-color:#0000ff">X</p>', '38;2;128;0;128'],
            ['<div style="background:#0000ff"><p style="background:#ff00ff40">X</p></div>', '48;2;64;0;255'],
        ] as [$html, $expected]) {
            $result = new \Symfony\Component\HtmlRenderer\HtmlRenderer()->render('<!doctype html><style>html,body,p{margin:0}</style>'.$html, $context);
            $screen = new ScreenBuffer(10, 3);
            $screen->write(implode("\r\n", new DisplayListRenderer($metrics)->render($result->getDisplayList(), 10, 3)));
            $this->assertSame('X', $screen->getCells()[0][0]['char']);
            $this->assertStringContainsString($expected, $screen->getCells()[0][0]['style']);
        }
    }

    public function testFigletBidiAndScaledInkKeepTheirGeometry()
    {
        foreach ([['small', 'Hi', false], ['monospace', 'אבג', false], ['monospace', "界e\u{301}", true]] as [$family, $text, $sizing]) {
            $frames = [];
            foreach (['rgba(255, 0, 0, 0.5019607843137255)', '#800080'] as $color) {
                $media = new \Symfony\Component\TuiHtml\Style\MediaContext(\Symfony\Component\TuiHtml\Style\ColorScheme::Dark, \Symfony\Component\TuiHtml\Style\Density::Regular, false, false, false, null, false, 16777216, $sizing);
                $frames[] = new DisplayListRenderer(new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer(), $media)->render(new DisplayList([
                    ['type' => 'rectangle', 'x' => 0, 'y' => 0, 'width' => 160, 'height' => 160, 'color' => '#0000ff'],
                    ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => $text, 'color' => $color, 'font-family' => $family, 'font-size' => 32, 'direction' => 'rtl'],
                ]), 20, 10);
            }
            $this->assertSame($frames[1], $frames[0]);
            $this->assertNotSame([], array_filter($frames[0], static fn (string $line): bool => str_contains($line, $sizing ? 'pi:s;' : '38;2;128;0;128')));
        }
    }

    private static function rectangle(float $x, float $width, string $color): array
    {
        return ['type' => 'rectangle', 'x' => $x, 'y' => 0, 'width' => $width, 'height' => 16, 'color' => $color];
    }

    private static function cells(array $operations): array
    {
        $screen = new ScreenBuffer(8, 2);
        $screen->write(implode("\r\n", new DisplayListRenderer()->render(new DisplayList($operations), 8, 2)));

        return $screen->getCells();
    }
}
