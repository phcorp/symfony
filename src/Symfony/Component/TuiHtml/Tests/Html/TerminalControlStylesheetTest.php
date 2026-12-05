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
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class TerminalControlStylesheetTest extends TestCase
{
    #[DataProvider('provideControls')]
    public function testControlPresentationDoesNotRequireDocumentSpacing(string $html, array $expected, Density $density)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(50, 20, ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16)));
        $terminal = new VirtualTerminal(50, 20);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = new ScreenBuffer(50, 20);
            $screen->write($terminal->consumeOutput());
            $rows = array_map(rtrim(...), explode("\n", $screen->getScreen()));
            self::assertSame($expected, \array_slice($rows, 0, \count($expected)));
            $element = $view->getById('p');
            $result = $view->getSession()->render();
            self::assertSame('0', $result->getComputedStyle($element)['border-top-width']);
            self::assertSame('0', $result->getComputedStyle($element)['padding-top']);
            self::assertSame('p', $element->getAttribute('id'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideControls(): iterable
    {
        $cases = [
            'input' => ['<input id="p" value="Text">', ['> Text']],
            'text' => ['<input id="p" type="text" value="Text">', ['> Text']],
            'password' => ['<input id="p" type="password" value="Text">', ['> ••••']],
            'number' => ['<input id="p" type="number" value="3">', ['> 3']],
            'checkbox' => ['<input id="p" type="checkbox">', ['[ ]']],
            'radio' => ['<input id="p" type="radio">', ['( )']],
            'button' => ['<button id="p">Go</button>', ['[ Go ]']],
            'input button' => ['<input id="p" type="button" value="Go">', ['[ Go ]']],
            'select' => ['<select id="p"><option>One</option><option>Two</option></select>', ['One']],
            'listbox' => ['<select id="p" size="3"><option>One</option><option>Two</option></select>', ['→ One', '  Two']],
            'multiple' => ['<select id="p" multiple><option>One</option><option>Two</option></select>', ['[ ] One', '[ ] Two']],
            'textarea' => ['<textarea id="p">Text</textarea>', ['Text']],
            'textarea rows' => ['<textarea id="p" rows="3">Text</textarea>', ['Text']],
        ];
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ($cases as $name => [$html, $expected]) {
                yield $density->name.' '.$name => [$html, $expected, $density];
            }
        }
    }

    public static function provideDensities(): iterable
    {
        yield [Density::Regular];
        yield [Density::Condensed];
    }

    #[DataProvider('provideDensities')]
    public function testCallerUserAgentStylesheetStillReplacesTerminalPresentation(Density $density)
    {
        $ua = 'input{border:0;padding:0;width:12ch;height:1lh}input::before{content:"CUSTOM "}';
        $metrics = new TerminalTextMeasurer();
        $view = (new HtmlBuilder(new RenderingContext(400, 320, $metrics, null, null, new FontStyle('monospace', 16, 16), [], $ua)))->build('<input id="p" value="X">');
        $view->getRoot()->setMediaContext(new MediaContext(50, 20, ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16)));
        $terminal = new VirtualTerminal(50, 20);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            self::assertSame($ua, $view->getSession()->getContext()->userAgentStylesheet);
            $screen = new ScreenBuffer(50, 20);
            $screen->write($terminal->consumeOutput());
            self::assertStringStartsWith('CUSTOM X', $screen->getScreen());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
