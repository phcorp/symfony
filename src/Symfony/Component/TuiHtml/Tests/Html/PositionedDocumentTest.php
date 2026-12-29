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
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class PositionedDocumentTest extends TestCase
{
    private array $mounted = [];

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$tui, $view]) {
            $view->unmount();
            $tui->stop();
        }
    }

    public function testAbsoluteElementsAreDrawnOverTheFlow()
    {
        [$tui, $view, $screen] = $this->mount('<style>.menu { position: relative } .drop { position: absolute; top: 100%; left: 2 }</style><div class="menu" id="menu"><p>Menu</p><p class="drop" id="drop">Drop</p></div><p>first line</p><p>second line</p>');
        $lines = $screen();
        $this->assertSame('Menu', rtrim($lines[0]), 'It takes no room in the flow.');
        $this->assertSame('fiDropline', rtrim($lines[1]), 'Below its containing block, over the text.');
        $this->assertSame('second line', rtrim($lines[2]));
        $this->assertSame([1, 2, 4, 1], self::rect($tui, $view, 'drop'));
        $this->assertSame('drop', $view->getRoot()->handlePointerAt(1, 3)?->id, 'The pointer finds it first.');
    }

    public function testAnEmptyContainingBlockIsWhereItWouldBeInTheFlow()
    {
        // Like an empty <div class="position-relative"> of Bootstrap holding a badge or a menu: no rows, but a place
        [$tui, $view, $screen] = $this->mount('<p>one</p><p>two</p><div style="position: relative; padding: 0 1"><p id="drop" style="position: absolute; top: 0; left: 2">Drop</p></div><p>three three</p>');
        $lines = $screen();
        $this->assertSame(['one', 'two', 'thDropthree'], \array_map(rtrim(...), \array_slice($lines, 0, 3)));
        $this->assertSame([2, 2, 4, 1], self::rect($tui, $view, 'drop'));
    }

    public function testAnElementPlacedPastItsContainingBlockKeepsItsWords()
    {
        // Like a badge of Bootstrap at start-100: no room left in its containing block, over its right border, the word overflows it unbroken
        [$tui, $view, $screen] = $this->mount('<div style="position: relative; display: inline-block; border: 1px solid">Inbox<span id="badge" style="position: absolute; top: 0; left: 100%">99+</span></div>');
        $this->assertSame(['┌─────┐', '│Inbox99+', '└─────┘'], \array_map(rtrim(...), \array_slice($screen(), 0, 3)));
        $this->assertSame([1, 6, 3, 1], self::rect($tui, $view, 'badge'));
    }

    public function testARelativeElementAfterAnAbsoluteOneIsDrawnOverIt()
    {
        // Like the label of a divider of Tailwind over the line placed under it: positioned elements in document order
        [, , $screen] = $this->mount('<div style="position: relative"><div style="position: absolute; inset: 0"><div style="border-top: 1px solid"></div></div><div style="position: relative; display: flex; justify-content: center"><span style="background: black; padding: 0 1ch">or</span></div></div>');
        $this->assertSame('──────── or ────────', rtrim($screen()[0]));
    }

    public function testAFullScreenOverlayOfAPercentageLeastHeightCentersItsBox()
    {
        // Like the modal of Pico: fixed over the screen, min-height: 100%, its article in the middle
        [, , $screen] = $this->mount('<p>page</p><div style="position: fixed; inset: 0; display: flex; align-items: center; justify-content: center; min-height: 100%"><b>modal</b></div>');
        $this->assertSame(4, array_search('modal', \array_map(trim(...), $screen()), true), 'In the middle of the 10 rows.');
    }

    public function testFixedElementsAreAtTheirInsetsFromTheScreen()
    {
        [$tui, $view, $screen] = $this->mount('<style>.toast { position: fixed; right: 1; bottom: 0 } .low { position: fixed; top: 0; left: 0; z-index: -1 } .high { position: fixed; top: 0; left: 0; z-index: 5 }</style><p>page</p><p class="toast" id="toast">Saved</p><p class="high">high</p><p class="low">low!!</p>');
        $lines = $screen();
        $this->assertSame([9, 14, 5, 1], self::rect($tui, $view, 'toast'));
        $this->assertSame('Saved', trim($lines[9]));
        $this->assertSame('high!', rtrim($lines[0]), 'By z-index: the highest is drawn last.');
    }

    public function testARelativeNegativeLayerStaysUnderTheFlow()
    {
        [$tui, , $screen] = $this->mount('<div style="isolation: isolate; background: #0000ff"><p>Page text</p><div style="position: relative; top: -1; width: 9ch; height: 1; background: #ff0000; z-index: -1"></div></div>');
        $output = $tui->getTerminal()->getOutput();
        $this->assertSame('Page text', rtrim($screen()[0]));
        $this->assertMatchesRegularExpression('/48;2;255;0;0m(?:\e\[[0-9;]*m)*Page/', $output);
    }

    public function testAPositionedElementIsOrderedInsideItsStackingContext()
    {
        $html = '<style>.context { position: relative; z-index: 1 } .inner { position: absolute; top: 0; left: 0; z-index: 100 } .sibling { position: absolute; top: 0; left: 0; z-index: 2 }</style><div class="context"><p class="inner" id="inner">inner 100</p></div><p class="sibling" id="sibling">sib 2</p>';
        [, $view, $screen] = $this->mount($html);
        // The space of the sibling, without a background, shows the text under it, like CSS
        $this->assertSame('sibe2 100', rtrim($screen()[0]), 'Its z-index of 100 orders it inside its parent of z-index 1, under the sibling of z-index 2.');
        $this->assertSame('sibling', $view->getRoot()->handlePointerAt(0, 1)?->id, 'The pointer follows the same order.');
        $this->assertSame('inner', $view->getRoot()->handlePointerAt(0, 7)?->id);
        // Without a z-index, the parent is no stacking context: the z-index of 100 is of the page
        [, $view, $screen] = $this->mount(str_replace('.context { position: relative; z-index: 1 }', '.context { position: relative }', $html));
        $this->assertSame('inner 100', rtrim($screen()[0]));
        $this->assertSame('inner', $view->getRoot()->handlePointerAt(0, 1)?->id);
    }

    public function testAZIndexOfZeroAndIsolationMakeAStackingContext()
    {
        foreach (['position: relative; z-index: 0', 'isolation: isolate', 'opacity: .9'] as $context) {
            [, $view, $screen] = $this->mount('<div style="'.$context.'"><p id="inner" style="position: absolute; top: 0; left: 0; z-index: 5">inner 5</p></div><p id="over" style="position: absolute; top: 0; left: 0; z-index: 1">z1</p>');
            $this->assertSame('z1ner 5', rtrim($screen()[0]), $context);
            $this->assertSame('over', $view->getRoot()->handlePointerAt(0, 0)?->id, $context);
            $this->assertSame('inner', $view->getRoot()->handlePointerAt(0, 4)?->id, $context);
        }
    }

    public function testARelativeElementAfterAnAbsoluteOneInABoxOfASetHeightIsDrawnOverIt()
    {
        [, , $screen] = $this->mount('<div style="position: relative; height: 4"><div style="position: absolute; top: 0; left: 0; width: 10ch; height: 2; background: blue">ABS</div><p style="position: relative">REL</p></div>');
        $this->assertSame('REL', rtrim($screen()[0]));
    }

    public function testARelativeItemAfterAnAbsoluteOneInARowWithABeforeIsDrawnOverIt()
    {
        [, , $screen] = $this->mount('<style>.f::before { content: "*" }</style><div class="f" style="display: flex; position: relative; height: 3"><span style="position: absolute; left: 0; top: 0; background: blue">xxxxxx</span><b style="position: relative">label</b></div>');
        $this->assertSame('xlabel', rtrim($screen()[0]));
    }

    public function testARelativeElementAfterAnAbsoluteOneStaysCutByABoxThatClipsSideways()
    {
        [, , $screen] = $this->mount('<div style="position: relative"><div style="position: absolute; top: 0; left: 0">ABS</div><div style="width: 5ch; overflow: hidden"><p style="position: relative; left: 4">LONGTEXT</p></div></div>');
        $this->assertStringNotContainsString('LONGTEXT', implode("\n", $screen()));
    }

    public function testARelativeElementAfterAnAbsoluteOneIsDrawnOverItInAPageThatClipsSideways()
    {
        [, , $screen] = $this->mount('<body style="overflow-x: hidden"><div style="position: relative"><div style="position: absolute; top: 0; left: 0; background: blue">ABSABS</div><p style="position: relative">label</p></div></body>');
        $this->assertSame('labelS', rtrim($screen()[0]));
    }

    public function testAnAbsoluteElementIsCutByAContainingBlockThatClips()
    {
        [, , $screen] = $this->mount('<div style="position: relative; overflow: hidden; width: 10ch; height: 4; border: 1px solid"><div style="position: absolute; top: 1; left: 6; width: 12ch; height: 4; background: blue">BLOBBLOBBLOB</div>card</div><p>after</p>');
        $this->assertSame(['┌────────┐', '│card    │', '│      BL│', '└────────┘', 'after'], \array_map(rtrim(...), \array_slice($screen(), 0, 5)));
    }

    public function testAnAbsoluteElementIsCutByAContainingBlockThatClipsNotByItsMargin()
    {
        [, , $screen] = $this->mount('<div style="position: relative; overflow: hidden; width: 10ch; height: 4; border: 1px solid; margin-bottom: 1"><div style="position: absolute; top: 1; left: 6; width: 12ch; height: 6; background: blue">BLOBBLOBBLOB</div>card</div><p>after</p>');
        $this->assertSame(['└────────┘', '', 'after'], \array_map(rtrim(...), \array_slice($screen(), 3, 3)));
    }

    public function testAnAbsoluteElementIsCutByABoxThatClipsAroundItsStickyContainingBlock()
    {
        [, , $screen] = $this->mount('<div style="overflow: hidden; width: 10ch; height: 3; border: 1px solid"><div style="position: sticky; top: 0"><div style="position: absolute; top: 0; left: 6; width: 12ch; background: blue">STICKYCLIP</div>x</div></div>');
        $this->assertSame('│x     ST│', rtrim($screen()[1]));
    }

    public function testAnAbsoluteElementIsPlacedInAStickyBoxAtTheBottomAndCutAroundIt()
    {
        [, , $screen] = $this->mount('<div style="overflow: hidden; width: 10ch; height: 3; border: 1px solid"><div style="position: sticky; bottom: 0">x<div style="position: absolute; top: 0; left: 6; width: 12ch">STICKYCLIP</div></div></div>');
        $this->assertSame('│x     ST│', rtrim($screen()[1]));
    }

    public function testTheRowOfControlsInALineOfTextAfterAFloatIsMeasuredBesideIt()
    {
        [, , $screen] = $this->mount('<div style="position: relative; height: 4"><div style="position: absolute; top: 0; left: 0; border: 1px solid"><span style="float: left">*</span>Name <input size="4"></div></div>');
        $this->assertStringStartsWith('│* Name', $screen()[1]);
    }

    public function testAStickyElementWithNoInsetIsTheContainingBlockOfTheAbsoluteOnesInIt()
    {
        [, , $screen] = $this->mount('<p>first line here</p><div style="position: sticky"><p>x</p><span style="position: absolute; top: 0; right: 0">B</span></div>');
        $this->assertSame(['first line here', 'x                  B'], \array_map(rtrim(...), \array_slice($screen(), 0, 2)));
    }

    public function testTheMarginsOfAnEmptyBlockCollapseThroughItAndKeepWhatIsAroundApart()
    {
        // Like the spacer <div> of LWN under its fixed menu
        [, , $screen] = $this->mount('<p>before</p><div style="margin-top: 3"></div><p>after</p>');
        $this->assertSame(['before', '', '', '', 'after'], \array_map(rtrim(...), \array_slice($screen(), 0, 5)));
        [, , $screen] = $this->mount('<p style="margin-bottom: 1">before</p><div style="margin: 3 0"></div><p style="margin-top: 2">after</p>');
        $this->assertSame(['before', '', '', '', 'after'], \array_map(rtrim(...), \array_slice($screen(), 0, 5)), 'The larger of them all.');
        [, , $screen] = $this->mount('<div><p>title</p><details style="margin-top: 1"><summary>Contents</summary><p>x</p></details></div><p style="margin-top: 1">after</p>');
        $this->assertStringContainsString('Contents', implode("\n", $screen()), 'Not the summary of a <details> closed, drawn by it.');
        [, , $screen] = $this->mount('<div style="margin-bottom: 2">before</div><p style="margin: 0 0 2"></p><div>after</div>');
        $this->assertSame(['before', '', '', 'after'], \array_map(rtrim(...), \array_slice($screen(), 0, 4)), 'An empty paragraph adds no rows to those it collapses with.');
        [, , $screen] = $this->mount('<div>before</div><div style="margin: 3 0"><div style="margin-top: 3"></div></div><div>after</div>');
        $this->assertSame(['before', '', '', '', 'after'], \array_map(rtrim(...), \array_slice($screen(), 0, 5)), 'Through its parent too: those of both, collapsed.');
        [, , $screen] = $this->mount('<div style="display: flex; flex-direction: column"><div>before</div><div style="margin: 1 0"></div><div>after</div></div>');
        $this->assertSame(['before', '', '', 'after'], \array_map(rtrim(...), \array_slice($screen(), 0, 4)), 'In a flex column, where margins do not collapse: both.');
    }

    public function testARaisedRelativeElementStaysClippedByItsContainer()
    {
        [, , $screen] = $this->mount('<div style="height: 2; overflow: hidden"><p>one</p><p style="position: relative; top: 2; z-index: 1">moved</p></div><p>after</p>');
        $lines = $screen();
        $this->assertSame('after', rtrim($lines[2]), 'Not drawn over the page past its container.');
        $this->assertStringNotContainsString('moved', implode("\n", $lines));
    }

    public function testARaisedRelativeElementPastTheHeightOfAContainerThatClipsIsCut()
    {
        [, , $screen] = $this->mount('<div style="height: 2; overflow: hidden"><p>a</p><p>b</p><p style="position: relative; z-index: 1">c</p></div><p>after</p>');
        $this->assertSame(['a', 'b', 'after'], \array_map(rtrim(...), \array_slice($screen(), 0, 3)));
    }

    public function testAnAbsoluteBoxAtTheBottomIsPlacedByItsBoxItsContentGoingOnUnderIt()
    {
        [, , $screen] = $this->mount('<div style="position: relative; height: 6"><p>top</p><div style="position: absolute; bottom: 0; left: 0; width: 10ch; height: 50%; border: 1px solid"><p>one two three four five</p></div></div><p>after</p>');
        $this->assertSame(['top', '', '', '┌────────┐', '│one two │', '└three───┘', 'afour', ' five'], \array_map(rtrim(...), \array_slice($screen(), 0, 8)));
    }

    public function testARelativeElementAfterAnAbsoluteSiblingOfAnAncestorIsDrawnOverIt()
    {
        [, , $screen] = $this->mount('<div style="position: relative"><div style="position: absolute; top: 0; left: 0; width: 10ch; height: 2; background: blue">ABS</div><div><p style="position: relative; left: 2">REL</p></div></div>');
        $this->assertSame('ABREL', rtrim($screen()[0]));
    }

    public function testLiftingARelativeElementPulledUnderAnotherByANegativeMarginChangesNothing()
    {
        $html = '<div><p>Intro</p><div style="position: relative; z-index: 10; top: 1; left: 1; border: 1px solid; width: max-content; margin-bottom: -1">T</div><div style="position: relative; border: 1px solid">code here</div></div>';
        [, , $flow] = $this->mount($html);
        [, , $lifted] = $this->mount('<div style="position: absolute; top: 0; right: 0; width: 1ch; height: 1"></div>'.$html);
        $this->assertSame(\array_map(rtrim(...), $flow()), \array_map(rtrim(...), $lifted()));
    }

    public function testARelativeElementAfterAnAbsoluteOneInAnEarlierSiblingIsDrawnOverIt()
    {
        [, , $screen] = $this->mount('<div style="position: relative"><div><span style="position: absolute; top: 0; left: 0; background: blue">xxxxxx</span></div><div><p style="position: relative">label</p></div></div>');
        $this->assertSame('labelx', rtrim($screen()[0]));
    }

    public function testARelativeElementInAnAbsoluteOneIsDrawnOverTheAbsoluteOnesBeforeItThere()
    {
        [, , $screen] = $this->mount('<div style="position: relative; height: 3"><span style="position: absolute; top: 0; left: 0; background: blue">xxxxxxxx</span><div style="position: absolute; top: 0; left: 2"><span style="position: absolute; top: 0; left: 0; background: red">yyyy</span><p style="position: relative">ab</p></div></div>');
        $this->assertSame('xxabyyxx', rtrim($screen()[0]));
    }

    #[DataProvider('provideSharedFloats')]
    public function testAnAbsoluteElementInAFloatOfAShareIsInItsContainingBlock(string $float)
    {
        // Like the dates of the news and the events of python.org: the render of the float cached under a key of its own,
        // what it holds is placed again, not left where it was measured
        [$tui, $view, $screen] = $this->mount('<div style="float: left; '.$float.'"><p>News</p><p style="position: relative; padding-left: 4ch">one<span id="date" style="position: absolute; top: 0; left: 0">11</span></p></div>');
        $this->assertSame(['News', '11  one'], \array_map(rtrim(...), \array_slice($screen(), 0, 2)));
        $this->assertSame([1, 0, 2, 1], self::rect($tui, $view, 'date'));
    }

    #[DataProvider('provideModes')]
    public function testAnElementPlacedPastTheLeftEdgeOfTheScreenIsDrawnRightOfIt(string $mode)
    {
        [$tui, $view, $screen] = $this->mount('<div style="position: relative; height: 2"><p id="box" style="position: '.$mode.'; top: 1; left: -2">abcdefgh</p><p>x</p></div>');
        $this->assertSame(['x', 'cdefgh'], \array_map(rtrim(...), \array_slice($screen(), 0, 2)));
        $this->assertSame([1, -2, 8, 1], self::rect($tui, $view, 'box'));
    }

    #[DataProvider('provideSidewaysMoves')]
    public function testARelativeElementMovedSidewaysPastTheContentOfItsContainerIsDrawnThere(string $inset, string $line, int $col)
    {
        [$tui, $view, $screen] = $this->mount('<div style="padding: 0 4"><p id="moved" style="position: relative; '.$inset.'">abcdefgh</p><p>x</p></div>');
        $this->assertSame([$line, '    x'], \array_map(rtrim(...), \array_slice($screen(), 0, 2)));
        $this->assertSame([0, $col], \array_slice(self::rect($tui, $view, 'moved'), 0, 2));
    }

    #[DataProvider('provideFlexAlignments')]
    public function testAnAbsoluteElementWithoutInsetsInAFlexContainerIsWhereItsOnlyItemWouldBe(string $flex, string $self, array $expected)
    {
        [$tui, $view] = $this->mount('<div style="display: flex; height: 5; width: 10; padding-left: 2; '.$flex.'"><p id="box" style="position: absolute; '.$self.'">TT</p></div>');
        $this->assertSame($expected, \array_slice(self::rect($tui, $view, 'box'), 0, 2));
    }

    #[DataProvider('provideFixedContainers')]
    public function testABoxOfATransformOrAFilterIsTheContainingBlockOfTheFixedAndAbsoluteElementsInIt(string $property, bool $contains)
    {
        [$tui, $view] = $this->mount('<p>first</p><div style="'.$property.'; margin-left: 5; height: 3"><p>inside</p><p id="fixed" style="position: fixed; top: 0; left: 1">F</p><p id="absolute" style="position: absolute; bottom: 0; right: 0">A</p></div>');
        $this->assertSame($contains ? [1, 6] : [0, 1], \array_slice(self::rect($tui, $view, 'fixed'), 0, 2));
        $this->assertSame($contains ? [3, 19] : [9, 19], \array_slice(self::rect($tui, $view, 'absolute'), 0, 2));
    }

    public static function provideSharedFloats(): iterable
    {
        yield 'a width' => ['width: 50%'];
        yield 'a width and a margin' => ['width: 50%; margin-right: 10%'];
    }

    public static function provideSidewaysMoves(): iterable
    {
        yield 'into the padding' => ['left: -1', '   abcdefgh', 3];
        yield 'past the screen' => ['left: -6', 'cdefgh', -2];
        yield 'by the right inset' => ['right: 3', ' abcdefgh', 1];
    }

    public static function provideFlexAlignments(): iterable
    {
        yield 'at the start' => ['', '', [0, 2]];
        yield 'centered in a row' => ['justify-content: center; align-items: center', '', [2, 5]];
        yield 'at the end of a row' => ['justify-content: flex-end; align-items: flex-end', '', [4, 8]];
        yield 'alone, spaced around' => ['justify-content: space-around', '', [0, 5]];
        yield 'alone, spaced between' => ['justify-content: space-between', '', [0, 2]];
        yield 'its own alignment' => ['align-items: center', 'align-self: flex-end', [4, 2]];
        yield 'centered in a column' => ['flex-direction: column; justify-content: center; align-items: center', '', [2, 5]];
        yield 'at the end of a column' => ['flex-direction: column; justify-content: flex-end; align-items: flex-end', '', [4, 8]];
    }

    public static function provideFixedContainers(): iterable
    {
        yield 'a transform' => ['transform: translateX(0)', true];
        yield 'a transform that changes nothing' => ['transform: scale(1.05)', true];
        yield 'a translation' => ['translate: 0 0', true];
        yield 'a filter' => ['filter: blur(1px)', true];
        yield 'a backdrop-filter' => ['backdrop-filter: blur(2px)', true];
        yield 'contain: paint' => ['contain: paint', true];
        yield 'contain: layout' => ['contain: layout', true];
        yield 'will-change: transform' => ['will-change: opacity, transform', true];
        yield 'a size container' => ['container-type: size', true];
        yield 'an inline-size container' => ['container-type: inline-size', true];
        yield 'a size container of the shorthand' => ['container: card / inline-size', true];
        yield 'a scroll-state container' => ['container-type: scroll-state', false];
        yield 'a named container' => ['container: card', false];
        yield 'an opacity' => ['opacity: 0.5', false];
        yield 'will-change: opacity' => ['will-change: opacity', false];
        yield 'no transform' => ['transform: none', false];
    }

    public static function provideModes(): iterable
    {
        yield 'absolute' => ['absolute'];
        yield 'fixed' => ['fixed'];
    }

    private static function rect(Tui $tui, HtmlView $view, string $id): ?array
    {
        $bounds = $view->getSession()->render()->getBounds($view->getById($id));
        if (!$bounds) {
            return null;
        }
        $rect = $bounds[0];

        return [(int) floor($rect->y / 16), (int) floor($rect->x / 8), (int) ceil($rect->width / 8), (int) ceil($rect->height / 16)];
    }

    private function mount(string $html): array
    {
        $terminal = new VirtualTerminal(20, 10);
        $tui = new Tui(null, $terminal);
        $metrics = new TerminalTextMeasurer();
        $context = new RenderingContext(160, 160, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], '* { box-sizing: border-box }'.file_get_contents(__DIR__.'/../../Html/Resources/ua.css'));
        $view = (new HtmlBuilder($context))->build($html)->mount($tui);
        $this->mounted[] = [$tui, $view];
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(20, 10);

        return [$tui, $view, static function () use ($terminal, $buffer): array {
            $buffer->write($terminal->consumeOutput());

            return explode("\n", $buffer->getScreen());
        }];
    }
}
