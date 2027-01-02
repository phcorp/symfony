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
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\MediaContext;

#[RequiresPhpExtension('gd')]
final class InlineImageInteropTest extends TestCase
{
    public function testAnImageInALinkIsDrawnInTheLine()
    {
        [$lines, $output] = $this->render('<p style="color: cyan">Go <a href="/home"><img src="'.self::png(16, 16).'" alt="home"> Home</a> now</p>', 30);
        $this->assertSame(['Go ▀▀ Home now'], $lines, 'A row tall, two columns for a square one.');
        $buffer = new ScreenBuffer(30, 6);
        $buffer->write($output);
        $this->assertSame("\x1b[38;2;255;0;0;48;2;0;0;255m", $buffer->getCells()[0][3]['style']);
        $this->assertSame("\x1b[4;38;2;0;255;255m", $buffer->getCells()[0][6]['style']);
    }

    public function testItsProportionsAndTheWrap()
    {
        $lines = $this->render('<p><b>A <img src="'.self::png(16, 16).'" width="64" height="16" alt="banner"> banner</b> in a narrow block</p>', 12)[0];
        $this->assertSame(['A ▀▀▀▀▀▀▀▀', 'banner in a', 'narrow block'], $lines, 'Eight columns for 64 by 16 CSS pixels, wrapped like a word.');
    }

    public function testAnImageAfterALinkInTextEndingWithAnM()
    {
        // The end of the link and the text after it, an image among them, are not a color code
        $this->assertSame(['x ▀▀ m'], $this->render('<p><a href="/a">x</a> <span><img src="'.self::png(16, 16).'" alt="i"></span> m</p>', 20)[0]);
    }

    public function testGeneratedContentDrawsImages()
    {
        $png = self::png(16, 16);
        $css = '<style>a[href^="https:"]::after { content: " " url("'.$png.'") } .new::before { content: url('.$png.') " new " } .gone::before { content: url(missing.png) "!" } li::marker { content: url('.$png.') " " }</style>';
        [$lines, $output] = $this->render($css.'<p>See <a href="https://example.com">site</a>, <span class="new">it</span> <span class="gone">m</span></p><ul><li>item</li></ul>', 40);
        $this->assertSame(['See site ▀▀, ▀▀ new it !m', '▀▀ item'], $lines, 'An image like any content, nothing for one that cannot be read; a marker too.');
        $this->assertMatchesRegularExpression('/\e\]8;[^\a\e]*;https:\/\/example\.com(?:(?!\e\]8;;).)*▀/s', $output, 'Inside its link.');
    }

    public function testTheAddressOfALinkIsNotText()
    {
        [$lines, $output] = $this->render('<p><a href="https://x.test/a&#x100000;b">link</a> <a href="#"><img src="'.self::png(16, 16).'" alt="i"></a></p>', 30);
        $this->assertSame(['link ▀▀'], $lines);
        $this->assertStringContainsString("https://x.test/a􀀀b\x07", $output, 'Its hyperlink as it is.');
    }

    public function testAShadowDoesNotCopyTheImages()
    {
        [, $output] = $this->render('<p style="text-shadow: 2px 1px #00ff00">ab <a href="#"><img src="'.self::png(16, 16).'" alt="i"></a> cd</p>', 30);
        $this->assertSame(2, substr_count($output, '▀'), 'Drawn once, over its shadow, which leaves it out.');
    }

    public function testTheImagesOfThePseudoElementsOfBlocksRowsAndGrids()
    {
        $png = self::png(16, 16);
        $lines = $this->render('<style>.f { display: flex; gap: 1ch } .f::before { content: url('.$png.') "t" } .g { display: grid; grid-template-columns: 1fr 1fr } .g::after { content: "end " url('.$png.') } .b::before { content: url('.$png.') " block" }</style><div class="f"><span>a</span></div><div class="g"><span>x</span></div><div class="b"><p>para</p></div>', 30)[0];
        $this->assertSame(['▀▀t a', 'x              end ▀▀', '▀▀ block', 'para'], $lines, 'An item of a row, of a grid, and the line of a block.');
    }

    public function testMissingImageKeepsItsAlternativeAndSourceWithoutLegacyBrackets()
    {
        $html = '<p>Go <a href="/x"><img src="missing.png" alt="broken"></a> now</p>';
        [$lines] = $this->render($html, 30);
        $this->assertStringContainsString('Go', implode('', $lines));
        $this->assertStringContainsString('broken', implode('', $lines));
        $this->assertStringContainsString('now', implode('', $lines));
        $this->assertStringNotContainsString('[broken]', implode('', $lines));
        $view = (new HtmlBuilder())->build($html);
        $this->assertSame('broken', $view->querySelector('img')->getAttribute('alt'));
        $this->assertSame('missing.png', $view->querySelector('img')->getAttribute('src'));
    }

