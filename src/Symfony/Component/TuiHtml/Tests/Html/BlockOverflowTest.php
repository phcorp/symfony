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

/**
 * The content of a block in the flow past a height it sets, like CSS overflow: visible.
 */
final class BlockOverflowTest extends TestCase
{
    private const PAGE = '<style>p { margin: 0 } .b { height: 2; border: 1px solid; width: 20ch; box-sizing: content-box; %s }</style><div class="b"><p>one</p><p>two</p><p>three overflowing</p><p>four overflowing</p></div><p>after</p><p>second</p>';

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideLayoutsDrawingPastTheirHeight(): iterable
    {
        yield 'a flex column' => ['display: flex; flex-direction: column'];
        yield 'a flex column of items at its start' => ['display: flex; flex-direction: column; justify-content: space-between'];
        yield 'a grid' => ['display: grid'];
        yield 'a grid of rows sharing its height, as tall as their content' => ['display: grid; grid-template-rows: repeat(4, 1fr)'];
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: list<string>}>
     */
    public static function provideItems(): iterable
    {
        yield 'an item of a flex row' => ['display: flex', ''];
        yield 'an item of a flex column' => ['display: flex; flex-direction: column', ''];
        yield 'an item of a grid' => ['display: grid', ''];
        // Like Chrome in quirks mode: its baseline that of its last line, past it, and the line holding it, which has no
        // strut, only as tall as the box, so what follows draws over what overflows it
        yield 'an inline-block' => ['', 'display: inline-block', ['┌────────────────────┐', '│one                 │', '│two                 │', '└three─overflowing───┘', 'after overflowing', 'second']];
    }

    #[DataProvider('provideItems')]
    public function testTheContentOfAnItemGoesOnPastIt(string $container, string $declarations, ?array $expected = null)
    {
        $page = str_replace(['<div class="b">', '</div><p>after'], ['<div style="'.$container.'"><div class="b">', '</div></div><p>after'], self::PAGE);
        $this->assertSame($expected ?? $this->screen(\sprintf(self::PAGE, '')), $this->screen(\sprintf($page, $declarations)), null === $expected ? 'Like a block.' : 'Its content past it, like Chrome.');
    }

    public function testAGrowingItemOfAFlexColumnGrowsToItsLeastSize()
    {
        // CSS grows it past its height of one row to three, its least size, like Chrome: its content not cut
        $this->assertSame(['one', 'two', 'x', 'after'], $this->screen('<style>p { margin: 0 }</style><div style="display: flex; flex-direction: column; height: 4"><div style="height: 1; flex: 1"><p>one</p><p>two</p></div><p>x</p></div><p>after</p>'));
    }

    /**
     * @return iterable<string, array{0: string, 1?: list<string>}>
     */
    public static function provideBoxesOfAHeight(): iterable
    {
        yield 'overflow: hidden' => ['overflow: hidden'];
        yield 'overflow: clip' => ['overflow: clip'];
        yield 'paint containment' => ['contain: paint'];
        // Not clipping, like Chrome: its content past it, over its bottom border, under the text after it
        $past = ['┌────────────────────┐', '│one                 │', '│two                 │', '└three─overflowing───┘', 'after overflowing', 'second'];
        yield 'a height in pixels, rounded to rows' => ['height: 32px', $past];
        yield 'a height of a custom property in ems, rounded to rows' => ['--height: 2em; height: var(--height)', $past];
        // Not clipping either: like Chrome, their content overflows above their top too, over the top border, what is
        // above the page not drawn
        $end = ['┌two─────────────────┐', '│three overflowing   │', '│four overflowing    │', '└────────────────────┘', 'after', 'second'];
        yield 'a flex column of items at its end' => ['display: flex; flex-direction: column; justify-content: flex-end', $end];
        yield 'a flex column of items at its center' => ['display: flex; flex-direction: column; justify-content: center', ['┌one─────────────────┐', '│two                 │', '│three overflowing   │', '└four─overflowing────┘', 'after', 'second']];
        yield 'a grid of rows at its end' => ['display: grid; align-content: end', $end];
    }

    #[DataProvider('provideBoxesOfAHeight')]
    public function testTheContentIsCutOnlyAtABoxThatClips(string $declarations, ?array $expected = null)
    {
        $this->assertSame($expected ?? [
            '┌────────────────────┐',
            '│one                 │',
            '│two                 │',
            '└────────────────────┘',
            'after',
            'second',
        ], $this->screen(\sprintf(self::PAGE, $declarations)));
    }

    public function testAShareOfARoundedHeightIsRounded()
    {
        // Like height: 100% in a bar of 3rem: its third line past it, under the text after it, like Chrome
        $this->assertSame(['one', 'two', 'after overflowing'], $this->screen('<style>p { margin: 0 }</style><div style="height: 2em"><div style="height: 100%"><p>one</p><p>two</p><p>three overflowing</p></div></div><p>after</p>'));
    }

    /**
     * @return list<string>
     */
    private function screen(string $html): array
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);
        \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build($html)->mount($tui);
        $tui->start();
        $tui->processRender();
        $tui->stop();
        $screen = new ScreenBuffer(40, 10);
        $screen->write($terminal->getOutput());

        return array_values(array_filter(\array_map('rtrim', explode("\n", $screen->getScreen())), static fn (string $line): bool => '' !== $line));
    }
}
