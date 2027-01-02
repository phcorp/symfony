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
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;

final class BlockGeneratedContentTest extends TestCase
{
    public function testABlockDrawsItsBeforeAndAfterOnLinesOfTheirOwn()
    {
        $terminal = new VirtualTerminal(30, 10);
        $tui = new Tui(null, $terminal);
        $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>section::before { content: "Before " attr(data-x) } section::after { content: "After" } .row { display: flex; gap: 1ch } .row::before { content: "item" }</style><section data-x="1"><p>One</p><button id="b">Go</button></section><div class="row"><p>Row</p></div>')->mount($tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(30, 10);
        $buffer->write($terminal->consumeOutput());
        // Like Chrome: the ::after is inline, in the line of the button before it
        $this->assertSame(['Before 1', 'One', '[ Go ]After', 'item Row'], \array_slice(\array_map('rtrim', explode("\n", $buffer->getScreen())), 0, 4));
        $this->assertSame(32.0, $view->getSession()->render()->getBounds($view->getById('b'))[0]->y, 'The children are tracked below the ::before line.');
        $tui->stop();
    }

    public function testTheTextOfABlockCarriesItsBeforeAndAfterInline()
    {
        $terminal = new VirtualTerminal(30, 10);
        $tui = new Tui(null, $terminal);
        \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()
            ->build(
                '<style>p { margin: 0 } .x::before { content: "["; color: red } .x::after { content: "]" }'
                .' .table::before { content: "-"; display: table }</style><div class="x">text <b>bold</b></div>'
                .'<div class="x">start<p>para</p>end</div><div class="x"><p>blocks</p></div>'
                .'<div class="table">tabled</div>',
            )
            ->mount($tui);
        $tui->start();
        $tui->processRender();
        $output = $terminal->consumeOutput();
        $buffer = new ScreenBuffer(30, 10);
        $buffer->write($output);
        $this->assertSame(['[text bold]', '[start', 'para', 'end]', '[', 'blocks', ']', '-', 'tabled'], \array_slice(\array_map('rtrim', explode("\n", $buffer->getScreen())), 0, 9), 'In its text when it starts or ends with it, like CSS; lines of their own beside blocks, or when they are blocks.');
        $this->assertStringContainsString("\e[0;38;2;255;0;0m[\e[0;38;2;229;229;229mtext", $output, 'In the style of the ::before of the block.');
        $tui->stop();
    }

