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

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

#[RequiresPhpExtension('gd')]
final class ImageDocumentTest extends TestCase
{
    public function testTheSizeFollowsTheImageWithinTheRoom()
    {
        $image = self::url(self::png(32, 16));
        $this->assertSame([4, 1], self::measure('<img src="'.$image.'">', 40), '8 pixels per column, square pixels.');
        $this->assertSame([10, 3], self::measure('<img src="'.$image.'" width="80">', 40));
        $this->assertSame([12, 3], self::measure('<img src="'.$image.'" height="48">', 40), 'The width follows the height.');
        $this->assertSame([2, 3], self::measure('<img src="'.$image.'" width="80">', 2), 'Like Chrome, as large as it is in a narrower room: the terminal shows what fits.');
        $this->assertSame([1, 1000], self::measure('<img src="'.self::url(self::png(1, 2)).'" width="8" height="1599999984">', 40, 1100), 'At most 1000 rows, like the box.');
        $this->assertSame([1, 1000], self::measure('<img src="'.self::url(self::png(1, 4000)).'">', 40, 1100));
    }

    public function testObjectPositionPlacesTheImageInItsBox()
    {
        // Red on the left, blue on the right: two columns
        $image = self::url(self::png(16, 16, static function (\GdImage $image) {
            imagefilledrectangle($image, 0, 0, 7, 15, imagecolorallocate($image, 255, 0, 0));
            imagefilledrectangle($image, 8, 0, 15, 15, imagecolorallocate($image, 0, 0, 255));
        }));
        $render = static function (int $columns, ?string $position) use ($image): array {
            [$lines, , $cells] = self::render('<img src="'.$image.'" style="display: block; width: '.$columns.'ch; height: 1lh; object-fit: none'.(null === $position ? '' : '; object-position: '.$position).'">', 10, 3);

            return [mb_str_pad($lines[0] ?? '', $columns), $cells[0]];
        };
        $this->assertSame('  ▀▀  ', $render(6, null)[0], 'Centered by default.');
        $this->assertSame('▀▀    ', $render(6, 'left')[0], 'left');
        $this->assertSame('    ▀▀', $render(6, 'right')[0], 'right');
        $this->assertSame('      ', $render(6, '-1000000000px')[0], 'Far outside: nothing drawn, nothing more allocated.');
        $this->assertSame('      ', $render(6, '1000000000px')[0]);
        // The color the cell is drawn with
        $this->assertStringContainsString('38;2;255;0;0', $render(1, 'left')[1][0]['style'], 'Cut: the left part.');
        $this->assertStringContainsString('38;2;0;0;255', $render(1, 'right')[1][0]['style'], 'Cut: the right part.');
    }

    public function testWhatCannotBeDecodedShowsItsAlternative()
    {
        [$lines] = self::render('<img src="data:,not%20an%20image" alt="A chart">', 40, 3);
        $this->assertSame(['  A chart'], $lines, 'Like Chrome, its broken image indicator (two cells) and its alternative, the text that names it.');
        $this->assertSame([], self::render('<img src="data:," alt="">', 40, 3)[0]);
        $huge = self::png(1, 1);
        $huge = substr_replace($huge, pack('NN', 100000, 100000), 16, 8);
        $this->assertSame(['  huge'], self::render('<img src="'.self::url($huge).'" alt="huge">', 40, 3)[0], 'The size is checked before decoding.');
    }

