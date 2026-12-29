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

final class FloatRowsDocumentTest extends TestCase
{
    private array $mounted = [];

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$tui, $view]) {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testAnInlineTableAfterAFloatKeepsItsOwnColumns()
    {
        $lines = $this->render('<style>.f { float: left; width: 5ch; height: 3 } table { display: inline-table; border-spacing: 0 } td { padding: 0 }</style><div class="f">F</div><table><tr><td>AB</td><td>CD</td></tr></table>', 20);
        $this->assertSame('F     ABCD', rtrim($lines[0]));
    }

    #[DataProvider('alignedBesideFloats')]
    public function testEachLineBesideAFloatIsAlignedInTheRoomOfItsRow(string $side, string $align, array $expected, string $text = 'Yy aa bb cc dd ee ff gg hh ii jj kk ll mm')
    {
        $lines = $this->render('<style>.f { float: '.$side.'; width: 3ch; height: 2 } p { margin: 0; text-align: '.$align.' }</style><div class="f">F</div><p>'.$text.'</p>', 20);
        $this->assertSame($expected, \array_map('rtrim', \array_slice($lines, 0, \count($expected))));
    }

    public static function alignedBesideFloats(): iterable
    {
        yield 'right, beside a right float' => ['right', 'right', ['  Yy aa bb cc dd F', '  ee ff gg hh ii', '         jj kk ll mm']];
        yield 'right, beside a left float' => ['left', 'right', ['F     Yy aa bb cc dd', '      ee ff gg hh ii', '         jj kk ll mm']];
        yield 'center, beside a right float' => ['right', 'center', [' Yy aa bb cc dd  F', ' ee ff gg hh ii', '    jj kk ll mm']];
        yield 'center, beside a left float' => ['left', 'center', ['F    Yy aa bb cc dd', '     ee ff gg hh ii', '    jj kk ll mm']];
        // Justified, each line in the room of its row, below the float in the whole width; the last line of each
        // paragraph, before a forced break and at the end, at the start
        $justified = 'aa bb cc dd ee ff gg hh ii jj kk ll mm nn oo pp q rr ss tt uu<br>vv ww';
        yield 'justified, beside a left float' => ['left', 'justify', ['F   aa  bb  cc dd ee', '    ff  gg  hh ii jj', 'kk  ll mm nn oo pp q', 'rr ss tt uu', 'vv ww'], $justified];
        yield 'justified, beside a right float' => ['right', 'justify', ['aa  bb  cc dd ee F', 'ff  gg  hh ii jj', 'kk  ll mm nn oo pp q', 'rr ss tt uu', 'vv ww'], $justified];
        yield 'a single line, right, beside a right float' => ['right', 'right', ['               Y F'], 'Y'];
        yield 'a single line, center, beside a right float' => ['right', 'center', ['       Y         F'], 'Y'];
    }

    #[RequiresPhpExtension('intl')]
    public function testTheLastLineOfAJustifiedParagraphIsAtTheStartOfItsDirection()
    {
        // Of its first strong character, like unicode-bidi: plaintext, left to right in a block right to left
        $lines = $this->render('<style>p { margin: 0; direction: rtl; unicode-bidi: plaintext; text-align: justify }</style><p>aaa bbb ccc ddd eee fff ggg hhh</p>', 20);
        $this->assertSame(['aaa  bbb ccc ddd eee', 'fff ggg hhh'], \array_map('rtrim', \array_slice($lines, 0, 2)));
    }

    #[RequiresPhpExtension('intl')]
    public function testTextJustifyNoneKeepsTheLinesAtTheStartOfTheirOwnDirection()
    {
        $lines = $this->render('<style>p { margin: 0; direction: rtl; unicode-bidi: plaintext; text-align: justify; text-justify: none }</style><p>aaa bbb ccc ddd eee fff ggg hhh</p>', 20);
        $this->assertSame(['aaa bbb ccc ddd eee', 'fff ggg hhh'], \array_map('rtrim', \array_slice($lines, 0, 2)));
    }

    public function testTheLastLineOfAJustifiedParagraphRunningRightToLeftIsOnItsRight()
    {
        $lines = $this->render('<style>p { margin: 0; direction: rtl; text-align: justify }</style><p>aaa bbb ccc ddd eee fff ggg hhh iii jjj kk</p>', 20);
        $this->assertSame(['aaa  bbb ccc ddd eee', 'fff  ggg hhh iii jjj', '                  kk'], \array_map('rtrim', \array_slice($lines, 0, 3)));
    }

    #[DataProvider('provideHiddenImages')]
    #[RequiresPhpExtension('gd')]
    public function testAFloatHoldingOnlyAnImageNotDrawnLetsWhatFlowsUnderItShow(string $image)
    {
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
        $lines = $this->render('<style>p { margin: 0 }</style><div><div style="border: 1px solid"><div style="float: left; width: 6ch; height: 4">'.str_replace('PNG', $png, $image).'</div><p>In a box,</p></div><p>after</p></div>', 20);
        $this->assertSame('└──────────────────┘', rtrim($lines[2]));
    }

    public static function provideHiddenImages(): iterable
    {
        yield 'display: none' => ['<img src="PNG" style="display: none; width: 2ch; height: 1">'];
        yield 'hidden' => ['<img src="PNG" hidden style="width: 2ch; height: 1">'];
        yield 'visibility: hidden' => ['<img src="PNG" style="visibility: hidden; width: 2ch; height: 1">'];
        yield 'in a box not displayed' => ['<div style="display: none"><img src="PNG" style="width: 2ch; height: 1"></div>'];
        yield 'in a box hidden' => ['<div style="visibility: hidden"><svg width="16" height="16"><rect width="16" height="16"/></svg></div>'];
        yield 'transparent' => ['<img src="PNG" style="opacity: 0; width: 2ch; height: 1">'];
        yield 'in a box of its content hidden' => ['<div style="content-visibility: hidden"><img src="PNG" style="width: 2ch; height: 1"></div>'];
    }

    public function testTheBlankRowsOfLineHeightCountBesideAFloat()
    {
        $screen = $this->render('<style>.f { float: left; width: 4ch; height: 3; border: 1px solid } p { margin: 0; line-height: 2 }</style><div><div class="f">F</div><p>one two three four five six seven eight</p></div>', 20);
        $this->assertSame(['┌──┐ one two three', '│F │', '└──┘ four five six', '', 'seven eight'], \array_map('rtrim', $screen), 'The line on the row below the float takes the whole width.');
    }

    public function testARuleOfAFormattingContextOfItsOwnIsBesideAFloatNotUnderIt()
    {
        $html = '<div style="float: left; width: 6ch; height: 2">F</div><hr style="border-top: 1px solid; %s"><p>after</p>';
        // Its line showing through the cells of the float that draw nothing, like CSS, which paints the float over it
        $this->assertSame('F───────────────────', rtrim($this->render(\sprintf($html, ''), 20)[0]), 'Its whole width, under the float.');
        $this->assertSame('F───────────────────', rtrim($this->render(\sprintf($html, 'overflow: clip'), 20)[0]), 'No formatting context of its own.');
        $this->assertSame('F───────────────────', rtrim($this->render('<style>hr::after { content: ""; display: table; clear: both }</style>'.\sprintf($html, ''), 20)[0]), 'Nor one cleared by its ::after.');
        foreach (['overflow: hidden', 'display: flow-root'] as $declaration) {
            $this->assertMatchesRegularExpression('/^F {6}─+$/u', rtrim($this->render(\sprintf($html, $declaration), 20)[0]), $declaration);
        }
    }

    public function testAFormattingContextOfItsOwnBesideAFloatIsNarrowedNotFlowedAroundIt()
    {
        $html = '<style>p { margin: 0 }</style><div style="float: left; width: 3ch; height: 2">F</div><div style="%s">%s</div>';
        foreach (['overflow: hidden', 'display: flow-root'] as $declaration) {
            $this->assertSame(['F   one two three', '    four five six', '    seven eight nine', '    ten'], \array_map(rtrim(...), \array_slice($this->render(\sprintf($html, $declaration, 'one two three four five six seven eight nine ten'), 20), 0, 4)), $declaration.': its lines beside the float past its end.');
        }
        $this->assertSame(['F   ┌──────────────┐', '    │one two       │', '    └──────────────┘'], \array_map(rtrim(...), \array_slice($this->render(\sprintf($html, 'overflow: hidden; border: 1px solid', 'one two'), 20), 0, 3)), 'Its border beside the float.');
        $this->assertSame('F   B', rtrim($this->render(\sprintf($html, 'display: flow-root', '<p style="clear: both">B</p>'), 20)[0]), 'What clears in it clears its own floats only.');
    }

    public function testTheMarginsOfAFloatOfAWidthAreBesideItsBox()
    {
        $lines = $this->render('<div style="float: left; width: 4ch; margin: 0 2ch; border: 1px solid">A</div><p style="margin: 0">text</p>', 20);
        $this->assertSame(['  ┌──┐   text', '  │A │', '  └──┘'], \array_map(rtrim(...), \array_slice($lines, 0, 3)), 'Its box as wide as its width, the text past its right margin.');
        $lines = $this->render('<div style="float: right; width: 4ch; margin-right: 3ch; border: 1px solid">A</div><p style="margin: 0">text</p>', 20);
        $this->assertSame('text         ┌──┐', rtrim($lines[0]));
    }

    public function testAFloatOfAMaxWidthIsAsWideAsItsContentUpToIt()
    {
        $html = '<div style="float: left; %s; border: 1px solid">%s</div><p style="margin: 0">text</p>';
        $this->assertSame('┌─┐ text', rtrim($this->render(\sprintf($html, 'max-width: 10ch', 'A'), 20)[0]), 'Shrunk to its content.');
        $this->assertSame('┌────────┐ text', rtrim($this->render(\sprintf($html, 'max-width: 10ch', 'one two three four'), 20)[0]), 'Its content wider: all of it, its lines wrapped in it.');
        $this->assertSame('  ┌────────┐   text', rtrim($this->render(\sprintf($html, 'max-width: 10ch; margin: 0 2ch', 'one two three four'), 30)[0]), 'Its margins beside it.');
        $this->assertSame('  ┌──────┐   text', rtrim($this->render(\sprintf($html, 'max-width: 10ch; margin: 0 2ch', 'abcdef'), 30)[0]), 'Narrower than it by less than its margins: its content still.');
        $this->assertSame('┌────────┐ text', rtrim($this->render(\sprintf($html, 'width: 10ch', 'A'), 20)[0]), 'A width: that width.');
        $this->assertSame('┌────┐ text', rtrim($this->render(\sprintf($html, 'width: 10ch; max-width: 6ch', 'A'), 20)[0]), 'A width bound by its max-width.');
    }

    public function testThePercentageMarginsOfAFloatAreSharesOfTheBlockItIsIn()
    {
        foreach (['width: 4ch; ', ''] as $width) {
            $lines = $this->render('<div style="float: left; '.$width.'margin-left: 10%; border: 1px solid">AB</div><p style="margin: 0">text</p>', 20);
            $this->assertSame(['  ┌──┐ text', '  │AB│'], \array_map(rtrim(...), \array_slice($lines, 0, 2)), $width ?: 'Sized by its content.');
        }
    }

    public function testTheTextOfABlockClearedByItsBeforeStaysUnderTheFloatItsMarginsCollapsedWithItsParent()
    {
        $lines = $this->render('<style>.c::before { content: ""; display: block; clear: both } p { margin: 0 }</style><p>x</p><div style="float: left; width: 5ch; height: 4">F</div><section style="margin-top: 1"><div class="c" style="margin-top: 1"><p>cleared</p></div></section><p>end</p>', 20);
        $this->assertSame(['x', 'F', '', '', '', 'cleared', 'end'], \array_map(rtrim(...), \array_slice($lines, 0, 7)));
    }

    public function testAFloatAfterAParagraphGoesUnderItNotBesideItsLastLine()
    {
        $this->assertSame(['x', 'F     after'], \array_map(rtrim(...), \array_slice($this->render('<p>x</p><div style="float: left; width: 5ch">F</div><p>after</p>', 20), 0, 2)));
        $this->assertSame(['Inbox             14'], \array_map(rtrim(...), \array_slice($this->render('<div>Inbox <span style="float: right">14</span></div>', 20), 0, 1)), 'Beside a run of text.');
    }

    public function testTheBorderOfAClearedBlockIsUnderTheFloatsItsMarginTakenInTheClearance()
    {
        $this->assertSame(['F', '', '', 'cleared'], \array_map(rtrim(...), \array_slice($this->render('<div style="float: left; width: 5ch; height: 3">F</div><div style="clear: both; margin-top: 2">cleared</div>', 20), 0, 4)), 'Right under the float, like browsers.');
        $this->assertSame(['F     x', '', '', '', 'cleared'], \array_map(rtrim(...), \array_slice($this->render('<div style="float: left; width: 5ch; height: 2">F</div><p style="margin-bottom: 3">x</p><div style="clear: both; margin-top: 3">cleared</div>', 20), 0, 5)), 'Its margin collapsing with the one above, under the float already.');
    }

    public function testABlockWhoseMarginClearsTheFloatsIsAsWideAsTheBlockUnderThem()
    {
        $this->assertSame(['F     x', '', '', '', 'long text that is', 'quite long'], \array_map(rtrim(...), \array_slice($this->render('<div style="float: left; width: 5ch; height: 2">F</div><p>x</p><div style="clear: left; margin-top: 3">long text that is quite long</div>', 20), 0, 6)));
    }

    public function testAClearedFloatGoesBelowTheFloatsItClearsTheFlowWhereItIs()
    {
        $this->assertSame(['A     text', '', 'B'], \array_map(rtrim(...), \array_slice($this->render('<div style="float: left; width: 5ch; height: 2">A</div><div style="float: left; clear: left; width: 5ch">B</div><p>text</p>', 20), 0, 3)));
    }

    public function testAFloatGoingOnPastItsBlockIsDrawnWithTheFilterOfTheBlock()
    {
        $terminal = new VirtualTerminal(20, 8);
        $tui = new Tui(null, $terminal);
        $this->record($this->builder()->build('<div style="filter: grayscale(1)"><div style="float: left; width: 6ch; height: 3; color: red">RED</div><p>in</p></div><p>after</p>')->mount($tui), $tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(20, 8);
        $buffer->write($terminal->consumeOutput());
        $this->assertStringNotContainsString("\x1b[31m", $buffer->getStyledScreen(), 'Gray, like the rest of the block.');
        $this->assertStringStartsWith('RED', $buffer->getScreen());
        $cells = \Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot::normalize($buffer->getStyledScreen(), 20, 8);
        foreach ([0, 1, 2] as $column) {
            $this->assertSame([54, 54, 54], $cells[0][$column][1]);
        }
    }

    public function testAFloatedLegendIsInTheFieldsetNotInItsBorder()
    {
        $html = '<style>fieldset { border: 1px solid } p { margin: 0 } .float { float: left; width: 100%% } .float + * { clear: left }</style><fieldset><legend class="%s">Title</legend><p>body</p></fieldset>';
        $screen = fn (string $class) => \array_map(rtrim(...), \array_slice($this->render(\sprintf($html, $class), 20), 0, 4));
        $this->assertSame(['┌─ Title ──────────┐', '│ body             │', '└──────────────────┘'], $screen(''), 'In the top border.');
        $this->assertSame(['┌──────────────────┐', '│  Title           │', '│ body             │', '└──────────────────┘'], $screen('float'), 'Floated, like the legend of Bootstrap: a block of the fieldset, like browsers.');
    }

    public function testTheLinesBesideAFloatAreCutToTheRoomOfEachFrame()
    {
        // The same lines of a box between floats, cut to the room they leave at each width of the terminal, and to the
        // same one again: the float after it where the room ends
        $html = '<div style="float: left; width: 3ch">L</div><div style="float: right; width: 3ch">R</div><div style="overflow: hidden; width: 6ch; border: 1px solid">mid</div><p>after</p>';
        $terminal = new VirtualTerminal(20, 8);
        $tui = new Tui(null, $terminal);
        $this->record($this->builder()->build($html)->mount($tui), $tui);
        $tui->start();
        foreach ([20, 30, 20, 12] as $columns) {
            $terminal->simulateResize($columns, 8);
            $terminal->clearOutput();
            $tui->requestRender(true);
            $tui->processRender();
            $buffer = new ScreenBuffer($columns, 8);
            $buffer->write($terminal->getOutput());
            $this->assertSame($this->render($html, $columns), explode("\n", $buffer->getScreen()), 'At '.$columns.' columns.');
        }
    }

    private function builder(): HtmlBuilder
    {
        $metrics = new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer();
        $context = new \Symfony\Component\HtmlRenderer\RenderingContext(160, 128, $metrics, null, new \Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics($metrics), new \Symfony\Component\HtmlRenderer\Font\FontStyle('monospace', 16, 16), [], '* { box-sizing: border-box }'.file_get_contents(__DIR__.'/../../Html/Resources/ua.css'));

        return new HtmlBuilder($context);
    }

    private function render(string $html, int $columns, int $rows = 8): array
    {
        $terminal = new VirtualTerminal($columns, $rows);
        $tui = new Tui(null, $terminal);
        $this->record($this->builder()->build($html)->mount($tui), $tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer($columns, $rows);
        $buffer->write($terminal->consumeOutput());

        return explode("\n", $buffer->getScreen());
    }

    private function record(\Symfony\Component\TuiHtml\Html\HtmlView $view, Tui $tui): void
    {
        $this->mounted[] = [$tui, $view];
    }
}
