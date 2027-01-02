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
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;

final class PositionedTest extends TestCase
{
    #[DataProvider('provideFloatSides')]
    public function testAnAbsoluteElementIsAsWideAsItsFloatsSideBySide(string $side, string $row)
    {
        // Like a dropdown menu of floats of cppreference.com: its floats on one row, not one under the other
        [, , $screen] = $this->mount('<div style="position: relative; height: 4"><div style="position: absolute; top: 0; left: 0; border: 1px solid"><span style="float: '.$side.'">alpha</span><span style="float: '.$side.'">beta</span><span style="float: '.$side.'">gamma</span></div></div>');
        $this->assertSame(['┌────────────────┐', $row, '└────────────────┘'], \array_map(rtrim(...), \array_slice($screen(), 0, 3)));
    }

    public static function provideFloatSides(): iterable
    {
        yield 'left' => ['left', '│alpha beta gamma│'];
        yield 'right' => ['right', '│gamma beta alpha│'];
    }

    public function testAFloatThatClearsStartsANewRowOfTheWidthOfAnAbsoluteElement()
    {
        [, , $screen] = $this->mount('<div style="position: relative; height: 4"><div style="position: absolute; top: 0; left: 0; border: 1px solid"><span style="float: left">alpha</span><span style="float: left">beta</span><span style="float: left; clear: left">gamma</span></div></div>');
        $this->assertSame(['┌──────────┐', '│alpha beta│', '│gamma     │', '└──────────┘'], \array_map(rtrim(...), \array_slice($screen(), 0, 4)));
    }

    public function testARelativeElementAfterAFixedOneIsDrawnPastTheScreen()
    {
        // Like the content of the documentation of Node.js after its skip link, fixed above the screen: a page taller
        // than the screen, laid out to its end
        [$tui, $view, $screen] = $this->mount('<a href="#content" style="position: fixed; top: -300%">Skip</a><div id="content" style="position: relative">'.implode('', \array_map(static fn (int $i) => '<p id="line-'.$i.'">Line '.$i.'</p>', range(0, 14))).'</div>');
        $lines = $screen();
        $this->assertSame(['Line 0             ┃', 'Line 9             │'], [$lines[0], $lines[9]], 'The screen at the top of the page, like Chrome, with the bar of the page in its last column.');
        // The bar of the page takes the last of the 20 columns
        $this->assertSame([5, 0, 19, 1], self::rect($tui, $view, 'line-5'));
        $this->assertSame([14, 0, 19, 1], self::rect($tui, $view, 'line-14'), 'Past the screen, not cut.');
        $this->assertSame([0, 0, 19, 15], self::rect($tui, $view, 'content'));
    }

    public function testARelativeElementMovedPastABoxOfAPercentageOfNoDefiniteHeightIsDrawnPastIt()
    {
        [, , $screen] = $this->mount('<div><div style="height: 50%"><p style="position: relative; top: 3">x</p></div></div><p>after</p>');
        $this->assertSame(['', 'after', '', 'x'], \array_map(rtrim(...), \array_slice($screen(), 0, 4)));
    }

    public function testRaisedRelativeItemsWrappedPastABarOfASetHeightAreCut()
    {
        [, , $screen] = $this->mount('<div style="height: 1; width: 10ch"><span style="display: inline-block; position: relative; z-index: 1; width: 6ch">aaaaaa</span><span style="display: inline-block; position: relative; z-index: 1; width: 6ch">bbbbbb</span></div><p>after</p>');
        // Like Chrome: the bar does not clip, the second item wrapped past it is raised over the text after it
        $this->assertSame(['aaaaaa', 'bbbbbb'], \array_map(rtrim(...), \array_slice($screen(), 0, 2)));
    }

    #[DataProvider('provideLayoutsOfShares')]
    public function testAnAbsoluteElementInABoxOfAShareIsInItsContainingBlockInEveryLayout(string $layout, array $expected)
    {
        [, , $screen] = $this->mount('<div style="'.$layout.'"><div style="width: 50%; margin-right: 10%"><p>item</p><div style="position: relative"><span style="position: absolute; top: 0; left: 0">BADGE</span>x</div></div><p>other</p></div>');
        $this->assertSame($expected, \array_map(rtrim(...), \array_slice($screen(), 0, \count($expected))));
    }

