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
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Internal\TerminalHyperlink;
use Symfony\Component\TuiHtml\Render\CellBuffer;

final class IncrementalLayoutTest extends TestCase
{
    private const COLUMNS = 60;
    private const ROWS = 120;
    private const PARAGRAPHS = 24;
    private const CELL_WIDTH = 8;
    private const CELL_HEIGHT = 16;

    /**
     * A fixed subset of the full matrix kept in the HtmlRenderer tools (run/full-matrix): every mutation kind
     * (innerHTML, class, scroll), every class family of page() (display, margins, negative margins, positioning,
     * floats, overflowing width, list items) and every page shape.
     */
    public static function provideChanges(): iterable
    {
        $slot = static fn (string ...$contents): array => \array_map(static fn (string $html): array => ['html', 'slot', $html], $contents);
        $floated = static fn (string $text): string => '<div class="flt" style="height: 4em">'.$text.'</div><p>Beside</p>';
        yield 'floats going on past the article in turn' => [$slot($floated('F'), '<p>Three</p>', $floated('G'), $floated('H'), '<p>Four</p>'), ['plain', 'last']];
        $tall = '<p>Two</p><p>more</p><p>and more</p>';
        yield 'grown and shrunk in a box scrolled down' => [[['scroll', 'scrollbox', '6'], ...$slot($tall, '<p>Three</p>', ''), ['scroll', 'scrollbox', '-4'], ...$slot($tall, '<p>Four</p>')], ['scrolled']];
        // A sibling of every class in turn, the slot first and changed between, on a page of every other shape
        $classes = \array_map(static fn (string $class): array => ['class', 'p6', $class], ['rel', 'abs', 'flt', 'wide', 'item', 'gone', 'far', 'pull', '']);
        yield 'a sibling of every class in turn, on a page of every shape' => [[...$slot($tall), ...\array_slice($classes, 0, 5), ...$slot('<p>Three</p>'), ...\array_slice($classes, 5)], ['first', 'contents', 'before', 'two', 'boxed', 'scroller', 'hidden']];
    }

    #[DataProvider('provideChanges')]
    public function testNativeMutationsMatchIndependentFreshStylesGeometryPaintLinksAndHits(array $changes, array $options)
    {
        $view = new HtmlBuilder()->build(self::page(['title' => 'Title', 'slot' => '<p>One</p>'], [], $options));
        self::frame($view);
        $document = $view->getDocument();
        $first = $view->getById('p1');
        $scrolled = [];
        foreach ($changes as [$change, $id, $value]) {
            if ('fill' === $change) {
                // The former per-element native-widget expansion setter has no DOM operation.
                continue;
            }
            $element = $view->getById($id);
            if ('html' === $change) {
                $element->innerHTML = $value;
            } elseif ('class' === $change) {
                $element->setAttribute('class', $value);
            } else {
                $scrolled[$id] = ($scrolled[$id] ?? 0) + (int) $value;
                $view->getSession()->scroll($element, 0, $scrolled[$id] * self::CELL_HEIGHT);
            }
            [$lines, $actual] = self::frame($view);
            $fresh = new HtmlBuilder()->build(clone $document);
            self::frame($fresh);
            foreach ($scrolled as $scrollId => $rows) {
                $fresh->getSession()->scroll($fresh->getById($scrollId), 0, $rows * self::CELL_HEIGHT);
            }
            [$freshLines, $expected] = self::frame($fresh);
            $this->assertSame($document, $view->getDocument());
            $this->assertSame($first, $view->getById('p1'));
            $this->assertSame(self::state($expected), self::state($actual), $change.' '.$id);
            $this->assertSame($expected->getDisplayList()->getOperations(), $actual->getDisplayList()->getOperations());
            $this->assertSame($freshLines, $lines);
            $this->assertSame(self::hitsAndLinks($expected, $freshLines), self::hitsAndLinks($actual, $lines));
            $this->assertSame($actual, $view->getSession()->render());
        }
    }

