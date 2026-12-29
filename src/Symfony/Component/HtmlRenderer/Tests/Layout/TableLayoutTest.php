<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Layout\TableGeometry;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class TableLayoutTest extends TestCase
{
    public function testSpanningColumnsDistributeExcessLikeChrome()
    {
        // Auto columns grow in proportion to their preferred widths
        $widths = TableGeometry::columns([['column' => 0, 'span' => 1, 'width' => 10.0, 'minimum' => 5.0], ['column' => 1, 'span' => 1, 'width' => 30.0, 'minimum' => 5.0], ['column' => 0, 'span' => 2, 'width' => 60.5, 'minimum' => 10.0]], 2, 100.0, 0.5, false);
        $this->assertSame([15.0, 45.0], $widths);
        // Before fixed ones
        $widths = TableGeometry::columns([['column' => 0, 'span' => 1, 'width' => 10.0, 'minimum' => 5.0, 'fixed' => true], ['column' => 1, 'span' => 1, 'width' => 30.0, 'minimum' => 5.0], ['column' => 0, 'span' => 2, 'width' => 60.5, 'minimum' => 10.0]], 2, 100.0, 0.5, false);
        $this->assertSame([10.0, 50.0], $widths);
        // Which a spanning preferred width does not grow
        $widths = TableGeometry::columns([['column' => 0, 'span' => 1, 'width' => 10.0, 'minimum' => 5.0, 'fixed' => true], ['column' => 1, 'span' => 1, 'width' => 30.0, 'minimum' => 5.0, 'fixed' => true], ['column' => 0, 'span' => 2, 'width' => 60.5, 'minimum' => 10.0]], 2, 100.0, 0.5, false);
        $this->assertSame([10.0, 30.0], $widths);
    }

    public function testShrinkingColumnsKeepFixedOnesBeforeAutoOnesReachTheirMinimums()
    {
        $widths = TableGeometry::columns([['column' => 0, 'span' => 1, 'width' => 30.0, 'minimum' => 10.0, 'fixed' => true], ['column' => 1, 'span' => 1, 'width' => 20.0, 'minimum' => 10.0]], 2, 35.0, 0.0, false);
        $this->assertSame([25.0, 10.0], $widths);
    }

    public function testColumnsShrinkInProportionToSlackAboveContentFloors()
    {
        $widths = TableGeometry::columns([['column' => 0, 'span' => 1, 'width' => 30.0, 'minimum' => 10.0], ['column' => 1, 'span' => 1, 'width' => 20.0, 'minimum' => 10.0]], 2, 35.0, 0.0, false);
        $this->assertSame([20.0, 15.0], $widths);
    }

    public function testSpanningRowsAddDeficitToLastRow()
    {
        $this->assertSame([10.25, 19.75], TableGeometry::rows([['row' => 0, 'span' => 1, 'height' => 10.25], ['row' => 1, 'span' => 1, 'height' => 5.0], ['row' => 0, 'span' => 2, 'height' => 30.5]], 2, 0.5));
    }

    public function testOverlappingRowSpansKeepStableMeasurementOrderAndFractionalGaps()
    {
        $spans = [10 => ['row' => 0, 'span' => 3, 'height' => 30.0], 20 => ['row' => 1, 'span' => 2, 'height' => 18.0], 30 => ['row' => 1, 'span' => 2, 'height' => 20.0]];
        $ordered = TableGeometry::orderRowSpans($spans);
        $this->assertSame([20, 30, 10], array_keys($ordered));
        $this->assertSame([10.5, 4.25, 15.25], TableGeometry::extendRows([10.5, 4.25, 3.75], $ordered, 0.5));
    }

    public function testOccupiedRowMinimumDoesNotPrematurelyRaiseEmptyRows()
    {
        $span = [['row' => 0, 'span' => 2, 'height' => 1.5]];
        $this->assertSame([0.0, 0.0], TableGeometry::extendRows([0.0, 0.0], $span, 0.0, 1.0));
        $this->assertSame([0.0, 1.5], TableGeometry::extendRows([0.0, 0.0], $span));
        $span[0]['height'] = 3.5;
        $this->assertSame([0.0, 2.5], TableGeometry::extendRows([0.0, 0.0], $span, 0.0, 1.0));
        $this->assertSame([0.0, 3.5], TableGeometry::extendRows([0.0, 0.0], $span));
    }

    public function testTableCellsShareColumnsAcrossRowsAndHonorRowSpans()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><table><tbody><tr><td rowspan="2">A</td><td>B</td></tr><tr><td>C</td></tr></tbody></table>');
        $cells = iterator_to_array($document->querySelectorAll('td'));
        $rows = iterator_to_array($document->querySelectorAll('tr'));
        $box = new Box(
            $document->querySelector('table'),
            'table',
            ['font-size' => '10px', 'line-height' => '12px', 'border-spacing' => '0.5px'],
            [new Box(
                $document->querySelector('tbody'),
                'table-row-group',
                [],
                [
                    new Box(
                        $rows[0],
                        'table-row',
                        [],
                        [
                            new Box($cells[0], 'table-cell', ['height' => '30.5px'], [], 'A'),
                            new Box($cells[1], 'table-cell', [], [], 'B'),
                        ],
                    ),
                    new Box($rows[1], 'table-row', [], [new Box($cells[2], 'table-cell', [], [], 'C')]),
                ],
            )],
        );
        $layout = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 100.0, 80.0);
        $first = $layout->children[0]->children[0];
        $second = $layout->children[0]->children[1];
        $this->assertSame(6.0, $first->children[1]->bounds->x);
        $this->assertSame(6.0, $second->children[0]->bounds->x);
        $this->assertSame(30.5, $first->children[0]->bounds->height);
        $this->assertSame(31.5, $layout->bounds->height);
        $this->assertSame(11.5, $layout->bounds->width);
    }

    public function testNativeDomColspanSharesTrackGeometry()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><table style="border-spacing:.5px"><tr><td colspan="2" id="wide">ABCD</td></tr><tr><td>A</td><td id="right">B</td></tr></table>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(100, 100, null, null, null, null, [], ''));
        $this->assertSame(32.0, $result->getBounds($document->querySelector('#wide'))[0]->width);
        $this->assertSame(16.75, $result->getBounds($document->querySelector('#right'))[0]->x);
    }

    public function testNativeDomRowspanStopsAtGroupBoundary()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><table><tbody><tr><td rowspan="0" style="height:40px">A</td><td>B</td></tr><tr><td>C</td></tr></tbody><tbody><tr><td id="next">D</td></tr></tbody></table>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(100, 100, null, null, null, null, [], ''));
        $next = $result->getBounds($document->querySelector('#next'))[0];
        $this->assertSame(0.0, $next->x);
        $this->assertSame(40.0, $next->y);
    }

    public function testFirstHeaderAndFooterGroupsFollowTablePaintOrder()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><table><tfoot><tr><td id="foot">F</td></tr></tfoot><tbody><tr><td id="body">B</td></tr></tbody><thead><tr><td id="head">H</td></tr></thead></table>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(100, 100, null, null, null, null, [], ''));
        $this->assertSame(0.0, $result->getBounds($document->querySelector('#head'))[0]->y);
        $this->assertSame(19.203125, $result->getBounds($document->querySelector('#body'))[0]->y);
        $this->assertSame(38.40625, $result->getBounds($document->querySelector('#foot'))[0]->y);
    }

    public function testACellIsAsWideAsItsLongestLineOrBlock()
    {
        // Chrome: "1<br>2<br>3" one character wide, like a block of its own; blocks one above the other, as wide as the widest
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><table style="border-spacing:0"><tr><td id="lines" style="padding:0">1<br>2<br>3</td></tr><tr><td id="blocks" style="padding:0"><p style="margin:0">aa</p><p style="margin:0">bbb</p></td></tr></table>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(100, 100, null, null, null, null, [], ''));
        $this->assertSame(24.0, $result->getBounds($document->querySelector('#lines'))[0]->width);
        $this->assertSame(24.0, $result->getBounds($document->querySelector('table'))[0]->width);
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><table style="border-spacing:0"><tr><td id="lines" style="padding:0">1<br>2<br>3</td></tr></table>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(100, 100, null, null, null, null, [], ''));
        $this->assertSame(8.0, $result->getBounds($document->querySelector('#lines'))[0]->width);
    }

    public function testAnEmptyCellOfASeparateTableHiddenByEmptyCellsKeepsItsRoomAndDrawsNothing()
    {
        // Chrome: the empty cell keeps its room (6.01 cells between "one" and "three") with neither border nor background
        $html = '<!DOCTYPE html><table style="empty-cells:hide;border-spacing:0"><tr><td id="empty" style="width:10px;border:1px solid #ff0000;background:#00ff00"> </td><td id="full" style="border:1px solid #ff0000;background:#00ff00">x</td></tr></table>';
        $document = \Dom\HTMLDocument::createFromString($html);
        $result = (new HtmlRenderer())->render($document, new RenderingContext(100, 100, null, null, null, null, [], ''));
        $empty = $result->getBounds($document->querySelector('#empty'))[0];
        $full = $result->getBounds($document->querySelector('#full'))[0];
        $this->assertSame(12.0, $empty->width);
        $this->assertSame(12.0, $full->x);
        $painted = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => \in_array($operation['type'], ['rectangle', 'border'], true)));
        $this->assertSame([[12.0, 'rectangle'], [12.0, 'border']], \array_map(static fn (array $operation): array => [$operation['x'], $operation['type']], $painted));

        $document = \Dom\HTMLDocument::createFromString(str_replace('border-spacing:0', 'border-spacing:0;border-collapse:collapse', $html));
        $result = (new HtmlRenderer())->render($document, new RenderingContext(100, 100, null, null, null, null, [], ''));
        $this->assertCount(2, array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'rectangle' === $operation['type'] && '#00ff00' === $operation['color']), 'Collapsed: drawn.');
    }

    public function testACellHasTheBackgroundOfTheColumnItStartsIn()
    {
        // Chrome paints under all of a spanning cell the background of its first column and of its group
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><table style="border-spacing:0"><colgroup style="background:#00ff00"><col style="background:#ff0000"><col></colgroup><col style="background:#0000ff"><tr><td id="a">aaaa</td><td id="b">bb</td><td id="c">cccc</td></tr><tr><td id="s" colspan="3">spanning</td></tr><tr><td id="x">x</td><td id="t" colspan="2">yy</td></tr></table>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], ''));
        $rectangles = \array_map(static fn (array $operation): array => [$operation['x'], $operation['y'], $operation['width'], $operation['color']], array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'rectangle' === $operation['type'])));
        $box = static function (string $id) use ($result, $document): array {
            $bounds = $result->getBounds($document->querySelector('#'.$id))[0];

            return [$bounds->x, $bounds->y, $bounds->width];
        };
        $this->assertSame([[...$box('a'), '#00ff00'], [...$box('a'), '#ff0000'], [...$box('b'), '#00ff00'], [...$box('c'), '#0000ff'], [...$box('s'), '#00ff00'], [...$box('s'), '#ff0000'], [...$box('x'), '#00ff00'], [...$box('x'), '#ff0000'], [...$box('t'), '#00ff00']], $rectangles);
    }

    public function testThePartsOfATableOutOfOneMakeAnAnonymousTable()
    {
        // Chrome: rows in a block are laid out as a table of their own, "Debian_Free" beside "Types and"
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><table style="display:block;border-spacing:0"><tr><th id="th" style="padding:0;white-space:nowrap">Types and<br>standards</th><td id="td" style="padding:0">Debian_Free</td></tr></table>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(80, 100, null, null, null, null, [], ''));
        $th = $result->getBounds($document->querySelector('#th'))[0];
        $td = $result->getBounds($document->querySelector('#td'))[0];
        $this->assertSame([0.0, 72.0], [$th->x, $th->width]);
        $this->assertSame([72.0, 88.0, $th->y], [$td->x, $td->width, $td->y]);
    }
}