    public static function provideLayoutsOfShares(): iterable
    {
        yield 'a grid' => ['display: grid; grid-template-columns: 1fr 1fr', ['item      other', 'BADGE']];
        yield 'a column' => ['display: flex; flex-direction: column', ['item', 'BADGE', 'other']];
        // The item its width and its margin, 12 columns, like Chrome
        yield 'a row' => ['display: flex', ['item        other', 'BADGE']];
    }

    public function testHugeInsetsAreBoundedByTheScreen()
    {
        [, $view, $screen] = $this->mount('<p>page</p><div id="big" style="position: fixed; top: -9999%; bottom: -9999%; left: -10000; right: -10000; border: 1px solid">huge</div>');
        $this->assertSame('page', rtrim($screen()[0]), 'Drawn, its borders and its text past the screen.');
        $bounds = $view->getSession()->render()->getBounds($view->getById('big'));
        $this->assertNotSame([], $bounds);
        $this->assertTrue(is_finite($bounds[0]->width) && is_finite($bounds[0]->height), 'Bounded.');
        // What of it is on the screen
        $top = max(0, (int) floor($bounds[0]->y / 16));
        $left = max(0, (int) floor($bounds[0]->x / 8));
        $rows = min(10, (int) ceil(($bounds[0]->y + $bounds[0]->height) / 16)) - $top;
        $columns = min(20, (int) ceil(($bounds[0]->x + $bounds[0]->width) / 8)) - $left;
        $this->assertGreaterThan(0, $rows);
        $this->assertGreaterThan(0, $columns);
        $this->assertLessThanOrEqual(10, $rows);
        $this->assertLessThanOrEqual(20, $columns);
    }

    public function testTheContentOfAnAbsoluteBoxWithMarginsIsDrawnOverItsBottomBorderAndPastItsHeight()
    {
        [, , $screen] = $this->mount('<div style="position: relative; height: 6"><div style="position: absolute; top: 0; left: 0; width: 14ch; height: 50%; border: 1px solid; margin: 0 0 1 2"><p style="margin: 0 0 2">one two three four</p></div></div><p>after</p>');
        $this->assertSame(['  ┌────────────┐', '  │one two     │', '  └three─four──┘', '', '', '', 'after'], \array_map(rtrim(...), \array_slice($screen(), 0, 7)), 'The box at its height and its width, its margins outside it, like Chrome.');
    }

    public function testTheContentOfAnAbsoluteBoxWithMarginsInPercentagesIsDrawnPastItsHeight()
    {
        [, , $screen] = $this->mount('<div style="position: relative; height: 6"><div style="position: absolute; top: 0; left: 0; width: 14ch; height: 50%; border: 1px solid; margin: 0 0 10% 10%"><p style="margin: 0 0 2">one two three four</p></div></div><p>after</p>');
        $this->assertSame(['  ┌────────────┐', '  │one two     │', '  └three─four──┘'], \array_map(rtrim(...), \array_slice($screen(), 0, 3)), 'Its width of 14 columns, its margins outside it, like Chrome.');
    }

    public function testLiftingARelativeElementUnderTheNextBoxPulledUpByANegativeMarginChangesNothing()
    {
        $html = '<div><div style="position: relative; background: blue; padding-bottom: 1">A</div></div><div style="margin-top: -1; border-top: 1px solid">B</div>';
        [, , $flow] = $this->mount($html);
        [, , $lifted] = $this->mount('<div style="position: absolute; top: 0; right: 0; width: 1ch; height: 1"></div>'.$html);
        $lines = $lifted();
        // Like Chrome: the relative element is painted after the blocks of the flow, its background over the border
        $this->assertSame('', rtrim($lines[1]));
        $this->assertSame(\array_map(rtrim(...), $flow()), \array_map(rtrim(...), $lines));
    }

    public function testLiftingRelativeElementsHoldingZeroWidthCharactersChangesNothing()
    {
        // Like the menu of the docs of Node.js, a zero-width space around each entry
        $html = '<div style="display: flex; gap: 1ch"><span style="position: relative">&#8203;a&#8203;</span><span style="position: relative">&#8203;b&#8203;</span><span style="position: relative">&#8203;c</span></div>';
        $firstLine = static function (string $html): string {
            $terminal = new VirtualTerminal(20, 10);
            $tui = new Tui(null, $terminal);
            \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build($html)->mount($tui);
            $tui->start();
            $tui->processRender();

            return rtrim(explode("\r\n", preg_replace('/\e\[[0-9;:?]*[a-zA-Z]|\e\][^\a\e]*(?:\a|\e\\\\)/', '', $terminal->getOutput()))[0]);
        };
        $this->assertSame('a b c', str_replace("\u{200b}", '', $firstLine($html)), 'Like Chrome, a, b and c at columns 0, 2 and 4: the zero-width spaces take no room.');
        $this->assertSame($firstLine($html), $firstLine('<div style="position: absolute; top: 3; right: 0; width: 1ch; height: 1"></div>'.$html));
    }