    public function testAChangedSiblingRetainsItsRelativeAbsoluteFloatAndHiddenGeometry()
    {
        $plain = new HtmlBuilder()->build(self::page());
        [, $plainResult] = self::frame($plain);
        $gone = new HtmlBuilder()->build(self::page(['title' => 'Title', 'slot' => '<p>One</p>'], ['p6' => 'gone']));
        [, $goneResult] = self::frame($gone);
        $view = new HtmlBuilder()->build(self::page());
        self::frame($view);
        $view->getById('slot')->innerHTML = '<p>Two</p>';
        self::frame($view);
        $view->getById('slot')->innerHTML = '<p>One</p>';
        self::frame($view);
        $view->getById('p6')->setAttribute('class', 'rel');
        [, $relative] = self::frame($view);
        $this->assertSame(self::bounds($plainResult, $plain->getById('p6'))[0][1] + 16, self::bounds($relative, $view->getById('p6'))[0][1]);
        $this->assertSame(self::bounds($plainResult, $plain->getById('p7')), self::bounds($relative, $view->getById('p7')));
        $view->getById('p6')->setAttribute('class', 'abs');
        [, $absolute] = self::frame($view);
        foreach (['p7', 'p20'] as $id) {
            $this->assertSame(self::bounds($goneResult, $gone->getById($id)), self::bounds($absolute, $view->getById($id)));
        }
        $view->getById('p6')->setAttribute('class', 'flt');
        [, $floated] = self::frame($view);
        $this->assertSame(12.0 * self::CELL_WIDTH, self::bounds($floated, $view->getById('p6'))[0][2]);
        $view->getById('p6')->setAttribute('class', 'gone');
        [, $hidden] = self::frame($view);
        foreach (['p7', 'p20'] as $id) {
            $this->assertSame(self::bounds($goneResult, $gone->getById($id)), self::bounds($hidden, $view->getById($id)));
        }
        $view->getById('p6')->setAttribute('class', '');
        [, $restored] = self::frame($view);
        foreach (['p5', 'p6', 'p7', 'p20'] as $id) {
            $this->assertSame(self::bounds($plainResult, $plain->getById($id)), self::bounds($restored, $view->getById($id)));
        }
    }

    public function testSameHeightMutationPreservesSiblingGeometryAndThePriorFrame()
    {
        $view = new HtmlBuilder()->build(self::page());
        $view->getById('slot')->innerHTML = '<p>Two</p>';
        [, $before] = self::frame($view);
        $first = $view->getById('p1');
        $last = $view->getById('p'.self::PARAGRAPHS);
        $bounds = [self::bounds($before, $first), self::bounds($before, $last)];
        $view->getById('slot')->innerHTML = '<p>Three</p>';
        [, $after] = self::frame($view);
        $this->assertNotEmpty($bounds[0]);
        $this->assertSame($bounds, [self::bounds($after, $first), self::bounds($after, $last)]);
        $this->assertSame($bounds, [self::bounds($before, $first), self::bounds($before, $last)]);
        $this->assertSame($after, $view->getSession()->render());
    }

    public function testSameHeightMutationPreservesSiblingGeometryInsideAScrollPort()
    {
        $view = new HtmlBuilder()->build(self::page(['title' => 'Title', 'slot' => '<p>One</p>'], [], ['scrolled']));
        $view->getById('slot')->innerHTML = '<p>Two</p>';
        [, $before] = self::frame($view);
        $ids = ['p1', 'inner', 'p'.self::PARAGRAPHS];
        $bounds = \array_map(static fn (string $id): array => self::bounds($before, $view->getById($id)), $ids);
        $view->getById('slot')->innerHTML = '<p>Three</p>';
        [, $after] = self::frame($view);
        $this->assertNotNull($before->getScrollGeometry($view->getById('scrollbox')));
        $this->assertSame($bounds, \array_map(static fn (string $id): array => self::bounds($after, $view->getById($id)), $ids));
        $this->assertEquals($before->getScrollGeometry($view->getById('scrollbox')), $after->getScrollGeometry($view->getById('scrollbox')));
    }

