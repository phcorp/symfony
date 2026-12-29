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

final class FlexFactorsDocumentTest extends TestCase
{
    public function testFactorsShareTheFreeColumns()
    {
        $this->assertSame([13, 27], $this->widths('#a { flex: 1 } #b { flex: 2 }'));
        $this->assertSame([10, 30], $this->widths('#a { flex: 0.5 } #b { flex: 1.5 }'), 'Fractions weigh like whole numbers.');
    }

    public function testAGrowingItemOfABasisOfAutoStartsFromItsContent()
    {
        // Like the buttons of a group of Bootstrap, flex: 1 1 auto: the 30 free columns shared over their 4 and 6
        foreach (['flex-grow: 1', 'flex: 1 1 auto', 'flex: auto', 'flex: 1; flex-basis: auto'] as $css) {
            $this->assertSame([19, 21], $this->widths('.row > * { '.$css.' }', 'Left', 'Middle'), $css);
        }
        $this->assertSame([20, 20], $this->widths('.row > * { flex: 1 }', 'Left', 'Middle'), 'flex: 1 is a basis of 0.');
    }

    public function testAWrapperIsAsWideAsTheWidthSetInIt()
    {
        // Like the empty dark mode switch of VitePress, width: 40px in a flex wrapper: the wrapper as wide, not as its content
        $this->assertSame([5, 1], $this->widths('#a { display: flex; flex: none } #a span { display: block; width: 5ch; flex-shrink: 0 } #b { flex: none }', '<span></span>'));
    }

    public function testAWrapperCountsTheMarginsAroundTheWidthSetInIt()
    {
        $this->assertSame([9, 1], $this->widths('#a { display: flex; flex: none } #a span { display: block; width: 5ch; margin: 0 2ch; flex-shrink: 0 } #b { flex: none }', '<span></span>'));
        $this->assertSame([9, 1], $this->widths('#a { width: fit-content; flex: none } #a span { display: block; width: 5ch; margin: 0 2ch } #b { flex: none }', '<span></span>'), 'A block in it.');
    }

    public function testAFlexBasisIsTheSizeInTheLineOverTheWidth()
    {
        // Like the grid of Bootstrap: every item of a row 100% wide, its columns flex: 1 0 0%, sharing a line
        $tui = new Tui(null, new VirtualTerminal(40, 5));
        $view = self::builder()->build('<style>.row { display: flex; flex-wrap: wrap } .row > * { flex-shrink: 0; width: 100%; max-width: 100% } .col { flex: 1 0 0% }</style><div class="row"><div class="col" id="a">a</div><div class="col" id="b">b</div></div>')->mount($tui);
        $tui->start();
        $tui->processRender();
        $this->assertSame([0, 0], [self::bounds($view, 'a')[0], self::bounds($view, 'b')[0]], 'On one line, not one each.');
        $this->assertSame([20, 20], [self::bounds($view, 'a')[2], self::bounds($view, 'b')[2]]);
        $tui->stop();
    }

    public function testAWrappingRowBreaksItsLinesAtTheSizesOfItsItems()
    {
        // Like CSS, each item takes in a line its size within its min-width and max-width, its margins around it
        $this->assertSame([0, 0, 0], $this->rows('.row > * { max-width: 50% }'), 'As wide as their content, up to half of the row.');
        $this->assertSame([0, 0, 1], $this->rows('.row > * { width: 6ch; margin: 0 2ch }'));
        $this->assertSame([0, 0, 0], $this->rows('.row > * { flex-basis: 30ch; max-width: 6ch }'));
        $this->assertSame([0, 0, 1], $this->rows('.row > * { width: 30%; min-width: 10ch }'));
    }

    public function testAPercentageMaxWidthBoundsTheContent()
    {
        // Like the bubbles of a chat: as wide as their message, up to that share of the row
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view = self::builder()->build('<style>.row { display: flex } .bubble { max-width: 50% }</style><div class="row"><div class="bubble" id="a">short</div></div><div class="row"><div class="bubble" id="b">a much longer message that needs to wrap</div></div><div class="row"><div style="width: 50%" id="c">short</div></div>')->mount($tui);
        $tui->start();
        $tui->processRender();
        $this->assertSame([5, 20], [self::bounds($view, 'a')[2], self::bounds($view, 'c')[2]], 'A max-width bounds the content; a width is the share.');
        $this->assertLessThanOrEqual(20, self::bounds($view, 'b')[2], 'A longer message wraps within the bound.');
        $this->assertGreaterThan(10, self::bounds($view, 'b')[2]);
        $tui->stop();
    }