    public function testAHiddenBeforeKeepsItsRoomInTheLineAndABlockOneNone()
    {
        $terminal = new VirtualTerminal(30, 10);
        $tui = new Tui(null, $terminal);
        \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()
            ->build(
                '<style>p { margin: 0 }'
                .' .tab [data-content]::before { content: attr(data-content); display: block; height: 0; visibility: '
                .'hidden; font-weight: 600 } .gap::before { content: "AB"; visibility: hidden }</style><p class="tab">'
                .'<a href="#"><span data-content="Code">Code</span></a> <span data-content="Issues">Issues</span></p>'
                .'<p><span class="gap">x</span></p><p class="gap">y</p>',
            )
            ->mount($tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(30, 10);
        $buffer->write($terminal->consumeOutput());
        $this->assertSame(['Code', 'Issues', '  x', '  y'], \array_slice(\array_map('rtrim', explode("\n", $buffer->getScreen())), 0, 4), 'Drawn as spaces, as wide; a block of no height breaks the line of the inline it is in, like Chrome.');
        $tui->stop();
        $terminal = new VirtualTerminal(30, 10);
        $tui = new Tui(null, $terminal);
        \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>ul { list-style-position: inside; margin: 0; padding: 0 } .a::before { content: "x"; visibility: hidden } .b::before { content: "x"; visibility: hidden; display: block }</style><ul><li class="a">one</li><li class="b">two</li></ul>')->mount($tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(30, 10);
        $buffer->write($terminal->consumeOutput());
        $this->assertSame(['•  one', '•', '', 'two'], \array_slice(\array_map('rtrim', explode("\n", $buffer->getScreen())), 0, 4), 'The marker inside is drawn still, on a line of its own before the block, like Chrome.');
        $tui->stop();
    }

    public function testInAFlexRowTheyAreItems()
    {
        $terminal = new VirtualTerminal(30, 10);
        $tui = new Tui(null, $terminal);
        \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()
            ->build(
                '<style>.row { display: flex; gap: 1ch } .row::before { content: "→"; color: red }'
                .' .row::after { content: "←" } .end { display: flex; justify-content: space-between; width: 20ch }'
                .' .end::after { content: "▾" }</style><div class="row"><span>a</span><span>b</span></div>'
                .'<div class="end"><span>Menu</span></div>',
            )
            ->mount($tui);
        $tui->start();
        $tui->processRender();
        $output = $terminal->consumeOutput();
        $buffer = new ScreenBuffer(30, 10);
        $buffer->write($output);
        $this->assertSame(['→ a b ←', 'Menu               ▾'], \array_slice(\array_map('rtrim', explode("\n", $buffer->getScreen())), 0, 2), 'Spaced like the others, pushed to the end by space-between.');
        $this->assertStringContainsString("\e[0;38;2;255;0;0m→", $output, 'In their style.');
        $tui->stop();
        $terminal = new VirtualTerminal(30, 10);
        $tui = new Tui(null, $terminal);
        \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>.row { display: flex; gap: 1ch } .row::after { content: "▸"; margin-left: 2ch } .caret::after { content: ""; border: 4px solid transparent; border-top-color: red; margin-left: 2ch }</style><div class="row"><span>a</span></div><div class="row caret"><span>a</span></div>')->mount($tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(30, 10);
        $buffer->write($terminal->getOutput());
        $this->assertSame(['a   ▸', 'a   ▾'], \array_slice(\array_map('rtrim', explode("\n", $buffer->getScreen())), 0, 2), 'A glyph written as the content keeps its margin, like the one its borders draw.');
        $tui->stop();
    }

    public function testInAGridTheyAreItemsPlacedLikeTheOthers()
    {
        $terminal = new VirtualTerminal(30, 10);
        $tui = new Tui(null, $terminal);
        \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>.g { display: grid; grid-template-columns: 6ch 6ch; gap: 0 1ch } .g::before { content: "head"; grid-column: 1 / -1 } .g::after { content: "end" }</style><div class="g"><span>a</span><span>b</span><span>c</span></div>')->mount($tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(30, 10);
        $buffer->write($terminal->consumeOutput());
        $this->assertSame(['head', 'a      b', 'c      end'], \array_slice(\array_map('rtrim', explode("\n", $buffer->getScreen())), 0, 3), 'The first across both columns, the last after the children.');
        $tui->stop();
    }

    public function testEmptyAndHiddenOnesDrawNothingLikeAClearfix()
    {
        $terminal = new VirtualTerminal(30, 10);
        $tui = new Tui(null, $terminal);
        \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>.row::before, .row::after { content: " "; display: table } .old::after { content: "."; visibility: hidden; height: 0 }</style><div class="row"><p>One</p></div><div class="old"><p>Two</p></div><p>Three</p>')->mount($tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(30, 10);
        $buffer->write($terminal->consumeOutput());
        $this->assertSame(['One', 'Two', '', 'Three'], \array_slice(\array_map('rtrim', explode("\n", $buffer->getScreen())), 0, 4), 'An inline hidden ::after still makes a line, its height ignored, like Chrome.');
        $tui->stop();
    }

    #[DataProvider('provideControlCharacterContent')]
    public function testEscapedControlCharactersOfTheContentAreNotWritten(string $rule)
    {
        $terminal = new VirtualTerminal(30, 10);
        $tui = new Tui(null, $terminal);
        \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>section { position: relative } '.$rule.'</style><section><p>One</p></section>')->mount($tui);
        $tui->start();
        $tui->processRender();
        $output = $terminal->consumeOutput();
        $tui->stop();

        $this->assertStringNotContainsString("\x1b]52", $output);
        $this->assertStringNotContainsString("\x1b]8;", $output, 'The page has no link.');
        $this->assertStringNotContainsString("\x1b[2J", $output);
        $this->assertStringNotContainsString("\xc2\x9b", $output);
        $this->assertStringNotContainsString("\x07", $output);
    }

    public static function provideControlCharacterContent(): iterable
    {
        yield 'OSC 52 in flow' => ['section::before { content: "\1b]52;c;aGk=\7x" }'];
        yield 'C1 CSI in flow' => ['section::before { content: "\9b 2Jx" }'];
        yield 'OSC 52 absolute' => ['section::before { content: "\1b]52;c;aGk=\7x"; position: absolute; top: 0; left: 0 }'];
        yield 'CSI fixed' => ['section::after { content: "\1b[2Jx"; position: fixed; bottom: 0; right: 0 }'];
        yield 'OSC 8 absolute' => ['section::before { content: "\1b]8;;javascript:x\1b\\\\link\1b]8;;\1b\\\\"; position: absolute; top: 0; left: 0 }'];
    }
}