    public function testSameHeightMutationPreservesSiblingBoundsAndClippedPointerOwnership()
    {
        $view = new HtmlBuilder()->build(self::page(['title' => 'Title', 'slot' => '<p>One</p>'], [], ['hidden']));
        $view->getById('slot')->innerHTML = '<p>Two</p>';
        [$beforeLines, $before] = self::frame($view);
        $container = $view->querySelector('article')->parentElement;
        $beforeHits = self::hitsAndLinks($before, $beforeLines)[0];
        $bounds = \array_map(static fn (string $id): array => self::bounds($before, $view->getById($id)), ['p1', 'inner', 'p'.self::PARAGRAPHS]);
        $view->getById('slot')->innerHTML = '<p>Three</p>';
        [$afterLines, $after] = self::frame($view);
        $this->assertNotNull($before->getScrollGeometry($container));
        $this->assertSame($bounds, \array_map(static fn (string $id): array => self::bounds($after, $view->getById($id)), ['p1', 'inner', 'p'.self::PARAGRAPHS]));
        $this->assertSame($beforeHits, self::hitsAndLinks($after, $afterLines)[0]);
    }

    public function testCounterSiblingsFollowEveryReplacement()
    {
        $items = static fn (string $text, int $count): string => implode('', \array_map(static fn (int $i): string => "<div class=\"item\">$text $i</div>", range(1, $count)));
        $page = static fn (string $slot): string => '<!DOCTYPE html><html><head><style>body { counter-reset: c } .item { counter-increment: c } .item::before { content: counter(c) ". " }</style></head><body><main><div id="slot">'.$slot.'</div><div id="list">'.$items('Item', 60).'</div></main><p class="item">After</p></body></html>';
        $view = new HtmlBuilder()->build($page($items('Slot', 3)));
        self::frame($view);
        foreach ([$items('Other', 3), $items('Fewer', 2), $items('More', 4), '<p>None</p>', $items('Back', 3)] as $slot) {
            $view->getById('slot')->innerHTML = $slot;
            [$lines, $actual] = self::frame($view);
            $fresh = new HtmlBuilder()->build($page($slot));
            [$freshLines, $expected] = self::frame($fresh);
            $this->assertSame($freshLines, $lines, $slot);
            $this->assertSame($expected->getDisplayList()->getOperations(), $actual->getDisplayList()->getOperations());
        }
    }

    public function testManyChildrenStillExposeFocusWithinAndInvalidState()
    {
        $html = '<!DOCTYPE html><html><head><style>#box > h3 { display: none } #box:focus-within > h3 { display: block } fieldset:invalid > h2 { display: none }</style></head><body><fieldset id="box"><h2>Valid</h2><h3>Focused</h3>'.implode('', \array_map(static fn (int $i): string => "<p id=\"f$i\"><input id=\"i$i\" value=\"$i\" required> Field $i</p>", range(1, 20))).'</fieldset></body></html>';
        $view = new HtmlBuilder()->build($html);
        [, $result] = self::frame($view);
        $row = static fn (RenderingResult $result): float => self::bounds($result, $view->getById('i1'))[0][1];
        $start = $row($result);
        $view->getSession()->focus($view->getById('i5'));
        [, $focused] = self::frame($view);
        $this->assertGreaterThan($start, $row($focused), 'Its heading of the focus shown.');
        $view->getSession()->focus(null);
        [, $blurred] = self::frame($view);
        $this->assertSame($start, $row($blurred));
        $view->getById('f7')->innerHTML = '<input id="i7" value="" required> Field 7';
        [, $invalid] = self::frame($view);
        $this->assertLessThan($start, $row($invalid), 'Its heading of a valid one hidden.');
        $view->getById('f7')->innerHTML = '<input id="i7" value="7" required> Field 7';
        [, $valid] = self::frame($view);
        $this->assertSame($start, $row($valid));
    }

