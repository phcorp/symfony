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
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

final class RetainedScrollContainerTest extends TestCase
{
    private array $mounted = [];

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$tui, $view]) {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('provideDensities')]
    public function testAHiddenOverflowBoxProvidesItsScrollTimeline(Density $density)
    {
        [, $view] = $this->mount('<style>@keyframes DetectOverflow { from, to { --More: block } } #box { overflow: hidden; height: 2; --More: none; animation: linear DetectOverflow; animation-timeline: scroll(self) } #more { display: var(--More) }</style><div id="box"><div style="height: 2"><div>one</div><div>two</div><div>three</div><div>four</div></div><p id="more">More</p></div>', $density);
        self::assertDisplay($view, 'more', 'block');
    }

    #[DataProvider('provideDensities')]
    public function testAScrollTimelineWithoutOverflowIsInactive(Density $density)
    {
        [, $view] = $this->mount('<style>@keyframes DetectOverflow { from, to { --More: block } } #box { overflow: auto; max-height: 4; --More: none; animation: linear DetectOverflow; animation-timeline: scroll(self) } #more { display: var(--More) }</style><div id="box"><div>one</div><p id="more">More</p></div>', $density);
        self::assertDisplay($view, 'more', 'none');
    }

    #[DataProvider('provideDensities')]
    public function testAScrollTimelineAnimatesAnInheritedCustomProperty(Density $density)
    {
        [$tui, $view] = $this->mount('<style>@keyframes DetectOverflow { from, to { --More: block } } #box { overflow: auto; max-height: 2; --More: none; animation: linear DetectOverflow; animation-timeline: scroll(self) } #more { display: var(--More) }</style><div id="box"><div>one<br>two<br>three<br>four</div><p id="more">More</p></div>', $density);
        $box = $view->getById('box');
        $session = $view->getSession();
        $geometry = $session->render()->getScrollGeometry($box);
        $this->assertGreaterThan($geometry->port->height, $geometry->content->height);
        self::assertDisplay($view, 'more', 'block');
        $session->scroll($box, 0, 16);
        $tui->requestRender();
        $tui->processRender();
        self::assertDisplay($view, 'more', 'block');
    }

    #[DataProvider('provideDensities')]
    public function testTheContentScrollsInsideTheContainer(Density $density)
    {
        [$tui, $view, $screen] = $this->mount('<div id="box" style="overflow: auto; max-height: 3">'.$this->lines(8).'</div><p>after</p>', $density);
        $box = $view->getById('box');
        $session = $view->getSession();
        $this->assertInstanceOf(\Dom\HTMLElement::class, $box);
        $this->assertInstanceOf(DocumentWidget::class, $view->getRoot());
        $this->assertSame(['line 1', 'line 2', 'line 3', 'after'], $this->text($screen(), 4));
        $geometry = $session->render()->getScrollGeometry($box);
        $this->assertSame([0, 8, 3], [self::cells($geometry->offsetY, 16), self::cells($geometry->content->height, 16), self::cells($geometry->port->height, 16)]);
        $this->assertStringEndsWith('┃', $screen()[0] ?? '');
        $session->scroll($box, 0, $session->getScroll($box)[1] + 2 * 16);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(['line 3', 'line 4', 'line 5', 'after'], $this->text($screen(), 4));
        $session->scroll($box, 0, 100 * 16);
        $this->assertSame(5, self::cells($session->getScroll($box)[1], 16));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(['line 6', 'line 7', 'line 8'], $this->text($screen(), 3));
        $this->assertStringEndsWith('┃', $screen()[2] ?? '');
    }

    #[DataProvider('provideDensities')]
    public function testContentThatFitsIsNotScrolled(Density $density)
    {
        [, $view, $screen] = $this->mount('<div id="auto" style="overflow: auto; max-height: 3">'.$this->lines(2).'</div><div style="overflow-y: scroll; height: 2; scrollbar-width: none"><p>no bar</p></div><div style="overflow: scroll; height: 2"><p>bar</p></div>', $density);
        $lines = $screen();
        $this->assertSame('line 1', rtrim($lines[0]));
        $this->assertSame('no bar', rtrim($lines[2]));
        $this->assertSame(['bar', '┃'], [trim(mb_substr($lines[4], 0, 49)), mb_substr(rtrim($lines[4]), -1)]);
        $this->assertSame(0, self::cells($view->getSession()->getScroll($view->getById('auto'))[1], 16));
    }

    #[DataProvider('provideDensities')]
    public function testAnAbsoluteElementInAPositionedScrollContainerScrollsWithItsContent(Density $density)
    {
        [$tui, $view, $screen] = $this->mount('<div id="box" style="position: relative; overflow: auto; max-height: 3">'.$this->lines(6).'<p id="badge" style="position: absolute; top: 1; left: 10">badge</p></div>', $density);
        $this->assertSame(['line 1', 'line 2    badge', 'line 3'], \array_map(static fn (string $line) => trim(mb_substr($line, 0, 49)), \array_slice($screen(), 0, 3)));
        $session = $view->getSession();
        $box = $view->getById('box');
        $session->scroll($box, 0, 16);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(['line 2    badge', 'line 3', 'line 4'], \array_map(static fn (string $line) => trim(mb_substr($line, 0, 49)), \array_slice($screen(), 0, 3)));
        $this->assertSame(0, self::cells($session->render()->getBounds($view->getById('badge'))[0]->y, 16));
        $session->scroll($box, 0, 32);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(['line 3', 'line 4', 'line 5'], \array_map(static fn (string $line) => trim(mb_substr($line, 0, 49)), \array_slice($screen(), 0, 3)));
    }

    #[DataProvider('provideSidewaysProfiles')]
    public function testABlockOfASetWidthWiderThanABoxThatScrollsSidewaysIsScrolledNotSqueezed(string $overflow, Density $density)
    {
        [, $view, $screen] = $this->mount('<div id="box" style="'.$overflow.'; width: 10; border: 1px solid"><div style="width: 30">aaaa bbbb cccc dddd eeee ffff</div></div>', $density);
        $this->assertSame(['┌────────┐', '│aaaa bbb│', '│━━──────│', '└────────┘'], \array_map(rtrim(...), \array_slice($screen(), 0, 4)));
        $this->assertSame(30, self::cells($view->getSession()->render()->getScrollGeometry($view->getById('box'))->content->width, 8));
    }

    public static function provideOverflowsSideways(): iterable
    {
        yield 'auto' => ['overflow-x: auto'];
        yield 'auto, hidden down' => ['overflow-x: auto; overflow-y: hidden'];
        yield 'the shorthand' => ['overflow: auto hidden'];
    }

    public static function provideDensities(): iterable
    {
        yield [Density::Regular];
        yield [Density::Condensed];
    }

    public static function provideSidewaysProfiles(): iterable
    {
        foreach (self::provideOverflowsSideways() as $name => $arguments) {
            foreach ([Density::Regular, Density::Condensed] as $density) {
                yield $name.' '.$density->value => [...$arguments, $density];
            }
        }
    }

    #[DataProvider('provideDensities')]
    public function testFocusMovingInScrollsTheFocusedWidgetIntoView(Density $density)
    {
        [$tui, $view, $screen] = $this->mount('<button id="top">Top</button><div id="box" style="overflow: auto; max-height: 3">'.$this->lines(6).'<input id="field" value="deep"></div>', $density);
        $box = $view->getById('box');
        $field = $view->getById('field');
        $session = $view->getSession();
        $this->assertSame(0, (int) ($session->getScroll($box)[1] / 16));
        $session->focus($field);
        $tui->setFocus($view->getRoot());
        $tui->processRender();
        $this->assertSame(4, (int) ($session->getScroll($box)[1] / 16));
        $this->assertStringContainsString('deep', implode("\n", $screen()));
        $session->scroll($box, 0, 0);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(0, (int) ($session->getScroll($box)[1] / 16));
        $result = $session->render();
        $bounds = $result->getBounds($field)[0];
        $port = $result->getScrollGeometry($box)->port;
        $this->assertGreaterThanOrEqual($port->y + $port->height, $bounds->y);
        $this->assertNotSame($field, $result->getElementAt($bounds->x + 1, $bounds->y + 1));
        $this->assertSame($field, $session->getFocusedElement());
    }

    #[DataProvider('provideDensities')]
    public function testTheRoomKeptUnderTheFocusedWidgetDoesNotScrollPastTheEnd(Density $density)
    {
        [$tui, $view, $screen] = $this->mount('<div id="box" style="overflow: auto; max-height: 3">'.$this->lines(4).'<input id="field" value="deep" style="scroll-margin-bottom: 2"></div>', $density);
        $session = $view->getSession();
        $session->focus($view->getById('field'));
        $tui->setFocus($view->getRoot());
        $tui->processRender();
        $this->assertSame(2, (int) ($session->getScroll($view->getById('box'))[1] / 16));
        $this->assertSame(['line 3', 'line 4', '> deep'], \array_map(static fn (string $line) => trim(mb_substr($line, 0, 49)), \array_slice($screen(), 0, 3)));
    }

    #[DataProvider('provideDensities')]
    public function testAWidgetScrolledIntoViewHasItsBoxAtTheTopNotItsMargin(Density $density)
    {
        [$tui, $view, $screen] = $this->mount('<div id="box" style="overflow: auto; max-height: 3">'.$this->lines(3).'<h2 id="target" style="margin: 1 0">Target</h2>'.$this->lines(4).'</div>', $density);
        $session = $view->getSession();
        $session->navigate('#target');
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(4, (int) ($session->getScroll($view->getById('box'))[1] / 16));
        $this->assertSame(['Target', '', 'line 1'], \array_map(static fn (string $line) => trim(mb_substr($line, 0, 49)), \array_slice($screen(), 0, 3)));
        [$tui, $view] = $this->mount('<div id="box" style="overflow: auto; max-height: 3">'.$this->lines(6).'<input id="field" value="deep" style="margin: 1 0"><p>last</p></div>', $density);
        $session = $view->getSession();
        $session->focus($view->getById('field'));
        $tui->setFocus($view->getRoot());
        $tui->processRender();
        $this->assertSame(5, (int) ($session->getScroll($view->getById('box'))[1] / 16));
    }

    #[DataProvider('provideViewportProfiles')]
    public function testABlockWiderThanABoxThatClipsSidewaysIsCutNotSqueezed(string $width, Density $density)
    {
        [, , $screen] = $this->mount('<div style="overflow-x: hidden; width: 10; border: 1px solid"><div style="width: '.$width.'">aaaa bbbb cccc dddd eeee ffff</div></div>', $density);
        $this->assertSame(['┌────────┐', '│aaaa bbb│', '│ffff    │', '└────────┘'], \array_map(rtrim(...), \array_slice($screen(), 0, 4)));
    }

    public static function provideViewportWidths(): iterable
    {
        yield 'vw' => ['50vw'];
        yield 'dvw' => ['50dvw'];
        yield 'svw' => ['50svw'];
    }

    public static function provideViewportProfiles(): iterable
    {
        foreach (self::provideViewportWidths() as $name => $arguments) {
            foreach ([Density::Regular, Density::Condensed] as $density) {
                yield $name.' '.$density->value => [...$arguments, $density];
            }
        }
    }

    #[DataProvider('provideDensities')]
    public function testTheWheelScrollsTheContainerUnderThePointer(Density $density)
    {
        [$tui, $view] = $this->mount('<div id="outer" style="overflow: auto; max-height: 6"><div id="inner" style="overflow: auto; max-height: 2">'.$this->lines(4).'</div>'.$this->lines(8).'</div>', $density);
        $inner = $view->getById('inner');
        $outer = $view->getById('outer');
        $session = $view->getSession();
        $this->assertTrue($view->getRoot()->handleWheelAt(0, 2, 1));
        $this->assertSame([1, 0], [self::cells($session->getScroll($inner)[1], 16), self::cells($session->getScroll($outer)[1], 16)]);
        $tui->processRender();
        $view->getRoot()->handleWheelAt(0, 2, 5);
        $this->assertSame(2, self::cells($session->getScroll($inner)[1], 16));
        $tui->processRender();
        $this->assertTrue($view->getRoot()->handleWheelAt(0, 2, 1));
        $this->assertSame(1, self::cells($session->getScroll($outer)[1], 16));
        $this->assertFalse($view->getRoot()->handleWheelAt(0, 2, -0));
        $this->assertFalse($view->getRoot()->handleWheelAt(40, 0, 1));
    }

    #[DataProvider('provideDensities')]
    public function testOverscrollBehaviorContainStopsTheChain(Density $density)
    {
        [$tui, $view] = $this->mount('<div id="outer" style="overflow: auto; max-height: 6"><div id="inner" style="overflow: auto; max-height: 2; overscroll-behavior: contain"><button id="go">Go</button>'.$this->lines(3).'</div>'.$this->lines(8).'</div>', $density);
        $inner = $view->getById('inner');
        $outer = $view->getById('outer');
        $session = $view->getSession();
        $view->getRoot()->handleWheelAt(0, 2, 5);
        $tui->processRender();
        $this->assertSame(2, self::cells($session->getScroll($inner)[1], 16));
        $this->assertFalse($view->getRoot()->handleWheelAt(0, 2, 1));
        $this->assertSame(0, self::cells($session->getScroll($outer)[1], 16));
        $session->focus($view->getById('go'));
        $tui->setFocus($view->getRoot());
        $tui->processRender();
        $session->scroll($inner, $session->getScroll($inner)[0], 32);
        $tui->requestRender();
        $tui->processRender();
        $tui->handleInput("\x1b[6~");
        $this->assertSame(0, self::cells($session->getScroll($outer)[1], 16));
        [$tui, $view] = $this->mount('<div id="outer" style="overflow: auto; max-height: 6"><div id="inner" style="overflow: auto; max-height: 2; overscroll-behavior: contain auto">'.$this->lines(3).'</div>'.$this->lines(8).'</div>', $density);
        $view->getRoot()->handleWheelAt(0, 2, 5);
        $tui->processRender();
        $this->assertTrue($view->getRoot()->handleWheelAt(0, 2, 1));
    }

    #[DataProvider('provideDensities')]
    public function testScrollSnapRestsOnTheBoxOfAChildNotOnItsMargin(Density $density)
    {
        $slides = implode('', \array_map(static fn (int $i) => "<section>slide {$i}</section>", range(1, 4)));
        [$tui, $view, $screen] = $this->mount('<style>section { scroll-snap-align: start; margin: 1 0 }</style><div id="box" style="overflow: auto; max-height: 3; scroll-snap-type: y mandatory">'.$slides.'</div>', $density);
        $box = $view->getById('box');
        $session = $view->getSession();
        $session->scroll($box, 0, $session->getScroll($box)[1] + 16);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(3, self::cells($session->getScroll($box)[1], 16));
        $this->assertSame(['slide 2', '', 'slide 3'], $this->text($screen(), 3));
    }

    #[DataProvider('provideDensities')]
    public function testScrollSnap(Density $density)
    {
        $slides = implode('', \array_map(static fn (int $i) => "<section><p>slide {$i}</p><p>a</p><p>b</p></section>", range(1, 4)));
        [$tui, $view] = $this->mount('<style>section { scroll-snap-align: start }</style><div id="box" style="overflow: auto; max-height: 3; scroll-snap-type: y mandatory">'.$slides.'</div>', $density);
        $box = $view->getById('box');
        $session = $view->getSession();
        foreach ([[1, 3], [5, 9], [-1, 6]] as [$rows, $expected]) {
            $session->scroll($box, 0, $session->getScroll($box)[1] + $rows * 16);
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame($expected, self::cells($session->getScroll($box)[1], 16));
        }
        [$tui, $view] = $this->mount('<style>section { scroll-snap-align: start } section:nth-child(2) { scroll-snap-stop: always }</style><div id="box" style="overflow: auto; max-height: 3; scroll-snap-type: y">'.$slides.'</div>', $density);
        $box = $view->getById('box');
        $session = $view->getSession();
        $session->scroll($box, 0, $session->getScroll($box)[1] + 8 * 16);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(3, self::cells($session->getScroll($box)[1], 16));
        $session->scroll($box, 0, 4 * 16);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(4, self::cells($session->getScroll($box)[1], 16));
        [$tui, $view] = $this->mount('<style>p { scroll-snap-align: center }</style><div id="box" style="overflow: auto; max-height: 3; scroll-snap-type: block mandatory; scroll-padding-top: 0">'.$this->lines(9).'</div>', $density);
        $box = $view->getById('box');
        $session = $view->getSession();
        $session->scroll($box, 0, $session->getScroll($box)[1] + 16);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(1, self::cells($session->getScroll($box)[1], 16));
    }

    #[DataProvider('provideDensities')]
    public function testAGridScrollsSidewaysOverItsTracks(Density $density)
    {
        [$tui, $view, $screen] = $this->mount('<div id="box" style="display: grid; grid-template-columns: repeat(3, 12ch); gap: 1ch; overflow-x: auto; width: 20ch"><p>one</p><p>two</p><p>three</p></div>', $density);
        $box = $view->getById('box');
        $this->assertSame([38, 20], [self::cells($view->getSession()->render()->getScrollGeometry($box)->content->width, 8), self::cells($view->getSession()->render()->getScrollGeometry($box)->port->width, 8)], 'As wide as its tracks, like the cards of the Guardian, not squeezed in the window.');
        $this->assertSame('one          two', rtrim($screen()[0]));
        $view->getSession()->scroll($box, 13 * 8, $view->getSession()->getScroll($box)[1]);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame('two          three', rtrim($screen()[0]));
        [, $view] = $this->mount('<div id="box" style="display: grid; grid-template-columns: repeat(3, 60%); overflow-x: auto; width: 20ch"><p>one</p><p>two</p><p>three</p></div>', $density);
        $this->assertSame(36, self::cells($view->getSession()->render()->getScrollGeometry($view->getById('box'))->content->width, 8), 'Percentages of the window.');
    }

    #[DataProvider('provideDensities')]
    public function testScrollSnapSideways(Density $density)
    {
        $cards = implode('', \array_map(static fn (int $i) => "<pre>card {$i}    </pre>", range(1, 5)));
        [$tui, $view] = $this->mount('<style>pre { scroll-snap-align: none start }</style><div id="row" style="display: flex; overflow-x: auto; width: 20ch; scroll-snap-type: x mandatory">'.$cards.'</div>', $density);
        $row = $view->getById('row');
        $view->getSession()->scroll($row, $view->getSession()->getScroll($row)[0] + 1 * 8, $view->getSession()->getScroll($row)[1]);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(10, self::cells($view->getSession()->getScroll($row)[0], 8), 'A small scroll goes to the next card.');
        $view->getSession()->scroll($row, $view->getSession()->getScroll($row)[0] + (-2) * 8, $view->getSession()->getScroll($row)[1]);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(0, self::cells($view->getSession()->getScroll($row)[0], 8));
    }

    #[DataProvider('provideDensities')]
    public function testStickyFootersStayAboveTheBottom(Density $density)
    {
        [$tui, $view, $screen] = $this->mount('<style>.foot { position: sticky; bottom: 0 } section p { margin: 0 }</style><div id="box" style="overflow: auto; max-height: 4; scrollbar-width: none"><section><p>A 1</p><p>A 2</p><p class="foot">A end</p></section>'.$this->lines(4).'<p class="foot">Footer</p></div>', $density);
        $lines = \array_map('rtrim', $screen());
        $this->assertSame(['A 1', 'A 2', 'A end', 'Footer'], \array_slice($lines, 0, 4), 'The footer of the box above its bottom, the one of the section where it is.');
        $view->getSession()->scroll($view->getById('box'), $view->getSession()->getScroll($view->getById('box'))[0], 4 * 16);
        $tui->requestRender();
        $tui->processRender();
        $lines = \array_map('rtrim', $screen());
        $this->assertSame('Footer', $lines[3]);
    }

    #[DataProvider('provideDensities')]
    public function testTheBoxOfAStickyHeaderSticksNotItsMargins(Density $density)
    {
        [$tui, $view, $screen] = $this->mount('<div id="box" style="overflow: auto; max-height: 4"><section><h2 style="position: sticky; top: 0; margin: 1 0">Head</h2>'.$this->lines(8).'</section></div>', $density);
        $box = $view->getById('box');
        $view->getSession()->scroll($box, $view->getSession()->getScroll($box)[0], 3 * 16);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(['Head 1', 'line 2', 'line 3', 'line 4'], $this->text($screen(), 4), 'Over the first row, not a margin row away.');
        $view->getSession()->scroll($box, $view->getSession()->getScroll($box)[0], 8 * 16);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(['Head 5', 'line 6', 'line 7', 'line 8'], $this->text($screen(), 4), 'Scrolled to the end too.');
    }

    #[DataProvider('provideDensities')]
    public function testOpaqueStickyBackgroundCoversTheUnderlyingText(Density $density)
    {
        [$tui, $view, $screen] = $this->mount('<div id="box" style="overflow: auto; max-height: 4"><section><h2 style="position: sticky; top: 0; margin: 1 0; background: #000">Head</h2>'.$this->lines(8).'</section></div>', $density);
        $box = $view->getById('box');
        foreach ([[3, ['Head', 'line 2', 'line 3', 'line 4']], [8, ['Head', 'line 6', 'line 7', 'line 8']]] as [$row, $expected]) {
            $view->getSession()->scroll($box, 0, $row * 16);
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame($expected, $this->text($screen(), 4));
        }
    }

    #[DataProvider('provideDensities')]
    public function testTheWheelAndTheArrowKeysScrollSideways(Density $density)
    {
        [$tui, $view] = $this->mount('<div id="box" style="overflow-x: auto; width: 20ch"><pre>'.str_repeat('0123456789', 5).'</pre><button id="go">Go</button></div><input id="field" value="text">', $density);
        $box = $view->getById('box');
        $this->assertTrue($view->getRoot()->handleWheelAt(0, 2, 0, 3));
        $this->assertSame(3, self::cells($view->getSession()->getScroll($box)[0], 8));
        $tui->processRender();
        $this->assertTrue($view->getRoot()->handleWheelAt(0, 2, 2, -1), 'Both ways at once: sideways here, down nowhere.');
        $this->assertSame(2, self::cells($view->getSession()->getScroll($box)[0], 8));
        $view->getSession()->focus($view->getById('go'));
        $tui->setFocus($view->getRoot());
        $tui->processRender();
        $view->getSession()->scroll($box, 0 * 8, $view->getSession()->getScroll($box)[1]);
        $tui->requestRender();
        $tui->processRender();
        $tui->handleInput("\x1b[C");
        $this->assertSame(4, self::cells($view->getSession()->getScroll($box)[0], 8), 'Right scrolls the container around the focus a few columns.');
        $tui->processRender();
        $tui->handleInput("\x1b[D");
        $this->assertSame(0, self::cells($view->getSession()->getScroll($box)[0], 8));
        $view->getSession()->focus($view->getById('field'));
        $tui->setFocus($view->getRoot());
        $tui->processRender();
        $tui->handleInput("\x1b[C");
        $this->assertSame(0, self::cells($view->getSession()->getScroll($box)[0], 8), 'A text field moves its cursor instead, and it is not in the container.');
    }

    #[DataProvider('provideDensities')]
    public function testOverscrollBehaviorXStopsTheChainSideways(Density $density)
    {
        $pre = '<pre>'.str_repeat('0123456789', 5).'</pre>';
        [$tui, $view] = $this->mount('<div id="outer" style="overflow-x: auto; width: 30ch"><div id="inner" style="overflow-x: auto; width: 20ch; overscroll-behavior-x: contain">'.$pre.'</div>'.str_repeat('x', 60).'</div>', $density);
        $view->getSession()->scroll($view->getById('outer'), 5 * 8, $view->getSession()->getScroll($view->getById('outer'))[1]);
        $tui->requestRender();
        $tui->processRender();
        $this->assertFalse($view->getRoot()->handleWheelAt(0, 2, 0, -3), 'At its left end, the container around it does not scroll.');
        $this->assertSame(5, self::cells($view->getSession()->getScroll($view->getById('outer'))[0], 8));
        [$tui, $view] = $this->mount('<div id="outer" style="overflow-x: auto; width: 30ch"><div id="inner" style="overflow-x: auto; width: 20ch">'.$pre.'</div>'.str_repeat('x', 60).'</div>', $density);
        $view->getSession()->scroll($view->getById('outer'), 5 * 8, $view->getSession()->getScroll($view->getById('outer'))[1]);
        $tui->requestRender();
        $tui->processRender();
        $this->assertTrue($view->getRoot()->handleWheelAt(0, 2, 0, -3), 'Without it, the one around it does.');
        $this->assertSame(2, self::cells($view->getSession()->getScroll($view->getById('outer'))[0], 8));
    }

    #[DataProvider('provideDensities')]
    public function testPageKeysScrollTheContainerAroundTheFocus(Density $density)
    {
        [$tui, $view] = $this->mount('<div id="box" style="overflow: auto; max-height: 4"><button id="go" autofocus>Go</button>'.$this->lines(10).'</div><div id="other" style="overflow: auto; max-height: 2"><textarea id="notes">a</textarea>'.$this->lines(4).'</div>', $density);
        $box = $view->getById('box');
        $this->assertSame($view->getById('go'), $view->getSession()->getFocusedElement());
        $this->assertSame($view->getRoot(), $tui->getFocus());
        $tui->handleInput("\x1b[6~");
        $this->assertSame(3, self::cells($view->getSession()->getScroll($box)[1], 16), 'A page is the rows shown but one.');
        $tui->processRender();
        $tui->handleInput("\x1b[6~");
        $tui->handleInput("\x1b[5~");
        $this->assertSame(3, self::cells($view->getSession()->getScroll($box)[1], 16));
        $view->getSession()->focus($view->getById('notes'));
        $tui->setFocus($view->getRoot());
        $tui->processRender();
        $tui->handleInput("\x1b[6~");
        $this->assertSame(0, self::cells($view->getSession()->getScroll($view->getById('other'))[1], 16), 'A textarea pages itself.');
    }

    #[DataProvider('provideDensities')]
    public function testWhatChangesInAContainerScrolledSidewaysIsDrawn(Density $density)
    {
        $wide = implode('', range('a', 'z')).implode('', range('A', 'Z'));
        [$tui, $view, $screen] = $this->mount('<style>#t:hover::after { content: " hovered" }</style><div id="box" style="overflow-x: auto; width: 20ch"><pre>'.$wide.'</pre><p id="t">text</p></div>', $density);
        $this->assertSame('text', rtrim($screen()[1]));
        $this->assertSame($view->getById('t'), $view->getRoot()->handlePointerAt(1, 0));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame('text hovered', rtrim($screen()[1]), 'The line that changed, the others as they were.');
        $this->assertSame('abcdefghijklmnopqrst', rtrim($screen()[0]));
        $this->assertNotSame($view->getById('t'), $view->getRoot()->handlePointerAt(19, 49));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame('text', rtrim($screen()[1]));
    }

    #[DataProvider('provideDensities')]
    public function testBothScrollbars(Density $density)
    {
        [$tui, $view, $screen] = $this->mount(
            '<div id="box" style="overflow: auto; width: 12ch; max-height: 4"><pre>'
            .implode("\n", \array_map(static fn (int $i) => "line {$i} ".str_repeat('-', 10), range(1, 6)))
            .'</pre></div><div style="overflow-x: scroll; width: 12ch; scrollbar-width: thin">fits</div>'
            .'<div style="overflow-x: auto; overflow-y: hidden; width: 12ch">'
            .str_repeat('<p style="white-space: nowrap">a nowrap line, too wide</p>', 2)
            .'</div>',
            $density,
        );
        $box = $view->getById('box');
        $lines = $screen();
        $this->assertSame([0, 0, 6, 3, 17, 11], [
            self::cells($view->getSession()->getScroll($box)[1], 16),
            self::cells($view->getSession()->getScroll($box)[0], 8),
            self::cells($view->getSession()->render()->getScrollGeometry($box)->content->height, 16),
            self::cells($view->getSession()->render()->getScrollGeometry($box)->port->height, 16),
            self::cells($view->getSession()->render()->getScrollGeometry($box)->content->width, 8),
            self::cells($view->getSession()->render()->getScrollGeometry($box)->port->width, 8),
        ]);
        $this->assertSame('line 1 ----┃', $lines[0]);
        $this->assertSame('line 3 ----│', $lines[2]);
        $this->assertSame('━━━━━━━────', $lines[3], 'The bars meet at a blank corner.');
        $this->assertSame('fits', rtrim($lines[4]));
        $this->assertSame('────────────', $lines[5], 'overflow-x: scroll, the bar even when it fits; thin.');
        $this->assertSame('a nowrap lin', $lines[6]);
        $this->assertSame('a nowrap lin', $lines[7], 'overflow-y: hidden: no vertical scrolling.');
        $this->assertSame('━━━━━━──────', $lines[8]);
    }

    #[DataProvider('provideDensities')]
    public function testFocusScrollsTheBoxOfAWidgetIntoViewSidewaysNotItsMargins(Density $density)
    {
        [$tui, $view, $screen] = $this->mount('<style>#bar > * { flex: none }</style><div id="bar" style="display: flex; overflow-x: auto; width: 20ch"><p>aaaaaaaa</p><p>bbbbbbbb</p><p>cccccccc</p><button id="b" style="margin: 0 5ch">four</button><p>dddddddd</p></div>', $density);
        $view->getSession()->focus($view->getById('b'));
        $tui->setFocus($view->getRoot());
        $tui->processRender();
        $this->assertSame(17, self::cells($view->getSession()->getScroll($view->getById('bar'))[0], 8));
        $this->assertSame('ccccccc     [ four ]', mb_substr($screen()[0], 0, 20));
    }

    #[DataProvider('provideDensities')]
    public function testFocusAndTargetsScrollSideways(Density $density)
    {
        $buttons = implode('', \array_map(static fn (int $i) => "<button id=\"b{$i}\">Button {$i}</button>", range(1, 6)));
        [$tui, $view] = $this->mount('<div id="bar" style="display: flex; gap: 1ch; overflow-x: auto; width: 30ch; scroll-padding-inline: 2ch">'.$buttons.'</div><div id="box" style="display: flex; overflow-x: auto; width: 10ch"><pre>'.str_repeat('-', 30).'</pre><p id="far" style="scroll-margin-left: 1ch">far</p></div>', $density);
        $bar = $view->getById('bar');
        $this->assertSame(0, self::cells($view->getSession()->getScroll($bar)[0], 8));
        $width = self::cells($view->getSession()->render()->getScrollGeometry($bar)->content->width, 8);
        $view->getSession()->focus($view->getById('b6'));
        $tui->setFocus($view->getRoot());
        $tui->processRender();
        $this->assertSame($width - 30, self::cells($view->getSession()->getScroll($bar)[0], 8), 'The last button in view, at the right end.');
        $view->getSession()->focus($view->getById('b1'));
        $tui->setFocus($view->getRoot());
        $tui->processRender();
        $this->assertSame(0, self::cells($view->getSession()->getScroll($bar)[0], 8), 'Back to the first one, the scroll-padding kept clear.');
        $view->getSession()->focus($view->getById('b3'));
        $tui->setFocus($view->getRoot());
        $tui->processRender();
        $rect = $view->getSession()->render()->getBounds($view->getById('b3'))[0];
        $this->assertGreaterThanOrEqual(2, self::cells($rect->x, 8));
        $this->assertLessThanOrEqual(28, self::cells($rect->x + $rect->width, 8), 'Within the scroll-padding on both sides.');
        $view->getSession()->navigate('#far');
        $tui->processRender();
        $this->assertSame(23, self::cells($view->getSession()->getScroll($view->getById('box'))[0], 8), 'A target: in view at the right, its scroll-margin kept at its left.');
    }

    #[DataProvider('provideDensities')]
    public function testWideContentScrollsSideways(Density $density)
    {
        $wide = implode('', range('a', 'z')).implode('', range('A', 'Z'));
        [$tui, $view, $screen] = $this->mount('<div id="box" style="overflow-x: auto; width: 20ch"><pre>'.$wide.'</pre><p>Text that wraps in the box.</p><button id="go">Go</button></div><p>after</p>', $density);
        $box = $view->getById('box');
        $session = $view->getSession();
        $geometry = $session->render()->getScrollGeometry($box);
        $lines = $screen();
        $this->assertSame([0, 52, 20], [self::cells($geometry->offsetX, 8), self::cells($geometry->content->width, 8), self::cells($geometry->port->width, 8)]);
        $this->assertSame('abcdefghijklmnopqrst', rtrim($lines[0]));
        $this->assertSame('Text that wraps in', rtrim($lines[1]));
        $this->assertSame('━━━━━━━━────────────', $lines[4]);
        $this->assertSame('after', rtrim($lines[5]));
        $session->scroll($box, 40 * 8, 0);
        $tui->requestRender();
        $tui->processRender();
        $lines = $screen();
        $this->assertSame(32, self::cells($session->getScroll($box)[0], 8));
        $this->assertSame('GHIJKLMNOPQRSTUVWXYZ', rtrim($lines[0]));
        $this->assertSame('────────────━━━━━━━━', $lines[4]);
        $go = $view->getById('go');
        $result = $session->render();
        $bounds = $result->getBounds($go)[0];
        $this->assertLessThan(0.0, $bounds->x + $bounds->width);
        $this->assertNotSame($go, $result->getElementAt($bounds->x + 8, $bounds->y + 8));
        $session->scroll($box, $session->getScroll($box)[0] - 30 * 8, 0);
        $tui->requestRender();
        $tui->processRender();
        $result = $session->render();
        $bounds = $result->getBounds($go)[0];
        $this->assertSame([2, -2, 6, 0], [self::cells($session->getScroll($box)[0], 8), self::cells($bounds->x, 8), self::cells($bounds->width, 8), self::cells($result->getScrollGeometry($box)->port->x, 8)]);
        $this->assertSame($go, $result->getElementAt(0, $bounds->y + 8));
    }

    #[DataProvider('provideDensities')]
    public function testScrolledTextareaKeepsItsWholeBoundsAndClipsItsHits(Density $density)
    {
        foreach ([false, true] as $bordered) {
            $html = '<div id="box" style="overflow: auto; max-height: 6">'.$this->lines(1).'<textarea id="notes" rows="3"></textarea>'.$this->lines(6).'</div>';
            [$tui, $view] = $this->mount(($bordered ? '<style>textarea{border:1px solid;box-sizing:content-box}</style>' : '').$html, $density);
            $box = $view->getById('box');
            $notes = $view->getById('notes');
            $session = $view->getSession();
            $whole = $session->render()->getBounds($notes)[0];
            $height = $bordered ? 5 : 3;
            $this->assertSame([1, $height], [self::cells($whole->y, 16), self::cells($whole->height, 16)]);
            $session->scroll($box, 0, 2 * 16);
            $tui->requestRender();
            $tui->processRender();
            $result = $session->render();
            $bounds = $result->getBounds($notes)[0];
            $this->assertSame([-1, $whole->x, $whole->width, $height], [self::cells($bounds->y, 16), $bounds->x, $bounds->width, self::cells($bounds->height, 16)]);
            $port = $result->getScrollGeometry($box)->port;
            $this->assertSame([0, 6], [self::cells($port->y, 16), self::cells($port->height, 16)]);
            $this->assertNotSame($notes, $result->getElementAt($bounds->x + 4, -8));
            $this->assertSame($notes, $result->getElementAt($bounds->x + 4, 8));
            $clips = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'push-clip' === $operation['type']));
            $this->assertContains(['type' => 'push-clip', 'x' => $port->x, 'y' => $port->y, 'width' => $port->width, 'height' => $port->height, 'clip-x' => true, 'clip-y' => true], $clips);
            $session->scroll($box, 0, 0);
            $tui->requestRender();
            $tui->processRender();
            $result = $session->render();
            $this->assertEquals($whole, $result->getBounds($notes)[0]);
            $this->assertSame($notes, $result->getElementAt($whole->x + 4, $whole->y + 8));
        }
    }

    #[DataProvider('provideDensities')]
    public function testOverflowClipsItsSpecifiedAxesForDrawingAndHits(Density $density)
    {
        [$tui, $view] = $this->mount('<div id="box" style="overflow: hidden; height: 3; width: 10; border: 1px solid"><p>x</p><input id="wide" style="width: 20"><input id="below"></div><p>after</p>', $density);
        $result = $view->getSession()->render();
        $box = $view->getById('box');
        $wide = $view->getById('wide');
        $below = $view->getById('below');
        $this->assertCount(1, $result->getBounds($box));
        $this->assertNotEmpty($result->getBounds($wide));
        $clips = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'push-clip' === $operation['type']));
        $this->assertContains(['type' => 'push-clip', 'x' => 8.0, 'y' => 16.0, 'width' => 64.0, 'height' => 16.0, 'clip-x' => true, 'clip-y' => true], $clips);
        $this->assertNotSame($wide, $result->getElementAt(12, 56));
        $bounds = $result->getBounds($below)[0];
        $this->assertGreaterThanOrEqual(32.0, $bounds->y);
        $this->assertNotSame($below, $result->getElementAt(12, 56));
        [, $view] = $this->mount('<div style="overflow-x: clip; width: 10"><p>x</p><div style="height: 1"><input id="past" style="margin-top: 2"></div></div>', $density);
        $result = $view->getSession()->render();
        $past = $view->getById('past');
        $bounds = $result->getBounds($past)[0];
        $this->assertSame(48.0, $bounds->y);
        $clips = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'push-clip' === $operation['type']));
        $this->assertContains(['type' => 'push-clip', 'x' => 0.0, 'y' => 0.0, 'width' => 80.0, 'height' => 32.0, 'clip-x' => true, 'clip-y' => false], $clips);
        $this->assertSame($past, $result->getElementAt($bounds->x + 4, $bounds->y + 8));
    }

    #[DataProvider('provideDensities')]
    public function testStickyOffsetsUseTerminalLengthMetrics(Density $density)
    {
        foreach ([['position:sticky;top:2', 32.0], ['position:sticky;top:16px', 16.0], ['position:sticky', -48.0], ['position:relative;top:2', -16.0]] as [$style, $expected]) {
            [$tui, $view] = $this->mount('<div id="box" style="overflow:auto;max-height:4"><p id="heading" style="'.$style.'">Head</p>'.$this->lines(8).'</div>', $density);
            $session = $view->getSession();
            $heading = $view->getById('heading');
            $session->scroll($view->getById('box'), 0, 48);
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame($expected, $session->render()->getBounds($heading)[0]->y, $style);
        }
        $parser = new \Symfony\Component\HtmlRenderer\Css\CssParser();
        $this->assertTrue($parser->supports('(position: absolute)'));
        $this->assertFalse($parser->supports('(position: sideways)'));
    }

    #[DataProvider('provideDensities')]
    public function testStickyHeadersStayWithinTheirSections(Density $density)
    {
        $section = static fn (string $name, int $count) => "<section><h2>{$name}</h2>".implode('', \array_map(static fn (int $i) => "<p>{$name} {$i}</p>", range(1, $count))).'</section>';
        $html = '<style>.top { position: sticky; top: 0 } h2 { position: sticky; top: 1; margin: 0 }</style><div id="box" style="overflow: auto; max-height: 4"><p class="top" id="top">Header</p>'.$section('A', 3).$section('B', 4).'</div>';
        foreach ([false, true] as $opaque) {
            [$tui, $view, $screen] = $this->mount(($opaque ? '<style>.top,h2{background:#000}</style>' : '').$html, $density);
            $session = $view->getSession();
            $box = $view->getById('box');
            $headings = $view->querySelectorAll('h2');
            $session->scroll($box, 0, 2 * 16);
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame(['Header', $opaque ? 'A' : 'A 2', 'A 3', 'B'], $this->text($screen(), 4));
            $result = $session->render();
            $this->assertSame($view->getById('top'), $result->getElementAt(20, 8));
            $bounds = $result->getBounds($headings[0])[0];
            $this->assertSame([1, 1], [self::cells($bounds->y, 16), self::cells($bounds->height, 16)]);
            $session->scroll($box, 0, 5 * 16);
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame(['Header', $opaque ? 'B' : 'B 1', 'B 2', 'B 3'], $this->text($screen(), 4));
            $result = $session->render();
            $this->assertSame([-16.0, 16.0], [$result->getBounds($headings[0])[0]->y, $result->getBounds($headings[1])[0]->y]);
            $this->assertSame($headings, $view->querySelectorAll('h2'));
        }
    }

    private static function assertDisplay(HtmlView $view, string $id, string $expected): void
    {
        self::assertSame($expected, $view->getSession()->render()->getComputedStyle($view->getById($id))['display']);
    }

    private static function cells(float $distance, int $cellSize): int
    {
        $cells = $distance / $cellSize;
        self::assertSame((float) (int) $cells, $cells);

        return (int) $cells;
    }

    private function mount(string $html, Density $density): array
    {
        $terminal = new VirtualTerminal(50, 20);
        $tui = new Tui(null, $terminal);
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16)));
        $view->mount($tui);
        $this->mounted[] = [$tui, $view];
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(50, 20);

        return [$tui, $view, static function () use ($terminal, $buffer): array {
            $buffer->write($terminal->consumeOutput());

            return explode("\n", $buffer->getScreen());
        }];
    }

    private function lines(int $count): string
    {
        return implode('', \array_map(static fn (int $i) => "<p>line {$i}</p>", range(1, $count)));
    }

    private function text(array $lines, int $count): array
    {
        return \array_map(static fn (string $line) => rtrim($line, ' │┃'), \array_slice($lines, 0, $count));
    }
}
