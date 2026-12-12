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
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

#[RequiresPhpExtension('gd')]
final class ImageShapePhysicalTest extends TestCase
{
    private Density $density;

    #[DataProvider('densities')]
    public function testTheLinesWrapAroundTheOpaquePixelsOfAnImage(Density $density)
    {
        $this->density = $density;
        $image = imagecreatetruecolor(64, 64);
        imagesavealpha($image, true);
        imagealphablending($image, false);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127) ?: 0);
        imagefilledpolygon($image, [0, 0, 63, 63, 0, 63], imagecolorallocate($image, 200, 50, 50) ?: 0);
        ob_start();
        imagepng($image);
        $src = 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
        $lines = $this->render('<img src="'.$src.'" alt="t" style="float: left; shape-outside: url('.$src.')"><p>ab cd ef gh ij kl mn op qr st uv wx yz ab cd ef gh ij kl mn op qr st uv wx yz</p>', 18);
        // A triangle 8 columns wide and 4 rows tall, wider down
        $this->assertSame([3, 5, 7, 9, 0], array_map(static fn (string $line): int => preg_match('/\p{L}/u', $line, $m, \PREG_OFFSET_CAPTURE) ? mb_strlen(substr($line, 0, $m[0][1])) : -1, \array_slice($lines, 0, 5)), 'The column each line starts at.');
    }

    #[DataProvider('densities')]
    public function testTheImageOfAShapeIsSizedAndPlacedAsTheContentBox(Density $density)
    {
        $this->density = $density;
        $image = imagecreatetruecolor(64, 64);
        imagesavealpha($image, true);
        imagealphablending($image, false);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127) ?: 0);
        imagefilledpolygon($image, [0, 0, 63, 63, 0, 63], imagecolorallocate($image, 200, 50, 50) ?: 0);
        ob_start();
        imagepng($image);
        $src = 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
        $start = static fn (array $lines): array => array_map(static fn (string $line): int => preg_match('/\p{L}/u', $line, $m, \PREG_OFFSET_CAPTURE) ? mb_strlen(substr($line, 0, $m[0][1])) : -1, $lines);
        $text = '<p>ab cd ef gh ij kl mn op qr st uv wx yz ab cd ef gh ij kl mn op qr st uv wx yz</p>';
        // A triangle 16 columns wide and 4 rows tall, not 8 columns at the size of the image
        $lines = $this->render('<div style="float: left; width: 16ch; height: 4lh; shape-outside: url('.$src.')"></div>'.$text, 30);
        $this->assertSame([5, 9, 13, 17], $start(\array_slice($lines, 0, 4)), 'Stretched to the content box.');
        // Its top margin left to the text
        $lines = $this->render('<div style="float: left; width: 8ch; height: 4lh; margin-top: 2lh; shape-outside: url('.$src.')"></div>'.$text, 30);
        $this->assertSame([0, 0, 3], $start(\array_slice($lines, 0, 3)), 'From the top of the content box.');
    }

    public static function densities(): iterable
    {
        yield [Density::Regular];
        yield [Density::Condensed];
    }

    private function render(string $html, int $width): array
    {
        $terminal = new VirtualTerminal($width, 12);
        $tui = new Tui(null, $terminal);
        $view = (new HtmlBuilder())->build('<style>p { margin: 0 }</style>'.$html);
        $source = $view->getDocument()->saveHtml();
        $owners = iterator_to_array($view->getDocument()->querySelectorAll('div,img,p'));
        $view->getRoot()->setMediaContext(new MediaContext($width, 12, \Symfony\Component\TuiHtml\Style\ColorScheme::Dark, $this->density, false, false));
        $view->mount($tui);
        $tui->start();
        $tui->processRender();
        self::assertSame($source, $view->getDocument()->saveHtml());
        self::assertSame($owners, iterator_to_array($view->getDocument()->querySelectorAll('div,img,p')));
        $buffer = new ScreenBuffer($width, 12);
        $buffer->write($terminal->consumeOutput());

        return array_values(array_filter(array_map('rtrim', explode("\n", $buffer->getScreen())), static fn (string $line) => '' !== $line));
    }
}