    public function testAContentBoxItemIsAsWideAsABlock()
    {
        // Like CSS: content-box adds the padding and the border to the width, and to the flex basis
        $box = '#a { box-sizing: content-box; padding: 0 1ch; border: 1px solid; %s }';
        $this->assertSame(12, $this->widths(\sprintf($box, 'width: 8ch'))[0]);
        $this->assertSame(12, $this->widths(\sprintf($box, 'flex: 0 0 8ch'))[0]);
        $this->assertSame(10, $this->widths(\sprintf(str_replace('content-box', 'border-box', $box), 'width: 10ch'))[0], 'Not border-box.');
    }

    public function testTheChildrenOfAnElementDisplayedAsContentsAreItems()
    {
        // Like CSS, whatever the element: a <span> as a <div>
        foreach (['span', 'div'] as $tag) {
            $this->assertSame(['a  c  d  z'], $this->lines('', '<div style="display: flex; gap: 2"><b>a</b><'.$tag.' style="display: contents"><b>c</b><b>d</b></'.$tag.'><b>z</b></div>'), $tag);
        }
    }

    public function testAPercentageMinWidthIsAShareOfTheRow()
    {
        // Like CSS, and like a block: 40% of the 40 columns of the row, not of the width the item would take
        $this->assertSame(16, $this->widths('#a { width: 2ch; min-width: 40% } #b { flex: none }')[0]);
        $this->assertSame(16, $this->widths('#a { flex: 0 0 2ch; min-width: 40% }')[0]);
    }

    public function testAReverseDirectionStartsAtItsEnd()
    {
        // Like CSS, flex-start and the default are on the right of row-reverse, flex-end on its left; start and end are
        // those of the writing, center the same
        $this->assertSame([18, 16], $this->columns('.row { flex-direction: row-reverse }'));
        $this->assertSame([18, 16], $this->columns('.row { flex-direction: row-reverse; justify-content: flex-start }'));
        $this->assertSame([2, 0], $this->columns('.row { flex-direction: row-reverse; justify-content: flex-end }'));
        $this->assertSame([2, 0], $this->columns('.row { flex-flow: row-reverse wrap; justify-content: start }'));
        $this->assertSame([18, 16], $this->columns('.row { flex-direction: row-reverse; justify-content: end }'));
        $this->assertSame([10, 8], $this->columns('.row { flex-direction: row-reverse; justify-content: center }'));
        $this->assertSame([0, 2], $this->columns('.row { justify-content: flex-start }'));
    }

    public function testAMinWidthOfZeroRemovesTheAutomaticMinimum()
    {
        // Like the min-w-0 of Tailwind: the item takes its share, its word broken; auto keeps the word whole
        foreach (['0', '0px'] as $zero) {
            $this->assertSame([20, 20], $this->widths('.row > * { flex: 1 } #a { min-width: '.$zero.' }', str_repeat('a', 22), 'b'), $zero);
        }
        $this->assertSame([22, 18], $this->widths('.row > * { flex: 1 } #a { min-width: auto }', str_repeat('a', 22), 'b'));
    }

    public function testABoxOfAMaxWidthIsItsContentUpToIt()
    {
        // Like the shrink-to-fit width of CSS: all of the max-width when its content is wider, not the lines wrapped in it
        $text = 'one two three four';
        $this->assertSame([10, 1], $this->widths('#a { max-width: 10ch; border: 1px solid; flex: none } #b { flex: none }', $text), 'A flex item.');
        $this->assertSame([10, 1], $this->widths('#a { display: flex; flex: none } #a > span { display: inline-block; max-width: 10ch; border: 1px solid } #b { flex: none }', '<span>'.$text.'</span>'), 'An inline-block.');
        $this->assertSame([7, 1], $this->widths('#a { max-width: 10ch; flex: none } #b { flex: none }', 'one two'), 'Its content when narrower.');
        // A growing item of a set basis and a width: its width
        $this->assertSame([12, 1], $this->widths('#a { display: flex; flex: none } #a > span { display: block; flex: 1 0 4ch; width: 12ch } #b { flex: none }', '<span>aa</span>'));
    }

