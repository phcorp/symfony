<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html\Element;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class NewElementsTest extends TestCase
{
    public function testButton()
    {
        $view = (new HtmlBuilder())->build('<button id="b">  Save   now </button>');
        $button = $view->getById('b');
        $this->assertSame('button', $button->localName);
        $this->assertSame('[  Save now  ]', trim($this->render('<button id="b">  Save   now </button>', 20)), 'Its text, its spaces collapsed, in the brackets of the terminal look: like Chrome, a space of the text stays after the preserved one of a bracket.');
        $this->assertSame('[ Save ]', trim($this->render('<button id="b">Save</button>', 20)), 'A text with no space at its edges sits one space from the brackets.');
    }

    public function testImagesShowTheirTextAlternative()
    {
        $screen = $this->render('<div id="d"><img alt="A cat"><img alt=""><img><svg aria-label="Logo"><circle/></svg><video title="Intro"></video><canvas></canvas><iframe></iframe></div>', 60);
        $lines = array_values(array_filter(explode("\n", $screen), static fn (string $line) => '' !== $line));
        $this->assertSame('  A cat', $lines[0], 'In the line of the text around it, like Chrome: its broken image indicator (two cells) and its alternative; nothing without one.');
        $this->assertSame('[Intro]', $lines[1], 'A video that cannot play: its title, as a caption.');
        $this->assertStringNotContainsString('Logo', $screen, 'Like Chrome, an <svg> draws its shapes, not its aria-label.');
        $screen = $this->render('<p id="p">A <a href="/"><svg><title>home</title><path/></svg> Home</a> <img alt="cat" style="display: block"> <svg aria-hidden="true" aria-label="x"></svg></p>', 60, 30);
        $lines = array_values(array_filter(explode("\n", $screen), static fn (string $line) => '' !== $line));
        $this->assertMatchesRegularExpression('/^A +Home$/', $lines[0], 'Like Chrome, the <title> of an <svg> is not drawn: its box of 300 by 150 pixels is, in the line.');
        $this->assertSame('  cat', $lines[1], 'A block of its own when displayed as one.');
        $this->assertCount(2, $lines, 'Nothing when hidden.');
        $this->assertStringNotContainsString('x', $screen);
        $screen = $this->render("<p id=\"p\"><svg><title>a\x1b]0;title\x07b</title></svg></p>", 40);
        $this->assertSame('', trim($screen), 'Data: neither its <title> nor its control bytes are drawn.');
        $matrix = json_decode(file_get_contents(\dirname(__DIR__, 3).'/Resources/compatibility.json'), true);
        foreach (['img', 'svg', 'video', 'canvas', 'iframe'] as $element) {
            $this->assertNotSame('unsupported', $matrix['html.elements.'.$element]['level'], 'Embedded content is not reported as unsupported.');
        }
    }

    #[RequiresPhpExtension('gd')]
    public function testThePosterOfAVideoAndTheImagesOfObjectsAreDrawn()
    {
        $image = imagecreatetruecolor(16, 16);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 0, 0) ?: 0);
        ob_start();
        imagepng($image);
        $png = 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
        $screen = $this->render('<video poster="'.$png.'" title="Intro">Your browser cannot play it</video><video title="No poster">Fallback</video><video poster="missing.png" title="Broken"></video>', 20);
        $this->assertSame("▀▀\nFallback\n[Broken]", trim($screen), 'Its poster over its fallback content, like a browser that plays videos; else as before.');
        $screen = $this->render('<object data="'.$png.'" type="image/png">Fallback</object><object data="'.$png.'">Untyped</object><object data="report.pdf" type="application/pdf">PDF fallback</object><object data="'.$png.'" type="text/html">HTML</object><embed src="'.$png.'" title="Embedded">', 20);
        $this->assertSame("▀▀\n▀▀\nPDF fallback\nHTML\n▀▀", trim($screen), 'The image an <object> or an <embed> holds, unless its type is another.');
    }

    public function testLabelWrappingABoxPutsTheTextNextToIt()
    {
        $screen = $this->render('<label><input type="checkbox" checked> Remember me</label><label><input type="radio"> Small</label>', 40);
        $this->assertMatchesRegularExpression('/^\[x\] Remember me$/m', $screen);
        $this->assertMatchesRegularExpression('/^\( \) Small$/m', $screen);
    }

    private function render(string $html, int $columns, int $rows = 20): string
    {
        $terminal = new VirtualTerminal($columns, $rows);
        $tui = new Tui(null, $terminal);
        (new HtmlBuilder())->build($html)->mount($tui);
        $tui->start();
        $tui->processRender();
        $tui->stop();
        $screen = new ScreenBuffer($columns, $rows);
        $screen->write($terminal->getOutput());

        return implode("\n", \array_map('rtrim', explode("\n", $screen->getScreen())));
    }
}
