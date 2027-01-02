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

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\TuiHtml\Internal\TerminalRaster;

#[RequiresPhpExtension('gd')]
final class RetainedRasterPixelsTest extends TestCase
{
    public function testEachCellShowsTwoPixels()
    {
        $lines = TerminalRaster::draw(self::png(2, 2, static function (\GdImage $image) {
            imagesetpixel($image, 0, 0, imagecolorallocate($image, 255, 0, 0));
            imagesetpixel($image, 0, 1, imagecolorallocate($image, 0, 0, 255));
        }), 2, 1);
        $this->assertCount(1, $lines);
        $this->assertSame('▀ ', AnsiUtils::stripAnsiCodes($lines[0]), 'The right column is transparent: nothing is drawn.');
        $this->assertStringContainsString("\x1b[38;2;255;0;0;48;2;0;0;255m▀", $lines[0], 'Red above blue.');
    }

    private static function png(int $width, int $height, ?\Closure $draw = null): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        if (null === $draw) {
            imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, imagecolorallocate($image, 0, 200, 0));
        } else {
            $draw($image);
        }
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
