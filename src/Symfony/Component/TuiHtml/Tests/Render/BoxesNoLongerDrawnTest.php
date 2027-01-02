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
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ParentInterface;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;

final class BoxesNoLongerDrawnTest extends TestCase
{
    private const COLUMNS = 40;
    private const ROWS = 16;

    public static function provideChanges(): iterable
    {
        $class = static fn (string $id, string $class): \Closure => static function (HtmlView $view) use ($id, $class): void {
            $element = $view->getById($id);
            $element->setAttribute('class', trim($element->getAttribute('class').' '.$class));
        };
        $three = '<p id="a">One</p><p id="b">Two</p><p id="c">Three</p>';

        yield 'a block becoming a flex row' => ['.x { display: flex }', '<div id="w">'.$three.'</div><p>After</p>', $class('w', 'x')];
        yield 'a block becoming a grid' => ['.x { display: grid; grid-template-columns: 1fr 1fr }', '<div id="w">'.$three.'</div><p>After</p>', $class('w', 'x')];
        yield 'a block becoming a table' => ['.x { display: table } .x > p { display: table-cell }', '<div id="w">'.$three.'</div><p>After</p>', $class('w', 'x')];
        yield 'a block becoming inline' => ['.x, .x > p { display: inline }', '<div id="w">'.$three.'</div><p>After</p>', $class('w', 'x')];
        yield 'a table row collapsed' => ['.x { visibility: collapse }', '<table><tr id="r"><td>One</td><td><button>B</button></td></tr><tr><td>Two</td><td>2</td></tr></table><p>After</p>', $class('r', 'x')];
        yield 'content-visibility: hidden' => ['.x { content-visibility: hidden }', '<div id="w">'.$three.'</div><p>After</p>', $class('w', 'x')];
        yield 'a disclosure closing' => ['', '<details open id="d"><summary>More</summary><p>Inside <button>B</button></p></details><p>After</p>', static function (HtmlView $view): void {
            $details = $view->getById('d');
            $details->removeAttribute('open');
        }];
        yield 'overflow: clip of no height' => ['.x { overflow: clip; height: 0 }', '<div id="w">'.$three.'</div><p>After</p>', $class('w', 'x')];
        yield 'an item losing its marker' => ['.x { display: block }', '<ul><li id="i">One <button>B</button></li><li>Two</li></ul><p>After</p>', $class('i', 'x')];
        yield 'an absolute box moved off the screen' => ['#w { position: absolute; top: 2em; left: 0 } #w.x { top: -100em }', '<div id="w"><button>B</button> Moved</div><p>After</p>', $class('w', 'x')];
        yield 'a fixed box moved off the screen' => ['#w { position: fixed; top: 2em; left: 0 } #w.x { left: 200ch }', '<div id="w"><button>B</button> Moved</div><p>After</p>', $class('w', 'x')];
        yield 'columns shrinking' => ['#w { columns: 3 } #w.x { columns: 1 }', '<div id="w">'.str_repeat('<p>Text <button>B</button></p>', 6).'</div><p>After</p>', $class('w', 'x')];
        yield 'scrolled out of a scroll box' => ['#w { overflow: auto; height: 3em }', '<div id="w">'.str_repeat('<p>Line <button>B</button></p>', 8).'</div><p>After</p>', static function (HtmlView $view): void {
            $box = $view->getById('w');
            $view->getSession()->scroll($box, 0, 4 * 16);
        }];
        yield 'a popover hidden' => ['', '<p>Top</p><div id="p" popover><button>B</button> Pop</div><p>After</p>', static function (HtmlView $view): void {
            $view->getSession()->hidePopover($view->getById('p'));
        }, static function (HtmlView $view): void {
            $view->getSession()->showPopover($view->getById('p'));
        }];
        yield 'a dialog closed' => ['', '<p>Top</p><dialog id="g"><button>B</button> Dialog</dialog><p>After</p>', static function (HtmlView $view): void {
            $view->getSession()->close($view->getById('g'));
        }, static function (HtmlView $view): void {
            $view->getSession()->showModal($view->getById('g'));
        }];

        // A box drawing nothing from now on, in each kind of layout around it
        $box = '<div id="w"><p>One <button>B</button></p><p>Two</p></div>';
        $layouts = [
            'a flex row' => ['#c { display: flex }', '<div id="c">'.$box.'<p>Side</p></div>'],
            'a flex column' => ['#c { display: flex; flex-direction: column }', '<div id="c">'.$box.'<p>Below</p></div>'],
            'a grid' => ['#c { display: grid; grid-template-columns: 1fr 1fr }', '<div id="c">'.$box.'<p>Side</p><p>Below</p></div>'],
            'a table cell' => ['', '<table><tr><td>'.$box.'</td><td>Side</td></tr><tr><td>Below</td><td>2</td></tr></table>'],
            'an inline-block' => ['#w { display: inline-block }', '<div id="c">Before '.$box.' after</div>'],
            'a float' => ['#w { float: left; width: 12ch }', '<div id="c">'.$box.'<p>Beside the float, some text that wraps around it.</p></div>'],
            'a multi-column box' => ['#c { columns: 2 }', '<div id="c">'.$box.'<p>Three</p><p>Four</p><p>Five</p></div>'],
            'an absolute box' => ['#w { position: absolute; top: 3em; left: 2ch }', '<div id="c"><p>Under</p><p>Under</p></div>'.$box],
            'a cell spanning rows' => ['', '<table><tr><td rowspan="2">'.$box.'</td><td>Side</td></tr><tr><td>2</td></tr><tr><td>Below</td><td>3</td></tr></table>'],
            'a subgrid item' => ['#c { display: grid; grid-template-columns: 1fr 1fr } #s { display: grid; grid-column: 1 / 3; grid-template-columns: subgrid }', '<div id="c"><div id="s">'.$box.'<p>Side</p></div><p>Below</p></div>'],
        ];
        $changes = [
            'content-visibility: hidden' => '#w.x { content-visibility: hidden }',
            'overflow: clip of no height' => '#w.x { overflow: clip; height: 0 }',
            'display: none' => '#w.x { display: none }',
        ];
        // A wide block shown, the box around it now scrolled sideways, as the block around them is laid out again from a
        // paragraph that grew, those after it moved down later
        $paragraphs = implode('', \array_map(static fn (int $i): string => "<p id=\"p$i\">Para $i <a href=\"#p$i\">link</a></p>", range(0, 24)));
        yield 'a wide block shown in a box scrolled sideways' => ['.x { display: none } .big { padding-top: 2em }', '<div style="overflow-x: auto; width: 30ch"><div><pre id="wide" class="x">'.str_repeat('W', 60).'</pre>'.$paragraphs.'</div></div><p>After</p>', static function (HtmlView $view): void {
            $element = $view->getById('p2');
            $element->setAttribute('class', trim($element->getAttribute('class').' big'));
            $view->getById('wide')->removeAttribute('class');
        }, null, true, static function (HtmlView $view): void {
            $element = $view->getById('p1');
            $element->setAttribute('class', trim($element->getAttribute('class').' big'));
        }];
        // A box scrolled out of a scroll container, what it holds overflowing it still shown, then not drawn at all: what it
        // holds forgotten too, the box not taken for one forgotten already
        $lines = implode('', \array_map(static fn (int $i): string => "<p>Line $i <button>B</button></p>", range(1, 10)));
        foreach (['its parent of content-visibility: hidden' => ['pp', '.x { content-visibility: hidden }'], 'drawing nothing' => ['w', '.x { height: 0; overflow: clip }']] as $name => [$id, $rule]) {
            yield "a box scrolled out, what overflows it shown, then $name" => ['#s { overflow: auto; height: 5em } #w { height: 1em } '.$rule, '<div id="s"><div id="pp"><div id="w">'.$lines.'</div></div>'.$lines.'</div><p>After</p>', $class($id, 'x'), static function (HtmlView $view): void {
                $view->getSession()->scroll($view->getById('s'), 0, 3 * 16);
            }];
        }
        // A box scrolled both ways, overflowing it at its last layout, one child exactly as wide as it beside a wider one:
        // laid out again, what is measured at the width without the scrollbar not placed
        $more = implode('', \array_map(static fn (int $i): string => "<p id=\"m$i\">Line $i</p>", range(1, 8)));
        yield 'a box scrolled both ways laid out again' => ['#s { overflow: auto; height: 4em; width: 20ch } .x { color: red }', '<div id="s"><pre>'.str_repeat('W', 40).'</pre><p id="exact">'.str_repeat('E', 20).'</p>'.$more.'</div><p>After</p>', $class('m3', 'x'), null, false, static function (HtmlView $view): void {
            $element = $view->getById('m2');
            $element->setAttribute('class', trim($element->getAttribute('class').' x'));
        }];
        // A box of display: contents in one not drawing its content, drawn, then not again: what it holds forgotten each time
        yield 'a box of display: contents hidden, shown, hidden' => ['#w { display: contents } #pp { border: 1px solid } .x { content-visibility: hidden }', '<p>Top</p><div id="pp" class="x"><div id="w"><button>One</button><button>Two</button></div></div><p>After</p>', $class('pp', 'x'), static function (HtmlView $view): void {
        }, true, static function (HtmlView $view): void {
            $view->getById('pp')->removeAttribute('class');
        }];
        // For reference: inert, drawn as before, takes no pointer
        yield 'inert' => ['.x { interactivity: inert }', '<p>Top</p>'.$box.'<p>After</p>', $class('w', 'x'), null, false];
        foreach ($layouts as $layout => [$css, $body]) {
            foreach ($changes as $change => $rule) {
                yield "$change in $layout" => [$css.' '.$rule, $body.'<p>After</p>', $class('w', 'x')];
            }
        }
    }