    public function testSourceImagesRemainAtomicInsideSummaryAndTrackedText()
    {
        $png = self::png(16, 16);
        foreach (['<details><summary><a href="#"><img src="'.$png.'" alt="Icon"></a> More</summary>x</details>', '<p style="letter-spacing: 1ch">ab <a href="#"><img src="'.$png.'" alt="i"></a> cd</p>'] as $html) {
            $view = (new HtmlBuilder())->build($html);
            $source = $view->getDocument()->saveHtml();
            $owner = $view->querySelector('img');
            $result = $view->getSession()->render();
            $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'image' === $op['type']));
            $this->assertCount(1, $images);
            $this->assertSame(16.0, $images[0]['width']);
            $this->assertSame(base64_decode(substr($png, 22)), $images[0]['data']);
            $this->assertSame($owner, $view->querySelector('img'));
            $this->assertSame($source, $view->getDocument()->saveHtml());
        }
    }

    public function testCssFocusPreservesSvgAuthoredAndInheritedCurrentColor()
    {
        $rect = '<rect width="24" height="24" fill="currentColor"/>';
        foreach ([
            ['color="#ff0000"', $rect, '#ff0000'],
            ['', '<g color="#ff0000">'.$rect.'</g>', '#ff0000'],
            ['style="color:inherit"', $rect, '#00ff00'],
            ['style="color:unset"', $rect, '#00ff00'],
            ['style="color:currentColor"', $rect, '#00ff00'],
            ['style="color:initial"', $rect, '#000000'],
        ] as [$attributes, $content, $expected]) {
            $html = '<button autofocus style="color:#00ff00"><svg viewBox="0 0 24 24" '.$attributes.'>'.$content.'</svg> Save</button>';
            $view = (new HtmlBuilder())->build($html);
            $source = $view->getDocument()->saveHtml();
            $button = $view->querySelector('button');
            $view->getSession()->focus($button);
            $result = $view->getSession()->render();
            $this->assertSame($button, $view->getSession()->getFocusedElement());
            $svg = $view->querySelector('svg');
            $coloredOwner = $view->querySelector('g') ?? $svg;
            $this->assertSame($expected, $result->getComputedStyle($coloredOwner)['color']);
            [$lines, $output] = $this->render($html, 40, ColorScheme::Light);
            $this->assertStringContainsString('Save', implode('', $lines));
            $rgb = implode(';', sscanf($expected, '#%2x%2x%2x'));
            $buffer = new ScreenBuffer(40, 6);
            $buffer->write($output);
            $this->assertSame('▄', $buffer->getCells()[0][2]['char']);
            $this->assertStringContainsString('38;2;'.$rgb, $buffer->getCells()[0][2]['style']);
            $this->assertSame($source, $view->getDocument()->saveHtml());
        }
    }

    private static function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width - 1, intdiv($height, 2) - 1, imagecolorallocate($image, 255, 0, 0) ?: 0);
        imagefilledrectangle($image, 0, intdiv($height, 2), $width - 1, $height - 1, imagecolorallocate($image, 0, 0, 255) ?: 0);
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    private function render(string $html, int $width, ?ColorScheme $scheme = null): array
    {
        $terminal = new VirtualTerminal($width, 6);
        $tui = new Tui(null, $terminal);
        // The terminal profile sets the default foreground, the color scheme alone does not: a light terminal draws black
        $metrics = new TerminalTextMeasurer();
        $builder = ColorScheme::Light === $scheme ? new HtmlBuilder(new RenderingContext(640, 384, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], null, ['default' => '#000000'])) : new HtmlBuilder();
        $view = $builder->build('<style>p { margin: 0 }</style>'.$html);
        if (null !== $scheme) {
            $view->getRoot()->setMediaContext(new MediaContext($scheme));
        }
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $output = $terminal->consumeOutput();
        } finally {
            $view->unmount();
            $tui->stop();
        }
        $buffer = new ScreenBuffer($width, 6);
        $buffer->write($output);

        return [array_values(array_filter(\array_map('rtrim', explode("\n", $buffer->getScreen())), static fn (string $line) => '' !== $line)), $output];
    }
}
