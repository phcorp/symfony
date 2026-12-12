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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Style\RasterImage;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

#[RequiresPhpExtension('gd')]
final class RetainedRasterWindowTest extends TestCase
{
    #[DataProvider('windows')]
    public function testClippingExpandsOnlyTheVisibleWindowOfAnAllocatedImage(Density $density, bool $bottomRight, array $color)
    {
        $data = self::quarters();
        $operation = ['type' => 'image', 'x' => $bottomRight ? -7984.0 : 0.0, 'y' => $bottomRight ? -15984.0 : 0.0, 'width' => 8000.0, 'height' => 16000.0, 'data' => $data];
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(2, 1)->withDensity($density));
        $renderer->render(new DisplayList([array_replace($operation, ['x' => 0.0, 'y' => 0.0, 'width' => 16.0, 'height' => 16.0])]), 2, 1);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $lines = $renderer->render(new DisplayList([$operation]), 2, 1);
        $allocated = memory_get_peak_usage() - $before;
        $cells = TerminalCellSnapshot::normalize(implode("\r\n", $lines), 2, 1);
        self::assertSame([0], array_keys($cells));
        self::assertSame([0, 1], array_keys($cells[0]));
        self::assertSame('▀▀', implode('', array_column($cells[0], 0)));
        self::assertSame([$color, $color], array_column($cells[0], 1));
        self::assertSame([$color, $color], array_column($cells[0], 2));
        self::assertLessThan(16 * 1024 * 1024, $allocated, 'A two-cell clip must not expand a million terminal cells.');
    }

    public function testRasterWindowsKeepTheOriginalFullImageCoordinates()
    {
        $image = new RasterImage(self::png(5, 6, static function (\GdImage $image): void {
            for ($i = 0; $i < 30; ++$i) {
                imagesetpixel($image, $i % 5, intdiv($i, 5), imagecolorallocate($image, $i * 8, 0, 0));
            }
        }));
        $all = $image->cells(5, 3);
        self::assertSame(array_map(static fn (array $row) => \array_slice($row, 1, 3), \array_slice($all, 1, 2)), $image->cells(5, 3, [1, 1, 2, 3]));
        self::assertSame([[$all[2][4]]], $image->cells(5, 3, [2, 4, 9, 9]));
    }

    #[DataProvider('densities')]
    public function testFractionalImageEdgesRetainTheirCellCoverage(Density $density)
    {
        $image = ['type' => 'image', 'x' => -8.0, 'y' => 0.0, 'width' => 12.0, 'height' => 16.0, 'data' => self::quarters()];
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(1, 1)->withDensity($density));
        $cells = TerminalCellSnapshot::normalize(implode("\r\n", $renderer->render(new DisplayList([$image]), 1, 1)), 1, 1);
        self::assertSame([[['▀', [0, 0, 255], [255, 255, 255], '']]], $cells);
    }

    #[DataProvider('densities')]
    public function testClippedSvgLabelsKeepTheirImageCoordinates(Density $density)
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32"><rect width="32" height="32" fill="blue"/><text x="16" y="16" font-size="16" fill="red">AB</text></svg>';
        $image = ['type' => 'svg', 'x' => -16.0, 'y' => 0.0, 'width' => 32.0, 'height' => 32.0, 'data' => $svg];
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(2, 2)->withDensity($density));
        $cells = TerminalCellSnapshot::normalize(implode("\r\n", $renderer->render(new DisplayList([$image]), 2, 2)), 2, 2);
        self::assertSame('AB', implode('', array_column($cells[0], 0)));
        self::assertSame([[255, 0, 0], [255, 0, 0]], array_column($cells[0], 1));
        self::assertSame([[0, 0, 255], [0, 0, 255]], array_column($cells[0], 2));
        self::assertSame('▀▀', implode('', array_column($cells[1], 0)));
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    public static function windows(): iterable
    {
        foreach (['spacious' => Density::Regular, 'condensed' => Density::Condensed] as $name => $density) {
            yield $name.' bottom right' => [$density, true, [255, 255, 255]];
            yield $name.' top left' => [$density, false, [255, 0, 0]];
        }
    }

    private static function quarters(): string
    {
        return self::png(2, 2, static function (\GdImage $image): void {
            imagesetpixel($image, 0, 0, imagecolorallocate($image, 255, 0, 0));
            imagesetpixel($image, 1, 0, imagecolorallocate($image, 0, 0, 255));
            imagesetpixel($image, 0, 1, imagecolorallocate($image, 0, 255, 0));
            imagesetpixel($image, 1, 1, imagecolorallocate($image, 255, 255, 255));
        });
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