    #[DataProvider('provideChanges')]
    public function testNativeGeometryPaintAndPointerMatchAnIndependentlyBuiltPage(string $css, string $body, \Closure $change, ?\Closure $before = null, bool $moves = true, ?\Closure $first = null)
    {
        $html = '<style>'.$css.'</style>'.$body;
        $view = new HtmlBuilder()->build($html);
        $before?->__invoke($view);
        self::frame($view);
        if (null !== $first) {
            $first($view);
            self::frame($view);
        }
        [, $drawn] = self::frame($view);
        $change($view);
        [$lines, $actual] = self::frame($view);
        if ($moves) {
            $this->assertNotSame([self::geometry($drawn), $drawn->getDisplayList()->getOperations()], [self::geometry($actual), $actual->getDisplayList()->getOperations()]);
        }
        $fresh = new HtmlBuilder()->build($html);
        $before?->__invoke($fresh);
        $first?->__invoke($fresh);
        $change($fresh);
        [$expectedLines, $expected] = self::frame($fresh);
        $this->assertSame(self::geometry($expected), self::geometry($actual));
        $this->assertSame($expected->getDisplayList()->getOperations(), $actual->getDisplayList()->getOperations());
        $this->assertSame($expectedLines, $lines);
        $found = $wanted = [];
        for ($row = 0; $row < self::ROWS; ++$row) {
            for ($col = 0; $col < self::COLUMNS; ++$col) {
                $found[] = self::path($actual->getElementAt(($col + .5) * 8, ($row + .5) * 16));
                $wanted[] = self::path($expected->getElementAt(($col + .5) * 8, ($row + .5) * 16));
            }
        }
        $this->assertSame($wanted, $found);
    }