    public function testAnEmptyItemTakesNoColumn()
    {
        // Like the empty clearer of Sphinx beside its document: none of the row, like CSS
        $this->assertSame([0, 40], $this->widths('#a { clear: both } #b { flex: 1 }', ''));
        $this->assertSame([2, 38], $this->widths('#a { padding: 0 1ch } #b { flex: 1 }', ''), 'Its padding.');
    }

    public function testAFlexColumnOfASetHeightPlacesItsItemsAsJustifyContentSays()
    {
        $rows = static function (string $css): array {
            $tui = new Tui(null, new VirtualTerminal(20, 10));
            $view = self::builder()->build('<style>.column { display: flex; flex-direction: column; height: 6em } '.$css.'</style><div class="column"><div id="a">a</div><div id="b">b</div></div>')->mount($tui);
            $tui->start();
            $tui->processRender();
            $rows = [self::bounds($view, 'a')[0], self::bounds($view, 'b')[0]];
            $tui->stop();

            return $rows;
        };
        $this->assertSame([4, 5], $rows('.column { justify-content: flex-end }'));
        $this->assertSame([2, 3], $rows('.column { justify-content: center }'));
        $this->assertSame([1, 4], $rows('.column { justify-content: space-around }'));
        $this->assertSame([5, 4], $rows('.column { flex-direction: column-reverse }'), 'From the bottom.');
        $this->assertSame([1, 0], $rows('.column { flex-direction: column-reverse; justify-content: flex-end }'));
        $this->assertSame([0, 1], $rows('.column { height: auto; justify-content: center }'), 'No free rows.');
    }

    private function lines(string $css, ?string $html = null): array
    {
        $terminal = new VirtualTerminal(28, 5);
        $tui = new Tui(null, $terminal);
        self::builder()->build('<style>.row { display: flex } #b { flex: none } '.$css.'</style>'.($html ?? '<div class="row"><div id="a">resume.pdf</div><div id="b">Download</div></div>'))->mount($tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer(28, 5);
        $buffer->write($terminal->consumeOutput());
        $tui->stop();

        return array_values(array_filter(\array_map(rtrim(...), explode("\n", $buffer->getScreen())), static fn (string $line) => '' !== $line));
    }

    private function columns(string $css): array
    {
        $tui = new Tui(null, new VirtualTerminal(20, 5));
        $view = self::builder()->build('<style>.row { display: flex } '.$css.'</style><div class="row"><div id="a">aa</div><div id="b">bb</div></div>')->mount($tui);
        $tui->start();
        $tui->processRender();
        $columns = [self::bounds($view, 'a')[1], self::bounds($view, 'b')[1]];
        $tui->stop();

        return $columns;
    }

    private function rows(string $css): array
    {
        $tui = new Tui(null, new VirtualTerminal(20, 5));
        $view = self::builder()->build('<style>.row { display: flex; flex-wrap: wrap } '.$css.'</style><div class="row"><div id="a">aa</div><div id="b">bb</div><div id="c">cc</div></div>')->mount($tui);
        $tui->start();
        $tui->processRender();
        $rows = \array_map(static fn (string $id) => self::bounds($view, $id)[0], ['a', 'b', 'c']);
        $tui->stop();

        return $rows;
    }

    private function widths(string $css, string $a = 'a', string $b = 'b'): array
    {
        $tui = new Tui(null, new VirtualTerminal(40, 5));
        $view = self::builder()->build('<style>.row { display: flex } '.$css.'</style><div class="row"><div id="a">'.$a.'</div><div id="b">'.$b.'</div></div>')->mount($tui);
        $tui->start();
        $tui->processRender();
        $widths = [self::bounds($view, 'a')[2], self::bounds($view, 'b')[2]];
        $tui->stop();

        return $widths;
    }

    private static function bounds(HtmlView $view, string $id): ?array
    {
        $bounds = $view->getSession()->render()->getBounds($view->getById($id));
        if (!$bounds) {
            return null;
        }
        $rect = $bounds[0];

        return [(int) floor($rect->y / 16), (int) floor($rect->x / 8), (int) ceil($rect->width / 8), (int) ceil($rect->height / 16)];
    }

    private static function builder(bool $defaultStyles = true): HtmlBuilder
    {
        if ($defaultStyles) {
            return new HtmlBuilder();
        }
        $metrics = new TerminalTextMeasurer();

        return new HtmlBuilder(new RenderingContext(640, 384, $metrics, null, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, 16), [], '* { box-sizing: border-box }'.file_get_contents(__DIR__.'/../../Html/Resources/ua.css')));
    }
}