    public function testMovedDisclosureChildrenKeepTheirClippingAndPointerOwners()
    {
        $page = static fn (string $slot): string => '<!DOCTYPE html><html><body><details open style="height: 12em; overflow: hidden"><summary>Summary</summary><div id="slot">'.$slot.'</div>'.implode('', \array_map(static fn (int $i): string => "<p id=\"p$i\">Paragraph $i <a href=\"#p$i\">link</a></p>", range(1, self::PARAGRAPHS))).'</details><p id="after">After</p></body></html>';
        $view = new HtmlBuilder()->build($page('<p>One</p>'));
        self::frame($view);
        foreach (['<p>Two</p><p>more</p><p>and more</p>', '<p>Three</p>', '<p>Four</p><p>more</p>'] as $slot) {
            $view->getById('slot')->innerHTML = $slot;
            self::assertFresh($view);
        }
    }

    public function testReplacingMovedChildrenDoesNotReuseDetachedNodeGeometry()
    {
        $page = static fn (string $slot, string $text): string => '<!DOCTYPE html><html><body><article id="article"><div id="slot" style="border: 1px solid">'.$slot.'</div>'.implode('', \array_map(static fn (int $i): string => "<p id=\"p$i\">$text $i <a href=\"#p$i\">link</a></p>", range(1, self::PARAGRAPHS))).'</article></body></html>';
        $tall = '<p>Two</p><p>more</p><p>and more</p>';
        $view = new HtmlBuilder()->build($page('<p>One</p>', 'Paragraph'));
        self::frame($view);
        $view->getById('slot')->innerHTML = $tall;
        self::frame($view);
        foreach (['Other', 'Another', 'Yet another'] as $text) {
            $old = $view->getById('p1');
            gc_collect_cycles();
            $view->getById('article')->innerHTML = '<div id="slot" style="border: 1px solid">'.$tall.'</div>'.implode('', \array_map(static fn (int $i): string => "<p id=\"p$i\">$text $i <a href=\"#p$i\">link</a></p>", range(1, self::PARAGRAPHS)));
            $this->assertNotSame($old, $view->getById('p1'));
            $this->assertFalse($old->isConnected);
            unset($old);
            self::assertFresh($view);
        }
    }

    public function testListMarkerChangesDoNotLeaveStaleFloatGeometry()
    {
        $page = static fn (string $class): string => '<!DOCTYPE html><html><head><style>.flt { float: left; width: 6ch; height: 6em } .none { list-style: none }</style></head><body><main><ul><li id="a" class="'.$class.'">One</li><li class="none"><div class="flt">F</div>Beside it</li><li class="none">Following item</li></ul><p id="after">After the list</p></main></body></html>';
        $view = new HtmlBuilder()->build($page(''));
        self::frame($view);
        foreach (['none', ''] as $class) {
            $view->getById('a')->setAttribute('class', $class);
            [$lines, $actual] = self::frame($view);
            $fresh = new HtmlBuilder()->build($page($class));
            [$freshLines, $expected] = self::frame($fresh);
            $this->assertSame($freshLines, $lines, $class);
            $this->assertSame(self::bounds($expected, $fresh->getById('after')), self::bounds($actual, $view->getById('after')));
        }
    }

