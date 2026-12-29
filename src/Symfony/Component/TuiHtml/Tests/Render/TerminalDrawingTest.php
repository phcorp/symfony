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
use Symfony\Component\TuiHtml\Internal\TerminalHyperlink;
use Symfony\Component\TuiHtml\Internal\TerminalRaster;

final class TerminalDrawingTest extends TestCase
{
    public function testStandardCssColorsRemainDistinctFromExplicitTerminalPaletteAliases()
    {
        $media = new \Symfony\Component\TuiHtml\Style\MediaContext();
        $operations = (new \Symfony\Component\HtmlRenderer\HtmlRenderer())->render('<p style="color:red;background:green;border:1px solid blue">X</p>', new \Symfony\Component\HtmlRenderer\RenderingContext(80, 40))->getDisplayList()->getOperations();
        $colors = array_column($operations, 'color', 'type');
        $this->assertSame('#ff0000', \Symfony\Component\TuiHtml\Internal\TerminalColor::color($colors['text'], $media)->toHex());
        $this->assertSame('#008000', \Symfony\Component\TuiHtml\Internal\TerminalColor::color($colors['rectangle'], $media)->toHex());
        $this->assertSame('#0000ff', \Symfony\Component\TuiHtml\Internal\TerminalColor::color($colors['border'], $media)->toHex());
        $this->assertSame(\Symfony\Component\Tui\Style\Color::named('default')->toForegroundCode(), \Symfony\Component\TuiHtml\Internal\TerminalColor::color('default', $media)->toForegroundCode());
        $this->assertNull(\Symfony\Component\TuiHtml\Internal\TerminalColor::color('transparent', $media));
        $this->assertFalse(\Symfony\Component\TuiHtml\Internal\TerminalColor::color('red-500', $media));
        $palette = \Symfony\Component\TuiHtml\Render\TerminalColorPalette::get();
        $this->assertSame(\Symfony\Component\Tui\Style\Color::palette(1)->toHex(), $palette[1]);
        $this->assertArrayNotHasKey('red-500', $palette);
    }

    public function testHyperlinkEncodingPreservesTheExistingProtocolWithoutWidgetDependencies()
    {
        $cases = [
            ['https://example.test/a', "\x1b]8;id=id;https://example.test/a\x07"],
            ['mailto:a@example.test', "\x1b]8;id=id;mailto:a@example.test\x07"],
            ['file:///tmp/a', "\x1b]8;id=id;file:///tmp/a\x07"],
            ['#section', "\x1b]8;tui-fragment:id=id;#section\x07"],
            ['#bad;target', null],
            ['javascript:alert(1)', null],
            ["https://example.test/\x1bfoo", "\x1b]8;id=id;https://example.test/foo\x07"],
            [' plain', null],
        ];
        foreach ($cases as [$href, $expected]) {
            $this->assertSame($expected, TerminalHyperlink::opening($href, 'id'));
        }
    }

    public function testRasterCellsPreserveAllocatedImageDrawingIncludingTransparentPixels()
    {
        if (!\function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD required.');
        }
        $image = imagecreatetruecolor(3, 3);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagesetpixel($image, 0, 0, imagecolorallocate($image, 255, 0, 0));
        imagesetpixel($image, 1, 1, imagecolorallocate($image, 0, 255, 0));
        imagesetpixel($image, 2, 2, imagecolorallocatealpha($image, 0, 0, 255, 63));
        ob_start();
        imagepng($image);
        $data = ob_get_clean();
        $cases = [
            [1, 1, [
                "\x1b[0m \x1b[0m",
            ]],
            [2, 3, [
                "\x1b[38;2;255;0;0;48;2;255;0;0m▀\x1b[0m \x1b[0m",
                "\x1b[0m \x1b[0m \x1b[0m",
                "\x1b[0m \x1b[0m \x1b[0m",
            ]],
            [4, 2, [
                "\x1b[0m\x1b[38;2;255;0;0m▀\x1b[0m\x1b[38;2;51;204;0m▄\x1b[0m \x1b[0m \x1b[0m",
                "\x1b[0m \x1b[0m \x1b[0m\x1b[38;2;0;226;29m▀\x1b[0m\x1b[38;2;0;0;255m▄\x1b[0m",
            ]],
        ];
        foreach ($cases as [$columns, $rows, $expected]) {
            $this->assertSame($expected, TerminalRaster::draw($data, $columns, $rows));
        }
        $this->assertSame([], TerminalRaster::draw('invalid', 2, 2));
    }
}
