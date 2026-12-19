<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Resource;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Resource\ImageAlpha;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;

final class ImageAlphaTest extends TestCase
{
    public function testOptionalDecoderKeepsEncodedSourceUnchanged()
    {
        $data = file_get_contents(__DIR__.'/../Fixtures/shape-quarters.png');
        $image = ImageResource::fromString($data);
        $profile = ImageAlpha::fromImage($image, 0.6, [4, 4]);
        $this->assertSame($data, $image->data);
        if (!\function_exists('imagecreatefromstring')) {
            $this->assertNull($profile);

            return;
        }
        $this->assertSame(4, $profile->width);
        $this->assertSame(4, $profile->height);
        $this->assertSame([0, 2], $profile->span(0));
        $this->assertSame([0, 2], $profile->span(3));
        $this->assertNull($profile->span(-1));
        $this->assertNull($profile->span(4));
        $this->assertNull(ImageAlpha::fromImage($image, 1.0, [4, 4])->span(0));
    }

    public function testSamplingPrecedesThreshold()
    {
        if (!\function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('GD is not installed.');
        }
        $image = imagecreatetruecolor(64, 64);
        imagealphablending($image, false);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        $opaque = imagecolorallocatealpha($image, 255, 0, 0, 0);
        for ($y = 0; $y < 64; ++$y) {
            for ($x = 0; $x < 64; ++$x) {
                if (0 === ($x + $y) % 2) {
                    imagesetpixel($image, $x, $y, $opaque);
                }
            }
        }
        $resource = $this->resource($image);
        $this->assertSame([0, 63], ImageAlpha::fromImage($resource, 0.6)->span(0));
        $sampled = ImageAlpha::fromImage($resource, 0.6, [4, 8]);
        for ($row = 0; $row < 8; ++$row) {
            $this->assertNull($sampled->span($row));
        }
    }

    public function testInvalidSamplingAndThresholdDeclineBeforeDecode()
    {
        $image = ImageResource::fromString(file_get_contents(__DIR__.'/../Fixtures/shape-quarters.png'));
        foreach ([[0, 1], [-1, 1], [1, 0], [1.5, 2], [\INF, 2], [\PHP_INT_MAX, \PHP_INT_MAX], [2000001, 1]] as $sampling) {
            $this->assertNull(ImageAlpha::fromImage($image, 0.0, $sampling));
        }
        foreach ([\NAN, \INF, -\INF] as $threshold) {
            $this->assertNull(ImageAlpha::fromImage($image, $threshold));
        }
        $this->assertNull(ImageAlpha::fromImage(new ImageResource('not an image', 'image/png', 1.0, 1.0)));
    }

    public function testForgedMetadataCannotBypassEncodedPixelBudget()
    {
        $data = file_get_contents(__DIR__.'/../Fixtures/shape-quarters.png');
        $data = substr_replace($data, pack('NN', 65536, 65536), 16, 8);
        $this->assertNull(ImageAlpha::fromImage(new ImageResource($data, 'image/png', 1.0, 1.0)));
    }

    public function testPackedRowsKeepExclusiveEdgesAcrossCoordinateWidths()
    {
        if (!\function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('GD is not installed.');
        }
        foreach ([255, 256, 65535, 65536] as $width) {
            $image = imagecreatetruecolor($width, 2);
            imagealphablending($image, false);
            imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
            imagesetpixel($image, $width - 1, 0, imagecolorallocatealpha($image, 255, 0, 0, 0));
            $profile = ImageAlpha::fromImage($this->resource($image));
            $this->assertSame([$width - 1, $width], $profile->span(0));
            $this->assertNull($profile->span(1));
        }
    }

    public function testGdAlphaPrecisionIsExplicitAtEightBitThresholdBoundaries()
    {
        if (!\function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('GD is not installed.');
        }
        foreach ([127 => null, 128 => [0, 1], 129 => null] as $alpha => $expected) {
            $chunk = static fn (string $name, string $data): string => pack('N', \strlen($data)).$name.$data.pack('N', crc32($name.$data));
            $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 1, 1, 8, 6, 0, 0, 0)).$chunk('IDAT', gzcompress("\0\xff\0\0".\chr($alpha))).$chunk('IEND', '');
            $this->assertSame($expected, ImageAlpha::fromImage(ImageResource::fromString($png), $alpha / 255)->span(0));
        }
    }

    public function testPaletteTransparencyAndThresholdClamping()
    {
        if (!\function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('GD is not installed.');
        }
        $image = imagecreate(3, 1);
        $transparent = imagecolorallocate($image, 0, 0, 0);
        imagecolortransparent($image, $transparent);
        imagesetpixel($image, 1, 0, imagecolorallocate($image, 255, 0, 0));
        $resource = $this->resource($image);
        $this->assertSame([1, 2], ImageAlpha::fromImage($resource, -1.0)->span(0));
        $this->assertSame([1, 2], ImageAlpha::fromImage($resource, 0.0)->span(0));
        $this->assertNull(ImageAlpha::fromImage($resource, 2.0)->span(0));
    }

    public function testExifOrientationUsesTheExistingMetadataConvention()
    {
        if (!\function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('GD is not installed.');
        }
        $image = imagecreatetruecolor(3, 2);
        ob_start();
        imagejpeg($image);
        $jpeg = ob_get_clean();
        for ($orientation = 1; $orientation <= 8; ++$orientation) {
            $exif = "Exif\0\0II".pack('vVv', 42, 8, 1).pack('vvVv', 0x112, 3, 1, $orientation)."\0\0".pack('V', 0);
            $data = substr($jpeg, 0, 2)."\xff\xe1".pack('n', \strlen($exif) + 2).$exif.substr($jpeg, 2);
            $profile = ImageAlpha::fromImage(ImageResource::fromString($data));
            $width = $orientation >= 5 ? 2 : 3;
            $height = $orientation >= 5 ? 3 : 2;
            $this->assertSame($width, $profile->width);
            $this->assertSame($height, $profile->height);
            $this->assertSame([0, $width], $profile->span($height - 1));
        }
    }

    private function resource(\GdImage $image): ImageResource
    {
        imagesavealpha($image, true);
        ob_start();
        imagepng($image);

        return ImageResource::fromString(ob_get_clean());
    }
}