    public function testInternalFragmentLinkMarksDoNotReachThePhysicalTerminal()
    {
        $html = '<!DOCTYPE html><html><body><div id="slot"><p>One</p></div>'.implode('', \array_map(static fn (int $i): string => "<p id=\"p$i\">Paragraph $i</p>", range(1, 30))).'</body></html>';
        $terminal = new VirtualTerminal(self::COLUMNS, self::ROWS);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build($html);
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $marks = "\x1b]8;".TerminalHyperlink::FRAGMENT_LINK;
            $this->assertStringNotContainsString($marks, $terminal->getOutput());
            $view->getById('slot')->innerHTML = '<p><a href="#p30">Two</a></p>';
            $tui->requestRender();
            $tui->processRender();
            $this->assertStringNotContainsString($marks, $terminal->getOutput());
            $view->getById('p30')->textContent = 'Paragraph 30, again';
            $tui->requestRender();
            $tui->processRender();
            $this->assertStringNotContainsString($marks, $terminal->getOutput());
        } finally {
            $tui->stop();
        }
    }

    public static function provideArticles(): iterable
    {
        // It keeps its floats, its own not asked about each time: those of its children are
        yield 'keeping its floats' => ['article { background: #000080 }', 30];
        // Its floats may go on past it, which those of its children tell: those that changed only asked again
        yield 'letting them go on past it' => ['', 30];
        yield 'letting them go on past it, four times as long' => ['', 120];
    }

    #[DataProvider('provideArticles')]
    public function testRepeatedArticleChangesRetainFreshGeometryAndPaint(string $css, int $blocks)
    {
        $html = '<!DOCTYPE html><html><head><style>'.$css.'</style></head><body><h1>Title</h1><article><div id="slot"><p>One</p></div>'.str_repeat('<div><p>Block</p></div>', $blocks).'</article></body></html>';
        $view = new HtmlBuilder()->build($html);
        self::frame($view);
        foreach (['Two', 'Three'] as $text) {
            $view->getById('slot')->innerHTML = '<p>'.$text.'</p>';
            [$lines, $actual] = self::frame($view);
            $fresh = new HtmlBuilder()->build(clone $view->getDocument());
            [$freshLines, $expected] = self::frame($fresh);
            $this->assertSame($expected->getDisplayList()->getOperations(), $actual->getDisplayList()->getOperations());
            $this->assertSame(self::state($expected), self::state($actual));
            $this->assertSame($freshLines, $lines);
        }
    }

    public function testCssFlexViewportFillSurvivesNativeContentMutation()
    {
        $view = new HtmlBuilder()->build('<!doctype html><style>html,body,p{margin:0}main{display:flex;flex-direction:column;height:100vh;font-size:16px;line-height:16px}#slot{flex:1}</style><main><div id="slot"><p>One</p></div><footer id="after">After</footer></main>');
        [, $initial] = self::frame($view);
        $slot = $view->getById('slot');
        $after = $view->getById('after');
        $this->assertSame((self::ROWS - 1.0) * self::CELL_HEIGHT, self::bounds($initial, $slot)[0][3]);
        $this->assertSame((self::ROWS - 1.0) * self::CELL_HEIGHT, self::bounds($initial, $after)[0][1]);
        $slot->innerHTML = '<p>Two</p><p>More</p>';
        [, $changed] = self::frame($view);
        $this->assertSame($slot, $view->getById('slot'));
        $this->assertSame(self::bounds($initial, $slot), self::bounds($changed, $slot));
        $this->assertSame(self::bounds($initial, $after), self::bounds($changed, $after));
    }

    private static function page(array $parts = ['title' => 'Title', 'slot' => '<p>One</p>'], array $classes = [], array $options = []): string
    {
        $paragraphs = static fn (int $from, int $to): string => implode('', \array_map(static fn (int $i): string => "<p id=\"p$i\" class=\"".($classes["p$i"] ?? '')."\">Paragraph $i with <em>some</em> text and <a href=\"#p$i\">a link</a>.</p>", range($from, $to)));
        $slot = \in_array('plain', $options, true) ? '<div id="slot" class="'.($classes['slot'] ?? '').'">'.$parts['slot'].'</div><div id="spacer" class="'.($classes['spacer'] ?? 'spacer').'"></div>' : '<div id="slot" class="card">'.$parts['slot'].'</div>';
        $slot = \in_array('contents', $options, true) ? '<div style="display: contents">'.$slot.'</div>' : $slot;
        $before = \in_array('before', $options, true) ? 'article::before { content: "Before" }' : '';
        $first = \in_array('first', $options, true);
        // The slot last in the article, a paragraph after it
        [$last, $after] = \in_array('last', $options, true) ? [$slot, '<p id="after">After the article</p>'] : ['', ''];
        $slot = '' !== $last ? '' : $slot;
        $two = \in_array('two', $options, true) ? '<div id="slot2" class="card">'.($parts['slot2'] ?? '').'</div>' : '';
        [$open, $close] = match (true) {
            \in_array('scrolled', $options, true) => ['<div id="scrollbox" style="height: 20em; overflow: auto">', '</div>'],
            \in_array('hidden', $options, true) => ['<div style="height: 40em; overflow: hidden">', '</div>'],
            default => ['', ''],
        };
        $two .= \in_array('boxed', $options, true) ? '<div class="box"><p id="inner2">Inner <a href="#p2">two</a></p></div>' : '';
        $scroller = \in_array('scroller', $options, true) ? '<div id="scroller" style="height: 4em; overflow: auto">'.($parts['scroller'] ?? implode('', \array_map(static fn (int $i): string => "<p id=\"sc$i\">Scrolled $i</p>", range(1, 6)))).'</div>' : '';

        return '<!DOCTYPE html><html><head><style>'.$before
            .' .spacer { margin: 1em 0 } .card { border: 1px solid; padding: 0 1ch } p + p { color: #aaaaaa } .gone { display: none }'
            .' .far { margin: 3em 0 } .rel { position: relative; top: 1em } .abs { position: absolute; top: 0; left: 4ch }'
            .' .flt { float: left; width: 12ch } .wide { width: 200ch; overflow: hidden } .item { display: list-item; list-style: square inside }'
            .' .pull { margin-top: -3em } .pull1 { margin-top: -1em } .pull4 { margin-top: -4em } .pull9 { margin-top: -9em } .box { margin-top: 1em }'
            .' .neg { margin: -2em 0 0 } .neg1 { margin: -1em 0 0 } .neg-up { margin: -2em 0 1em }</style></head><body>'
            .'<h1 id="title">'.$parts['title'].'</h1>'.$open
            .'<article>'.($first ? $slot : '').$paragraphs(1, 2).($first ? '' : $slot).$paragraphs(3, 6).$scroller.$paragraphs(7, 10)
            .'<div class="box"><p id="inner" class="'.($classes['inner'] ?? '').'">Inner <a href="#p1">paragraph</a></p></div>'
            .$paragraphs(11, 20).$two.$paragraphs(21, self::PARAGRAPHS).$last.'</article>'.$after.$close.'</body></html>';
    }

    private static function bounds(RenderingResult $result, \Dom\Element $element): array
    {
        return \array_map(static fn ($rect): array => [$rect->x, $rect->y, $rect->width, $rect->height], $result->getBounds($element));
    }

    private static function assertFresh(HtmlView $view): void
    {
        [$lines, $actual] = self::frame($view);
        $fresh = new HtmlBuilder()->build(clone $view->getDocument());
        [$freshLines, $expected] = self::frame($fresh);
        self::assertSame(self::state($expected), self::state($actual));
        self::assertSame($expected->getDisplayList()->getOperations(), $actual->getDisplayList()->getOperations());
        self::assertSame($freshLines, $lines);
        self::assertSame(self::hitsAndLinks($expected, $freshLines), self::hitsAndLinks($actual, $lines));
    }

    private static function frame(HtmlView $view): array
    {
        $lines = $view->getRoot()->render(new RenderContext(self::COLUMNS, self::ROWS));

        return [$lines, $view->getSession()->render()];
    }

    private static function state(RenderingResult $result): array
    {
        $state = [];
        foreach ($result->getDocument()->querySelectorAll('*') as $element) {
            $bounds = \array_map(static fn ($rect): array => [$rect->x, $rect->y, $rect->width, $rect->height], $result->getBounds($element));
            $state[] = [$element->localName, $element->id, $result->getComputedStyle($element), $bounds];
        }

        return $state;
    }

    private static function hitsAndLinks(RenderingResult $result, array $lines): array
    {
        $indices = new \SplObjectStorage();
        foreach ($result->getDocument()->querySelectorAll('*') as $index => $element) {
            $indices[$element] = $index;
        }
        $hits = [];
        for ($row = 0; $row < self::ROWS; ++$row) {
            for ($column = 0; $column < self::COLUMNS; $column += 3) {
                $element = $result->getElementAt($column * self::CELL_WIDTH, $row * self::CELL_HEIGHT);
                $hits[] = null === $element ? null : $indices[$element];
            }
        }
        $buffer = new CellBuffer(self::COLUMNS, self::ROWS, true);
        $buffer->writeAnsiLines($lines);
        $links = [];
        foreach ($buffer->getCoveredCells() as $cell) {
            if ('' !== $cell['link']) {
                $links[] = [$cell['row'], $cell['column'], $cell['width'], $cell['link']];
            }
        }

        return [$hits, $links];
    }
}