    public function testAnAbsoluteAfterIsDrawnOverTheRelativeChildrenOfItsElement()
    {
        // Like the caret of a select of rust-lang.org: an ::after is drawn after the children of its element, over them; the
        // terminal look of the select, its brackets and its own caret, from the built-in stylesheet
        $html =
            '<style>.select { position: relative; display: inline-block }'
            .' .select::after { content: ""; position: absolute; top: 1; right: 1; width: 0; height: 0; '
            .'border-top: 1px solid; border-left: 1px solid transparent; border-right: 1px solid transparent }'
            .' .select select { position: relative; border: 1px solid; background: white; padding: 0 1ch }</style>'
            .'<div class="select"><select><option>English</option></select></div>';
        [, , $flow] = $this->mount($html, new HtmlBuilder());
        [, , $lifted] = $this->mount('<div style="position: absolute; top: 5; right: 0; width: 1ch; height: 1"></div>'.$html, new HtmlBuilder());
        $lines = $lifted();
        $this->assertSame('│ [ English ▾ ]▾│', rtrim($lines[1]));
        $this->assertSame(\array_map(rtrim(...), $flow()), \array_map(rtrim(...), $lines));
    }

    public static function provideSharedFloats(): iterable
    {
        yield 'a width' => ['width: 50%'];
        yield 'a width and a margin' => ['width: 50%; margin-right: 10%'];
    }

    #[DataProvider('provideHeightsBetweenInsets')]
    public function testAHeightItSetsBetweenATopAndABottomInsetWinsOverTheBottomOne(string $height)
    {
        [$tui, $view, $screen] = $this->mount('<div style="position: relative; height: 7"><div id="box" style="position: absolute; top: 1; bottom: 0; '.$height.'; border: 1px solid">ab</div></div>');
        // Half of 7 rows, 3.5 like Chrome, rounded like every length in rows
        $this->assertSame(['', '┌──┐', '│ab│', '│  │', '└──┘'], \array_map(rtrim(...), \array_slice($screen(), 0, 5)));
        $this->assertSame([1, 0, 4, 4], self::rect($tui, $view, 'box'));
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

    #[DataProvider('provideOverflows')]
    public function testARelativeElementMovedPastTheBottomOfABoxIsCutWhereItsOverflowDownClips(string $overflow, bool $cut, bool $scrolls = false)
    {
        [, , $screen] = $this->mount('<div style="'.$overflow.'"><p>a</p><p style="position: relative; top: 2">moved</p></div><p>after</p><p>x</p>');
        $this->assertSame([$scrolls ? 'a                  ┃' : 'a', $scrolls ? '                   │' : '', 'after', $cut ? 'x' : 'moved'], \array_map(rtrim(...), \array_slice($screen(), 0, 4)));
    }

    public static function provideOverflows(): iterable
    {
        yield 'hidden' => ['overflow: hidden', true];
        // A scroll container, like Chrome, whose moved content scrolls: its scrollbar drawn
        yield 'hidden across, visible down, which is auto' => ['overflow-x: hidden', true, true];
        yield 'hidden across in the shorthand' => ['overflow: hidden visible', true, true];
        yield 'clip across, which keeps visible down' => ['overflow: clip visible', false];
        yield 'clip across' => ['overflow-x: clip', false];
        yield 'visible' => ['overflow: visible', false];
    }

    public static function provideModes(): iterable
    {
        yield 'absolute' => ['absolute'];
        yield 'fixed' => ['fixed'];
    }

    public static function provideHeightsBetweenInsets(): iterable
    {
        yield 'a share' => ['height: 50%'];
        yield 'a greatest share' => ['max-height: 50%'];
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

    private function mount(string $html, ?HtmlBuilder $builder = null): array
    {
        $terminal = new VirtualTerminal(20, 10);
        $tui = new Tui(null, $terminal);
        $view = ($builder ?? \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing())->build($html)->mount($tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(20, 10);

        return [$tui, $view, static function () use ($terminal, $buffer): array {
            $buffer->write($terminal->consumeOutput());

            return explode("\n", $buffer->getScreen());
        }];
    }
}
