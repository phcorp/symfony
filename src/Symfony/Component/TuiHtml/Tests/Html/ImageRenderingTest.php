<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

#[RequiresPhpExtension('gd')]
final class ImageRenderingTest extends TestCase
{
    private ?MediaContext $media = null;

    #[DataProvider('profiles')]
    public function testAPhotoTakenSidewaysStandsUp(Density $density, int $scale)
    {
        $this->media = new MediaContext(20, 6)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale));
        $src = self::sideways();
        // 32 by 16 pixels stored, 16 by 32 shown: 2 columns and 2 rows, not 4 columns and 1 row
        [$lines, $output] = $this->render('<img src="'.$src.'" alt="photo">');
        $this->assertSame(['▀▀', '▀▀'], $lines);
        $cells = TerminalCellSnapshot::normalize($output, 20, 6);
        self::assertSame('▀', $cells[0][0][0]);
        [$r, $g, $b] = $cells[0][0][1];
        self::assertGreaterThanOrEqual(200, $r, 'Red at the top: the left of the stored image.');
        self::assertLessThanOrEqual(99, $g);
        self::assertLessThanOrEqual(99, $b);
        $this->assertSame(['▀▀▀▀'], $this->render('<img src="'.$src.'" alt="photo" style="image-orientation: none">')[0], 'As stored.');
        $this->assertSame(['▀▀▀▀'], $this->render('<div style="image-orientation: none"><img src="'.$src.'" alt="photo"></div>')[0], 'Inherited.');
    }

    #[DataProvider('profiles')]
    public function testPixelatedKeepsThePixelsSharp(Density $density, int $scale)
    {
        $this->media = new MediaContext(20, 6)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale));
        $image = imagecreatetruecolor(2, 2);
        imagefilledrectangle($image, 0, 0, 0, 1, imagecolorallocate($image, 255, 0, 0) ?: 0);
        imagefilledrectangle($image, 1, 0, 1, 1, imagecolorallocate($image, 0, 0, 255) ?: 0);
        ob_start();
        imagepng($image);
        $src = 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
        $output = $this->render('<img src="'.$src.'" alt="dots" style="width: 3ch; image-rendering: pixelated">')[1];
        preg_match_all('/38;2;(\d+);(\d+);(\d+)/', $output, $colors, \PREG_SET_ORDER);
        $this->assertNotEmpty($colors);
        foreach ($colors as [, $r, , $b]) {
            $this->assertContains([(int) $r, (int) $b], [[255, 0], [0, 255]], 'Every cell one pixel or the other.');
        }
        $this->assertMatchesRegularExpression('/38;2;(?!255;0;0|0;0;255)\d+;\d+;\d+/', $this->render('<img src="'.$src.'" alt="dots" style="width: 3ch">')[1], 'Smooth: a blend between them.');
    }

    public function testImagesThatCannotBeDrawnAreFlexItemsOfTheirOwn()
    {
        // Like a gallery of screenshots without an image loader: a box each, apart, not one line of text; like Chrome,
        // each its 16px broken image indicator (two blank cells here) before its alternative, 40px wide and 48px apart
        $this->assertSame(['┌───┐ ┌───┐', '│  a│ │  b│', '└───┘ └───┘'], $this->render('<div style="display: flex; gap: 1ch"><img src="a.webp" alt="a" style="border: 1px solid"><img src="b.webp" alt="b" style="border: 1px solid"></div>')[0]);
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }

    private static function sideways(): string
    {
        $image = imagecreatetruecolor(32, 16);
        imagefilledrectangle($image, 0, 0, 15, 15, imagecolorallocate($image, 255, 0, 0) ?: 0);
        imagefilledrectangle($image, 16, 0, 31, 15, imagecolorallocate($image, 0, 0, 255) ?: 0);
        ob_start();
        imagejpeg($image, null, 100);
        $jpeg = (string) ob_get_clean();
        $tiff = 'MM'.pack('nN', 42, 8).pack('n', 1).pack('nnNnn', 0x112, 3, 1, 6, 0).pack('N', 0);
        $jpeg = substr($jpeg, 0, 2)."\xff\xe1".pack('n', 8 + \strlen($tiff))."Exif\x00\x00".$tiff.substr($jpeg, 2);

        return 'data:image/jpeg;base64,'.base64_encode($jpeg);
    }

    private function render(string $html): array
    {
        $terminal = new VirtualTerminal(20, 6);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build($html);
        if (null !== $this->media) {
            $view->getRoot()->setMediaContext($this->media);
        }
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $output = $terminal->consumeOutput();
            $buffer = new ScreenBuffer(20, 6);
            $buffer->write($output);

            return [array_values(array_filter(array_map('rtrim', explode("\n", $buffer->getScreen())), static fn (string $line) => '' !== $line)), $output];
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
