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
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\FloatShapeGeometry;
use Symfony\Component\HtmlRenderer\Layout\FlowGeometry;
use Symfony\Component\HtmlRenderer\Resource\ImageAlpha;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;

#[RequiresPhpExtension('gd')]
final class ImageShapeGeometryTest extends TestCase
{
    public function testOriginalImageProfilesKeepAllSevenNumericOracles()
    {
        $this->assertSame([4, 2], $this->profile(4, 2, 'left'));
        $this->assertSame([2, 2], $this->profile(4, 2, 'left', [], 0.0, .6));
        $this->assertSame([4, 4], $this->profile(4, 2, 'right'));
        $this->assertSame([3, 3], $this->profile(4, 2, 'left', [], 1.0, .6));
        $this->assertSame([0, 4, 2], $this->profile(4, 3, 'left', [1, 0, 0, 0]));
        $this->assertSame([8, 4], $this->profile(8, 2, 'left'));
        $this->assertSame([8, 6, 0], $this->profile(8, 3, 'left', [0, 0, 1, 4]));
    }

    public function testForcedDeviceDeclinesBeforeAnyImageIsNeeded()
    {
        $this->assertNull((new TerminalLayoutMetrics())->imageShapeMetrics(64.0, 32.0, 8.0, true));
        $this->assertSame(['size' => [64.0, 32.0], 'sampling' => [8, 4], 'padding' => [8.0, 16.0]], (new TerminalLayoutMetrics())->imageShapeMetrics(64.0, 32.0, 8.0, false));
    }

    public function testDeviceMarginUsesRectangularWholeRowReach()
    {
        $image = imagecreatetruecolor(64, 64);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, 0, 24, 15, 31, imagecolorallocatealpha($image, 255, 0, 0, 0));
        ob_start();
        imagepng($image);
        $resource = ImageResource::fromString(ob_get_clean());
        $metrics = new TerminalLayoutMetrics();
        $device = $metrics->imageShapeMetrics(64.0, 64.0, 8.0, false);
        $alpha = ImageAlpha::fromImage($resource, 0.0, $device['sampling']);
        $shape = FloatShapeGeometry::image($alpha, new Rect(0.0, 0.0, 64.0, 64.0), 8.0, $device['padding']);
        $this->assertSame([-8.0, 24.0], $shape->interval(0.0, 16.0));
        $this->assertSame([-8.0, 24.0], $shape->interval(16.0, 32.0));
        $this->assertSame([-8.0, 24.0], $shape->interval(32.0, 48.0));
        $this->assertNull($shape->interval(48.0, 64.0));
    }

    public function testFractionalImageGeometryDoesNotSnapWithoutDeviceMetrics()
    {
        $resource = ImageResource::fromString(file_get_contents(__DIR__.'/../Fixtures/shape-quarters.png'));
        $alpha = ImageAlpha::fromImage($resource, .6);
        $shape = FloatShapeGeometry::image($alpha, new Rect(.125, .25, 6.4, 6.4), 0.0);
        $this->assertSame([.125, .125 + 3.2], $shape->interval(.5, 1.125));
    }

    public function testVeryLargeFiniteDimensionsClampBeforeIntegerConversion()
    {
        $device = (new TerminalLayoutMetrics())->imageShapeMetrics(1.0e308, 1.0e308, 0.0, false);
        $this->assertSame([1000, 2000], $device['sampling']);
        $this->assertSame([8000.0, 16000.0], $device['size']);
        $resource = ImageResource::fromString(file_get_contents(__DIR__.'/../Fixtures/shape-quarters.png'));
        $alpha = ImageAlpha::fromImage($resource);
        $shape = FloatShapeGeometry::image($alpha, new Rect(0.0, 0.0, 32.0, 32.0), 1.0e308);
        $this->assertSame([-1.0e308, 1.0e308], $shape->interval(0.0, 16.0));
    }

    private function profile(int $columns, int $rows, string $side, array $margin = [], float $grow = 0.0, float $threshold = 0.0): array
    {
        $margin = array_replace([0, 0, 0, 0], $margin);
        $metrics = new TerminalLayoutMetrics();
        $device = $metrics->imageShapeMetrics(($columns - $margin[1] - $margin[3]) * 8.0, ($rows - $margin[0] - $margin[2]) * 16.0, $grow * 8, false);
        $image = ImageResource::fromString(file_get_contents(__DIR__.'/../Fixtures/shape-quarters.png'));
        $alpha = ImageAlpha::fromImage($image, $threshold, $device['sampling']);
        $shape = FloatShapeGeometry::image($alpha, new Rect($margin[3] * 8.0, $margin[0] * 16.0, ...$device['size']), $grow * 8, $device['padding']);
        $entry = ['side' => $side, 'bounds' => new Rect(0.0, 0.0, $columns * 8.0, $rows * 16.0), 'shape' => $shape, 'shape-gap' => 0.0, 'shape-quantize' => static fn (float $value): float => $metrics->constrainLength($value, 'shape-exclusion-width', false)];
        $result = [];
        for ($row = 0; $row < $rows; ++$row) {
            [$left,$room] = FlowGeometry::interval([$entry], 0.0, $row * 16.0, $columns * 8.0, 16.0, true);
            $result[] = (int) (('left' === $side ? $left : $columns * 8 - $room) / 8);
        }

        return $result;
    }
}