    public function testClosedHtmlMenuDoesNotRegisterNativeWidgetDescendants()
    {
        $links = implode('', \array_map(static fn (int $i): string => "<li><a href=\"#l$i\">Link $i</a></li>", range(1, 200)));
        $tui = new Tui(null, new VirtualTerminal(self::COLUMNS, self::ROWS));
        $view = new HtmlBuilder()->build('<style>#menu { overflow: clip; height: 0 }</style><p id="p">One</p><div id="menu"><ul id="links">'.$links.'</ul></div><p>After</p>')->mount($tui);
        $tui->start();
        $root = $view->getRoot();
        $this->assertNotInstanceOf(ParentInterface::class, $root);
        $this->assertSame([$root], array_values($root->getParent()->all()));
        $this->assertSame([$root], $tui->getFocusManager()->getCycle());
        $this->assertSame(200, $view->getById('links')->getElementsByTagName('li')->length);
        [$before] = self::frame($view);
        $this->assertStringNotContainsString('Link ', implode('', \array_map(AnsiUtils::stripAnsiCodes(...), $before)));

        $view->getById('p')->setAttribute('class', 'x');
        $view->getSession()->invalidate();
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([$root], array_values($root->getParent()->all()));
        $this->assertSame([$root], $tui->getFocusManager()->getCycle());
        $this->assertNotNull($tui->getWidgetRect($root));
        [$after] = self::frame($view);
        $this->assertSame($before, $after);
    }

    private static function frame(HtmlView $view): array
    {
        $lines = $view->getRoot()->render(new RenderContext(self::COLUMNS, self::ROWS));

        return [$lines, $view->getSession()->render()];
    }

    private static function geometry(RenderingResult $result): array
    {
        $geometry = [];
        foreach ($result->getDocument()->querySelectorAll('*') as $element) {
            $geometry[self::path($element)] = \array_map(static fn ($rect): array => [$rect->x, $rect->y, $rect->width, $rect->height], $result->getBounds($element));
        }

        return $geometry;
    }

    private static function path(?\Dom\Element $element): string
    {
        $path = [];
        for (; null !== $element; $element = $element->parentElement) {
            $index = 0;
            for ($sibling = $element->previousElementSibling; null !== $sibling; $sibling = $sibling->previousElementSibling) {
                ++$index;
            }
            $path[] = $element->localName.':'.$index;
        }

        return implode('/', array_reverse($path));
    }
}