    public function testPictureSourcesFollowTheMedia()
    {
        $images = ['dark.png' => self::png(8, 2), 'narrow.png' => self::png(16, 2), 'light.png' => self::png(24, 2)];
        $read = [];
        $view = self::view('<picture id="pic">
            <source media="(prefers-color-scheme: dark)" srcset="dark.png 1x, dark@2x.png 2x">
            <source media="(max-width: 30)" srcset="narrow.png">
            <source media="screen { } p" srcset="dark.png">
            <source srcset="missing.png" type="image/avif">
            <img src="light.png" alt="Logo">
        </picture>', static function (string $src) use ($images, &$read): string {
            $read[] = $src;

            return $images[$src] ?? throw new \RuntimeException('Not found.');
        });
        $this->assertSame([], $read, 'Built, nothing is read: what is drawn is.');
        $terminal = new VirtualTerminal(40, 6);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        // The images are 1, 2 and 3 columns wide: the half blocks drawn say which one is shown
        $buffer = new ScreenBuffer(40, 6);
        $shown = static function () use ($tui, $terminal, $buffer): string {
            $tui->requestRender(true);
            $tui->processRender();
            $buffer->write($terminal->consumeOutput());

            return $buffer->getScreen();
        };
        $view->getRoot()->setMediaContext(new MediaContext(80, 24, ColorScheme::Dark));
        $tui->start();
        $this->assertSame(1, mb_substr_count($shown(), '▀'), 'Dark: the first source.');
        $this->assertSame(['dark.png'], $read, 'Its 1x candidate only.');
        $view->getRoot()->setMediaContext(new MediaContext(80, 24, ColorScheme::Light));
        $screen = $shown();
        $this->assertSame(0, mb_substr_count($screen, '▀'), 'Light and wide: like Chrome, the AVIF source, the one with braces matching no media; missing, its image is broken.');
        $this->assertStringContainsString('Logo', $screen, 'The alternative of the <img> it stands for.');
        $terminal->simulateResize(20, 6);
        $view->getRoot()->setMediaContext(new MediaContext(20, 6, ColorScheme::Light));
        $this->assertSame(2, mb_substr_count($shown(), '▀'), 'Narrow: the second source.');
        $tui->stop();
    }

    public function testTheSelectorsOfThePageDoNotSeeHowAPictureSwitchesItsSources()
    {
        $view = self::view('<style>img:not([class]) { padding-left: 4ch }</style><picture><source srcset="a.png"><img src="b.png" alt="B"></picture>', static fn (string $src): string => self::png(8, 2));
        $terminal = new VirtualTerminal(20, 4);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(20, 4);
        $buffer->write($terminal->consumeOutput());
        $tui->stop();
        $this->assertSame(4, mb_strpos($buffer->getScreen(), '▀'), 'The source shown has no class, like the <img> it stands for.');
        $this->assertNull($view->querySelector('img')->getAttribute('class'));
    }

    public function testTheCandidateOfASrcsetFollowsTheDensity()
    {
        $images = ['one.png' => self::png(8, 2), 'two.png' => self::png(16, 2), 'three.png' => self::png(24, 2)];
        $read = [];
        $view = self::view('<img id="x" src="one.png" srcset="three.png 3x, two.png 2x, one.png 1x" alt="X">', static function (string $src) use ($images, &$read): string {
            $read[] = $src;

            return $images[$src] ?? throw new \RuntimeException('Not found.');
        });
        $this->assertSame([], $read, 'Built, nothing is read: the candidate drawn is.');
        $terminal = new VirtualTerminal(40, 6);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        // Like Chrome, each candidate is drawn at its density, as wide as the others: the one read says which one is shown
        $shown = static function (int $cellHeight) use ($view, $tui, &$read): string {
            $view->getRoot()->setMediaContext(new MediaContext(80, 24, ColorScheme::Dark, Density::Regular, false, false, false, new CellSize(8, $cellHeight)));
            $tui->requestRender(true);
            $tui->processRender();

            return $read[array_key_last($read)];
        };
        $tui->start();
        $this->assertSame('one.png', $shown(16), '1dppx: the 1x candidate.');
        $this->assertNotContains('three.png', $read, 'Not drawn, not read.');
        $this->assertSame('two.png', $shown(32), '2dppx: the 2x one.');
        $this->assertSame('three.png', $shown(40), '2.5dppx: the smallest one at least as dense, 3x.');
        $this->assertSame('three.png', $shown(64), 'Denser than all: the densest.');
        $tui->stop();
        $read = [];
        $sizes = static fn (int $columns, int $cellHeight): string => self::lastRead('<img src="s.png" srcset="s.png 400w, l.png 800w" sizes="(max-width: 30) 100px, 400px">', $columns, $cellHeight);
        $this->assertSame('s.png', $sizes(20, 32), 'Width descriptors: densities of the px length of sizes, 4x and 8x of 100px.');
        $this->assertSame('l.png', $sizes(80, 32), '1x and 2x of 400px.');
        $this->assertSame('l.png', self::lastRead('<img src="s.png" srcset="s.png 400w, l.png 800w">', 80, 16), 'Without sizes, like Chrome, the width of the viewport: 640px wants the 800w one.');
        $this->assertSame('x.png', self::lastRead('<img srcset="data:image/png;base64,AA,BB 2x, x.png">', 80, 16), 'A URL holds commas: the 1x candidate is the second.');
    }

    public function testImgElements()
    {
        $png = self::png(16, 16);
        $loaded = [];
        $view = self::view('<img id="data" src="'.self::url($png).'" alt="Data" width="80" height="48"><img id="file" src="logo.png" alt="Logo"><img id="missing" src="missing.png" alt="Gone"><img id="none" alt="No src">', static function (string $src) use ($png, &$loaded): string {
            $loaded[] = $src;

            return 'missing.png' === $src ? throw new \RuntimeException('Not found.') : $png;
        });
        $terminal = new VirtualTerminal(40, 6);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(40, 6);
        $buffer->write($terminal->consumeOutput());
        $tui->stop();
        $bounds = $view->getSession()->render()->getBounds($view->getById('data'))[0];
        $this->assertSame([10.0, 3.0], [$bounds->width / 8, $bounds->height / 16], 'width and height are CSS pixels.');
        $this->assertNotSame([], $view->getSession()->render()->getBounds($view->getById('file')));
        $this->assertSame(['logo.png', 'missing.png'], $loaded, 'data: URLs need no loader, and each image is read once.');
        // The images drawn and the text alternatives, in a line
        $this->assertMatchesRegularExpression('/▀▀  Gone  No src/', $buffer->getScreen(), 'A loader that throws: like Chrome, its indicator and the alt text, in the line of the text around it.');
        $matrix = json_decode(file_get_contents(\dirname(__DIR__, 2).'/Resources/compatibility.json'), true);
        $this->assertSame('partial', $matrix['html.elements.img']['level'], 'The support note of images.');
        [$lines] = self::render('<p><img id="file" src="logo.png" alt="Logo"></p>', 40, 3);
        $this->assertSame(['  Logo'], $lines, 'Without a loader, no file is read: its alternative.');
    }

    private static function view(string $html, ?\Closure $loader = null): HtmlView
    {
        $metrics = new TerminalTextMeasurer();

        return new HtmlBuilder(new RenderingContext(640, 384, $metrics, null === $loader ? null : new ResourceLoader($loader), new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16)))->build('<style>body, p { margin: 0 }</style>'.$html);
    }

    /**
     * @return array{list<string>, string, array} The lines up to the last one drawn, the output and the cells
     */
    private static function render(string $html, int $columns, int $rows): array
    {
        $terminal = new VirtualTerminal($columns, $rows);
        $tui = new Tui(null, $terminal);
        self::view($html)->mount($tui);
        $tui->start();
        $tui->processRender();
        $output = $terminal->getOutput();
        $tui->stop();
        $buffer = new ScreenBuffer($columns, $rows);
        $buffer->write($output);
        $lines = array_map('rtrim', explode("\n", $buffer->getScreen()));
        while ($lines && '' === $lines[array_key_last($lines)]) {
            array_pop($lines);
        }

        return [$lines, $output, $buffer->getCells()];
    }

    /**
     * @return array{int, int} The columns and the rows of half blocks drawn
     */
    private static function measure(string $html, int $columns, int $rows = 10): array
    {
        $width = $height = 0;
        foreach (self::render($html, $columns, $rows)[0] as $line) {
            if ($cells = mb_substr_count($line, '▀') + mb_substr_count($line, '▄') + mb_substr_count($line, '█')) {
                ++$height;
                $width = max($width, $cells);
            }
        }

        return [$width, $height];
    }

    private static function lastRead(string $html, int $columns, int $cellHeight): ?string
    {
        $read = [];
        $view = self::view($html, static function (string $src) use (&$read): string {
            $read[] = $src;

            return self::png(8, 2);
        });
        $view->getRoot()->setMediaContext(new MediaContext($columns, 6, ColorScheme::Dark, Density::Regular, false, false, false, new CellSize(8, $cellHeight)));
        $tui = new Tui(null, new VirtualTerminal($columns, 6));
        $view->mount($tui);
        $tui->start();
        $tui->processRender();
        $tui->stop();

        return $read ? $read[array_key_last($read)] : null;
    }

    private static function url(string $data): string
    {
        return 'data:image/png;base64,'.base64_encode($data);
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
