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
use Symfony\Component\TuiHtml\Style\MediaContext;

final class ForcedColorAdjustmentDisplayListTest extends TestCase
{
    public function testMixedOptOutDoesNotBleedIntoOrdinaryOrSubsequentPaint()
    {
        $renderer = new DisplayListRenderer(new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer(), (new MediaContext())->withForcedColors());
        $text = ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'A', 'color' => 'red'];
        $opt = $text + ['forced-color-adjust' => 'none'];
        $next = $text;
        $next['x'] = 8;
        $next['text'] = 'B';
        $lines = $renderer->render(new DisplayList([$opt, $next]), 4, 1);
        $screen = new ScreenBuffer();
        $screen->write(implode("\n", $lines));
        $cells = $screen->getCells();
        self::assertSame('A', $cells[0][0]['char']);
        self::assertStringContainsString('38;2;255;0;0', $cells[0][0]['style']);
        self::assertSame('B', $cells[0][1]['char']);
        self::assertStringNotContainsString('38;2;255;0;0', $cells[0][1]['style']);
        $again = $renderer->render(new DisplayList([$text]), 4, 1);
        self::assertStringNotContainsString('38;2;', implode('', $again));
        self::assertSame($again, (new DisplayListRenderer(new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer(), (new MediaContext())->withForcedColors()))->render(new DisplayList([$text]), 4, 1));
    }

    public function testOrdinaryDevicePaintIgnoresTheOptOutMetadata()
    {
        $renderer = new DisplayListRenderer();
        $text = ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => "e\u{301}界", 'color' => 'lime', 'text-decoration-line' => 'underline', 'href' => 'https://example.com'];
        self::assertSame($renderer->render(new DisplayList([$text]), 6, 1), $renderer->render(new DisplayList([$text + ['forced-color-adjust' => 'none']]), 6, 1));
    }

    public function testOptedOutMixedPaintUsesTheOrdinaryAdapterPaths()
    {
        $html = '<!doctype html><style>html{forced-color-adjust:none}body{margin:0;background:navy}#box{background:linear-gradient(red,blue);border:1px solid lime;color:yellow;text-decoration:underline;text-shadow:1px 0 red;box-shadow:1px 1px 1px cyan;filter:invert(.2);opacity:.8;width:80px;height:48px;overflow:hidden}</style><div id="box">é界<a href="https://example.com" style="color:lime">Link</a></div>';
        $result = (new \Symfony\Component\HtmlRenderer\HtmlRenderer())->render($html, new \Symfony\Component\HtmlRenderer\RenderingContext(160, 128));
        $operations = $result->getDisplayList()->getOperations();
        $types = array_column($operations, 'type');
        foreach (['gradient', 'border', 'text', 'text-shadow', 'box-shadow', 'push-filter', 'pop-filter', 'push-opacity', 'pop-opacity', 'push-clip'] as $type) {
            self::assertContains($type, $types);
        }
        $metrics = new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer();
        $ordinary = (new DisplayListRenderer($metrics, new MediaContext()))->render($result->getDisplayList(), 20, 8);
        $forced = (new DisplayListRenderer($metrics, (new MediaContext())->withForcedColors()))->render($result->getDisplayList(), 20, 8);
        self::assertSame($ordinary, $forced);
        self::assertStringContainsString('38;2;', implode('', $forced));
        self::assertStringContainsString('https://example.com', implode('', $forced));
    }

    public function testOptedOutImageAndMaskKeepTheirExistingRasterPaths()
    {
        if (!class_exists(\GdImage::class)) {
            self::markTestSkipped('GD is required by the original raster resource.');
        }
        $data = 'data:image/png;base64,'.base64_encode(file_get_contents(__DIR__.'/../Fixtures/Compat/quadrants.png'));
        $html = '<!doctype html><style>html{forced-color-adjust:none}body{margin:0}#mask{width:32px;height:32px;background:lime;mask-image:url('.$data.');mask-mode:alpha;mask-size:32px 32px}</style><img src="'.$data.'" width="32" height="32"><div id="mask"></div><svg width="32" height="16"><rect width="32" height="16" fill="red"/></svg>';
        $result = (new \Symfony\Component\HtmlRenderer\HtmlRenderer())->render($html, new \Symfony\Component\HtmlRenderer\RenderingContext(160, 128));
        $types = array_column($result->getDisplayList()->getOperations(), 'type');
        foreach ($result->getDisplayList()->getOperations() as $op) {
            if (\in_array($op['type'], ['image', 'svg'], true)) {
                self::assertSame('none', $op['forced-color-adjust'] ?? null);
            }
        }foreach (['image', 'svg', 'push-mask', 'pop-mask'] as $type) {
            self::assertContains($type, $types);
        }
        $metrics = new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer();
        self::assertSame((new DisplayListRenderer($metrics, new MediaContext()))->render($result->getDisplayList(), 20, 8), (new DisplayListRenderer($metrics, (new MediaContext())->withForcedColors()))->render($result->getDisplayList(), 20, 8));
    }

    public function testOptedOutColorsStillRespectThePhysicalPaletteInEitherOrder()
    {
        foreach ([16, 256] as $colors) {
            $media = (new MediaContext())->withForcedColors()->withColors($colors);
            $renderer = new DisplayListRenderer(new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer(), $media);
            $opt = ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'Opt', 'color' => '#f17a3b', 'forced-color-adjust' => 'none'];
            $ordinary = ['type' => 'text', 'x' => 32, 'y' => 0, 'text' => 'Auto', 'color' => '#123456'];
            foreach ([[$opt, $ordinary], [$ordinary, $opt]] as $operations) {
                $lines = $renderer->render(new DisplayList($operations), 12, 1);
                $physical = implode('', $lines);
                self::assertStringContainsString('Opt', \Symfony\Component\Tui\Ansi\AnsiUtils::stripAnsiCodes($physical));
                self::assertStringNotContainsString('38;2;', $physical);
                self::assertStringNotContainsString('48;2;', $physical);
                if (16 === $colors) {
                    self::assertStringNotContainsString('38;5;', $physical);
                    self::assertMatchesRegularExpression('/\x1b\[[0-9;]*(?:3[0-7]|9[0-7])m/', $physical);
                } else {
                    self::assertStringContainsString('38;5;', $physical);
                }
                $screen = new ScreenBuffer();
                $screen->write($physical);
                $cells = $screen->getCells();
                self::assertStringNotContainsString('38;2;', $cells[0][0]['style']);
                $plain = $renderer->render(new DisplayList([$ordinary]), 12, 1);
                self::assertSame((new DisplayListRenderer(new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer(), $media))->render(new DisplayList([$ordinary]), 12, 1), $plain);
                self::assertStringNotContainsString('38;', $plain[0]);
            }
        }
    }
}
