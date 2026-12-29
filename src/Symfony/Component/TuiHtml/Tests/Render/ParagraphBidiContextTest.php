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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\HtmlRenderer\Text\CaretGeometry;
use Symfony\Component\HtmlRenderer\Text\TextSelection;
use Symfony\Component\Tui\Ansi\Bidi;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class ParagraphBidiContextTest extends TestCase
{
    #[RequiresPhpExtension('intl')]
    #[DataProvider('provideSources')]
    public function testParagraphContextKeepsSourceAndBrowserOrderedPaint(string $body, bool $floating, int $columns, array $expected)
    {
        [$view,$lines,$source] = $this->render($body, $floating, $columns);
        $this->assertSame($expected, \array_slice($lines, 0, \count($expected)));
        $this->assertSame($source, $view->getDocument()->saveHtml());
        $result = $view->getSession()->render();
        $p = $view->querySelector('p');
        $this->assertSame('rtl', $result->getComputedStyle($p)['direction']);
    }

    #[DataProvider('provideLogicalSources')]
    public function testOriginalLogicalRowsKeepTheirFloatAndMarkerGeometry(string $body, array $expected)
    {
        [$view, $lines] = $this->render($body, true, 20);
        $this->assertSame($expected, \array_slice($lines, 0, \count($expected)));
    }

    public static function provideLogicalSources(): iterable
    {
        $text = 'aaa bbb ccc ddd eee fff ggg hhh iii jjj';
        yield 'at the left' => ['<p style="text-align: left">'.$text.'</p>', ['F   aaa bbb ccc ddd', '    eee fff ggg hhh', '    iii jjj']];
        yield 'justified' => ['<p style="text-align: justify">'.$text.'</p>', ['F   aaa  bbb ccc ddd', '    eee  fff ggg hhh', '             iii jjj']];
        yield 'a list item, its marker on its right' => ['<ul style="padding: 0 3ch 0 0"><li style="text-align: justify">'.$text.'</li></ul>', ['F   aaa bbb ccc •']];
    }

    public static function provideSources(): iterable
    {
        $body = '<p style="text-align: left">aaa <span dir="ltr">bbb ccc ddd eee fff ggg</span> hhh</p>';
        yield 'original wrapped source' => [$body, true, 20, ['F   aaa bbb ccc ddd', '    eee fff ggg hhh']];
        yield 'contextual punctuation' => [str_replace(['aaa <span', '</span> hhh'], ['aaa: (<span', '</span>) hhh'], $body), true, 20, ['F   aaa: (bbb ccc', '    ddd eee fff ggg)', '    hhh']];
        yield 'without float' => [$body, false, 20, ['aaa bbb ccc ddd eee', 'fff ggg hhh']];
        yield 'nowrap' => [str_replace('text-align: left', 'text-align: left;white-space:nowrap', $body), false, 40, ['aaa bbb ccc ddd eee fff ggg hhh']];
        yield 'original preserved spaces' => ['<p style="white-space: pre-wrap"><b>  אבג abc דהו</b>'."\n".'<a href="http://x">  זחט def יכל</a></p>', true, 20, ['F      והד abc גבא', '       לכי def טחז']];
    }

    public function testDisablingSoftwareBidiLeavesLogicalSourceAndPolicyUnchanged()
    {
        Bidi::setEnabled(false);
        try {
            [$view,$lines] = $this->render('<p style="text-align: left">aaa <span dir="ltr">bbb ccc ddd eee fff ggg</span> hhh</p>', true, 20);
            $this->assertSame(['F   aaa bbb ccc ddd', '    eee fff ggg hhh'], \array_slice($lines, 0, 2));
            $texts = array_values(array_filter($view->getSession()->render()->getDisplayList()->getOperations(), static fn ($op) => 'text' === $op['type'] && str_starts_with($op['text'], 'aaa')));
            // Its letters resolve to an even level: like Chrome, the text is drawn left to right in the rtl paragraph
            $this->assertSame('ltr', $texts[0]['direction']);
        } finally {
            Bidi::setEnabled(null);
        }
    }

    public function testNativeTerminalBidiPolicyDeclinesSoftwareParagraphProjection()
    {
        $before = getenv('TERM_PROGRAM');
        putenv('TERM_PROGRAM=Apple_Terminal');
        Bidi::setEnabled(null);
        try {
            [$view,$lines] = $this->render('<p style="text-align: left">aaa <span dir="ltr">bbb ccc ddd eee fff ggg</span> hhh</p>', true, 20);
            $this->assertTrue(Bidi::terminalReorders());
            $this->assertSame(['F   aaa bbb ccc ddd', '    eee fff ggg hhh'], \array_slice($lines, 0, 2));
            $texts = array_values(array_filter($view->getSession()->render()->getDisplayList()->getOperations(), static fn ($op) => 'text' === $op['type'] && str_starts_with($op['text'], 'aaa')));
            // Its letters resolve to an even level: like Chrome, the text is drawn left to right in the rtl paragraph
            $this->assertSame('ltr', $texts[0]['direction']);
        } finally {
            putenv(false === $before ? 'TERM_PROGRAM' : 'TERM_PROGRAM='.$before);
            Bidi::setEnabled(null);
        }
    }

    #[RequiresPhpExtension('intl')]
    public function testExistingSourceRunUsesContextForCaretHitAndSelection()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>aaa <span>bbb ccc ddd eee fff ggg</span> hhh</p>');
        $p = $document->querySelector('p');
        $span = $p->querySelector('span');
        $source = $document->saveHtml();
        $style = ['font-family' => 'monospace', 'font-size' => '16px', 'line-height' => '16px', 'direction' => 'rtl', 'text-align' => 'left'];
        $ltr = array_replace($style, ['direction' => 'ltr']);
        $selection = new TextSelection(1, 3, true, 'white', 'blue');
        $box = new Box($p, 'block', $style, [new Box($p->firstChild, 'inline', $style, [], 'aaa ', null, $selection), new Box($span, 'inline', $ltr + ['unicode-bidi' => 'isolate'], [new Box($span->firstChild, 'inline', $ltr, [], $span->textContent)]), new Box($p->lastChild, 'inline', $style, [], ' hhh')]);
        $metrics = new TerminalTextMeasurer();
        $layout = (new LayoutEngine($metrics))->layout($box, 160, 128);
        $list = (new Painter($metrics))->paint($layout);
        $result = new RenderingResult($document, new \SplObjectStorage(), $layout, $list, $metrics);
        $first = $layout->children[0];
        while (null === $first->text && $first->children) {
            $first = $first->children[0];
        }
        $this->assertSame([0.0, 8.0, 16.0, 24.0, 32.0], $first->run->caretPositions);
        $this->assertSame($selection, $first->run->selection);
        $this->assertSame([0, 4], [$first->run->start, $first->run->end]);
        $this->assertSame(24.0, CaretGeometry::bounds($first, $metrics)->x);
        foreach ([0, 8, 16, 24, 32] as $offset => $x) {
            $this->assertSame($offset, $result->getTextPosition($p, $x, 8));
        }
        $highlights = array_values(array_filter($list->getOperations(), static fn ($op) => 'rectangle' === $op['type']));
        $this->assertCount(1, $highlights);
        $this->assertSame([8.0, 16.0], [$highlights[0]['x'], $highlights[0]['width']]);
        $this->assertSame($p, $result->getElementAt(4, 8));
        $this->assertSame($source, $document->saveHtml());
    }

    protected function setUp(): void
    {
        Bidi::setEnabled(true);
    }

    protected function tearDown(): void
    {
        Bidi::setEnabled(null);
    }

    private function render(string $body, bool $floating, int $columns): array
    {
        $metrics = new TerminalTextMeasurer();
        $context = new RenderingContext($columns * 8, 128, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], '*{box-sizing:border-box}'.file_get_contents(__DIR__.'/../../Html/Resources/ua.css'));
        $view = (new HtmlBuilder($context))->build('<style>.f { float: left; width: 3ch; height: 3 } p, ul { margin: 0; direction: rtl }</style>'.($floating ? '<div class="f">F</div>' : '').$body);
        $source = $view->getDocument()->saveHtml();
        $tui = new Tui(null, $terminal = new VirtualTerminal($columns, 8));
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $screen = new ScreenBuffer($columns, 8);
            $screen->write($terminal->consumeOutput());

            return [$view, \array_map('rtrim', explode("\n", $screen->getScreen())), $source];
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
