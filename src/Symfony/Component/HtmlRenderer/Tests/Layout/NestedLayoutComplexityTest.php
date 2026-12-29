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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\ElementDefaults;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\RunContextTextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Font\TextRunMeasurerInterface;
use Symfony\Component\HtmlRenderer\Html\BoxBuilder;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Hyphenation\HeiglHyphenator;
use Symfony\Component\HtmlRenderer\Layout\ContainerMetrics;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

/**
 * Formatting contexts that lay a box out more than once must not do so once more per level of nesting: 32 levels of
 * each finish.
 */
final class NestedLayoutComplexityTest extends TestCase
{
    #[DataProvider('columns')]
    public function testNestedColumnsAreLaidOutOncePerLevel(string $item, float $height)
    {
        $result = $this->render(static fn (int $i): array => ['<div style="display:flex;flex-direction:column;'.$item.'">x<div>y</div>', '</div>'], userAgentStylesheet: '');

        $this->assertSame([0.0, 32 * 32.0, 400.0, 16.0], $this->bounds($result, '#leaf'));
        $this->assertSame($height, $this->bounds($result, 'body > div')[3]);
    }

    public static function columns(): iterable
    {
        yield 'auto heights' => ['', 32 * 32.0 + 16];
        yield 'growing items' => ['flex:1', 32 * 32.0 + 16];
        yield 'set heights' => ['height:2000px', 2000.0];
    }

    /**
     * Items of percentage heights are laid out again at each height their container takes; measured at an automatic
     * height, they share that measurement between the levels.
     */
    public function testNestedColumnsOfPercentageHeightsShareTheirMeasurements()
    {
        $result = $this->render(static fn (int $i): array => ['<div style="display:flex;flex-direction:column;flex:1 1 0;height:90%">x<div>y</div>', '</div>'], userAgentStylesheet: '', around: ['<div id="root" style="display:flex;flex-direction:column;height:2000px">', '</div>']);

        $this->assertSame([0.0, 32 * 32.0, 400.0, 16.0], $this->bounds($result, '#leaf'));
        $this->assertSame(2000.0, $this->bounds($result, '#root > div')[3]);
    }

    /**
     * A column item was laid out at its natural height, then again at its flexed one; a percentage basis resolved
     * against the height available to a container of an automatic height gave each level other heights to lay the
     * next one out at.
     */
    #[DataProvider('percentageBases')]
    public function testNestedColumnItemsOfPercentageBasesAreLaidOutOncePerHeight(\Closure $level, float $height)
    {
        $result = $this->render($level);

        $this->assertSame([0.0, 32 * 16.0, 400.0, 16.0], $this->bounds($result, '#leaf'));
        $this->assertSame([400.0, $height], \array_slice($this->bounds($result, 'body > div'), 2));
    }

    public static function percentageBases(): iterable
    {
        yield 'automatic heights' => [static fn (int $i): array => ['<div style="display:flex;flex-direction:column"><div style="flex-basis:50%">x', '</div></div>'], 32 * 16.0 + 16];
        yield 'decreasing heights' => [static fn (int $i): array => ['<div style="display:flex;flex-direction:column;height:'.(2000 - 10 * $i).'px"><div style="flex-basis:50%">x', '</div></div>'], 2000.0];
    }

    /**
     * A stretched flex or grid item is laid out again at its stretched height, and each level of nested items laid out
     * its items again at each height of each of its ancestors, so that 32 levels of decreasing minimum heights never
     * finished.
     */
    #[DataProvider('stretchedLevels')]
    public function testNestedStretchedContainersAreLaidOutOncePerSize(\Closure $level, array $leaf)
    {
        $result = $this->render(static fn (int $i): array => [$level($i), '</div>'], userAgentStylesheet: '', around: ['<div style="display:flex;height:400px">', '</div>']);
        $bounds = $this->bounds($result, '#leaf');

        $this->assertSame($leaf, [$bounds[0], $bounds[1], $bounds[3]]);
    }

    public static function stretchedLevels(): iterable
    {
        yield 'stretched rows' => [static fn (int $i): string => '<div style="display:flex">x', [256.0, 0.0, 400.0]];
        yield 'centered rows of a minimum height' => [static fn (int $i): string => '<div style="display:flex;align-items:center;min-height:40px">x', [256.0, 192.0, 16.0]];
        yield 'decreasing minimum heights' => [static fn (int $i): string => '<div style="display:flex;min-height:'.(1000 - $i).'px">x', [256.0, 0.0, 1000.0]];
        yield 'decreasing grid rows' => [static fn (int $i): string => '<div style="display:grid;grid-template-rows:'.(1000 - $i).'px">', [0.0, 0.0, 969.0]];
        yield 'rows in grids' => [static fn (int $i): string => '<div style="display:'.($i % 2 ? 'grid;grid-template-rows:' : 'flex;min-height:').(1000 - $i).'px">', [0.0, 0.0, 969.0]];
    }

    /**
     * A stretched container was laid out at its automatic height before its stretched one, and laid its own stretched
     * items out at that height too: each level laid out its subtree again at the height of each of its ancestors. The
     * lengths the layout constrains count its placements: twice as many levels cost about twice as many, not four times.
     */
    #[DataProvider('deeperStretchedLevels')]
    public function testDeeperStretchedContainersCostInProportionToTheirLevels(\Closure $level, array $leaf)
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $result = $this->render($level, userAgentStylesheet: '', around: ['<div style="display:flex;height:400px">', '</div>'], depth: $depth, metrics: $metrics);
            $lengths[] = $metrics->lengths;
        }
        $bounds = $this->bounds($result, '#leaf');

        $this->assertSame($leaf, [$bounds[0], $bounds[1], $bounds[3]]);
        $this->assertLessThan(2.5 * $lengths[0], $lengths[1]);
    }

    public static function deeperStretchedLevels(): iterable
    {
        $rows = static fn (int $i): array => ['<div style="display:flex;min-height:'.(1000 - $i).'px">x', '</div>'];
        $grids = static fn (int $i): array => ['<div style="display:grid;grid-template-rows:'.(1000 - $i).'px">', '</div>'];
        // Every other level is a box that is laid out, not only sized, or one that only some formatting contexts size
        $between = static fn (\Closure $levels, array $box): \Closure => static fn (int $i): array => $i % 2 ? $box : $levels($i);

        yield 'decreasing minimum heights' => [$rows, [512.0, 0.0, 1000.0]];
        yield 'decreasing grid rows' => [$grids, [0.0, 0.0, 937.0]];
        yield 'rows in grids' => [static fn (int $i): array => ['<div style="display:'.($i % 2 ? 'grid;grid-template-rows:' : 'flex;min-height:').(1000 - $i).'px">', '</div>'], [0.0, 0.0, 937.0]];
        yield 'rows in scroll containers' => [$between($rows, ['<div style="display:flex;overflow:auto">', '</div>']), [256.0, 0.0, 1000.0]];
        yield 'rows in flex items of an inline display' => [$between($rows, ['<div style="display:inline-flex">', '</div>']), [256.0, 0.0, 1000.0]];
        yield 'rows aligned by their baselines' => [$between($rows, ['<div style="display:flex;align-items:baseline"><div style="display:flex">', '</div></div>']), [256.0, 0.0, 16.0]];
    }

    /**
     * A block stretched in a flex line or a grid area is laid out again at its stretched height, which the percentages
     * in it resolve against: each level laid out the next one again at each height of each of its ancestors. Twice as
     * many levels cost about twice as many lengths.
     */
    #[DataProvider('stretchedPercentageLevels')]
    public function testStretchedBlocksOfPercentageHeightsCostInProportionToTheirLevels(\Closure $level, float $leaf)
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $result = $this->render($level, userAgentStylesheet: '', around: ['<div style="display:flex;height:400px">', '</div>'], depth: $depth, metrics: $metrics);
            $lengths[] = $metrics->lengths;
        }

        $this->assertEqualsWithDelta($leaf, $this->bounds($result, '#leaf')[1], 1e-6);
        $this->assertLessThan(2.5 * $lengths[0], $lengths[1]);
    }

    public static function stretchedPercentageLevels(): iterable
    {
        // Each level holds a box of 1% of the height its block is stretched to, 1000px down to 937px
        $percent = '<div><div style="height:1%"></div>';
        $levels = 0.01 * (64 * 1000 - 63 * 64 / 2);

        yield 'full heights' => [static fn (int $i): array => ['<div style="display:flex;height:100%"><div>x', '</div></div>'], 64 * 16.0];
        yield 'rows' => [static fn (int $i): array => ['<div style="display:flex;min-height:'.(1000 - $i).'px">'.$percent, '</div></div>'], $levels];
        yield 'grid rows' => [static fn (int $i): array => ['<div style="display:grid;grid-template-rows:'.(1000 - $i).'px">'.$percent, '</div></div>'], $levels];
        yield 'rows in grids' => [static fn (int $i): array => ['<div style="display:'.($i % 2 ? 'grid' : 'flex').';min-height:'.(1000 - $i).'px">'.$percent, '</div></div>'], $levels];
    }

    /**
     * A table sizes its columns from the minimum widths of its cells, and each level measured the tables inside its
     * cells again: twice as many levels cost four times as many lengths.
     */
    #[DataProvider('nestedTables')]
    public function testNestedTablesMeasureTheirCellsOncePerLevel(\Closure $level, array $leaf)
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $result = $this->render($level, userAgentStylesheet: '', depth: $depth, metrics: $metrics);
            $lengths[] = $metrics->lengths;
        }

        $this->assertSame($leaf, $this->bounds($result, '#leaf'));
        $this->assertLessThan(2.5 * $lengths[0], $lengths[1]);
    }

    public static function nestedTables(): iterable
    {
        yield 'cells' => [static fn (int $i): array => ['<div style="display:table"><div style="display:table-cell">x ', '</div></div>'], [0.0, 1024.0, 8.0, 16.0]];
        yield 'cells of percentage heights in tables of a height' => [static fn (int $i): array => ['<div style="display:table;height:'.(1000 - $i).'px"><div style="display:table-cell"><div style="height:50%"></div>', '</div></div>'], [0.0, 30992.0, 8.0, 16.0]];
        yield 'cells beside captions and cells' => [static fn (int $i): array => ['<div style="display:table"><div style="display:table-caption">c</div><div style="display:table-cell">a</div><div style="display:table-cell">', '</div></div>'], [512.0, 1024.0, 8.0, 16.0]];
    }

    /**
     * A stretched container is only sized at its automatic height, without laying its stretched items out again; a box
     * whose baseline places it is still laid out there, as the items stretched in it move its baseline.
     */
    #[DataProvider('baselinesInSizedContainers')]
    public function testBaselinesInSizedContainersAreThoseOfTheirLayout(string $html)
    {
        $result = new HtmlRenderer()->render('<style>html,body{margin:0;font:16px/16px monospace}td{padding:0}</style><div id="sized" style="display:flex"><div style="display:flex;align-items:baseline">'.$html.'</div></div>', new RenderingContext(400, 200, null, null, null, new FontStyle('monospace', 16, 16)));

        $this->assertSame(100.0, $this->bounds($result, '#sized')[3]);
        $this->assertSame(42.0, $this->bounds($result, '#centered')[1]);
    }

    public static function baselinesInSizedContainers(): iterable
    {
        $stretched = '<div style="display:flex"><div style="display:flex;align-items:center"><span id="centered">a</span></div><div style="height:100px">tall</div></div>';
        $tall = '<div style="font-size:40px;line-height:40px">Z</div>';

        yield 'flex item aligned by its baseline' => [$stretched.$tall];
        yield 'block aligned by its baseline' => ['<div>'.$stretched.'</div>'.$tall];
        yield 'table cells aligned by their baselines' => ['<table style="border-spacing:0"><tr><td style="vertical-align:baseline">'.$stretched.'</td><td style="vertical-align:baseline">'.$tall.'</td></tr></table>'];
    }

    /**
     * An item of a percentage height in a grid of an automatic height is measured at an automatic height, then laid out
     * at the height its area resolves; nested grids share these placements instead of laying their subtrees out twice
     * per level.
     */
    #[DataProvider('gridItems')]
    public function testNestedGridItemsOfPercentageHeightsAreLaidOutOncePerArea(string $grid, string $item, float $height)
    {
        $result = $this->render(static fn (int $i): array => ['<div style="display:grid;'.$grid.'"><div style="'.$item.'">x', '</div></div>'], userAgentStylesheet: '');

        $this->assertSame(32 * 16.0, $this->bounds($result, '#leaf')[1]);
        $this->assertSame(32 * 16.0 + 16, $this->bounds($result, 'body > div')[3]);
        $this->assertSame($height, $this->bounds($result, 'body > div > div')[3]);
    }

    public static function gridItems(): iterable
    {
        yield 'full heights' => ['', 'height:100%', 32 * 16.0 + 16];
        yield 'half heights' => ['grid-template-columns:1fr 1fr', 'height:50%', (32 * 16.0 + 16) / 2];
        yield 'column flex items' => ['', 'height:100%;display:flex;flex-direction:column', 32 * 16.0 + 16];
        yield 'automatic heights' => ['', '', 32 * 16.0 + 16];
    }

    /**
     * A fieldset of an automatic height whose used height is not that of its content lays its content out again at
     * that height; a minimum height, or the rounding of the default paddings in ems, made each level lay out the next
     * one twice.
     */
    #[DataProvider('fieldsets')]
    public function testNestedFieldsetsAreLaidOutOncePerPlace(\Closure $level, string $style, array $leaf, array $top)
    {
        $result = $this->render($level, $style);

        $this->assertEqualsWithDelta($leaf, $this->bounds($result, '#leaf'), 1e-9);
        $this->assertEqualsWithDelta($top, \array_slice($this->bounds($result, 'body > fieldset'), 2), 1e-9);
    }

    public static function fieldsets(): iterable
    {
        // The top paddings of 0.35em are 5.59375px in layout units of 1/64 pixel: Chrome's leaf is at 1203px and 755px
        yield 'legends' => [static fn (int $i): array => ['<fieldset><legend>l</legend>x', '</fieldset>'], '', [512.0, 1203.0, 12.0, 16.0], [1032.0, 1603.0]];
        yield 'no legends' => [static fn (int $i): array => ['<fieldset>x', '</fieldset>'], '', [512.0, 755.0, 8.0, 16.0], [1028.0, 1155.0]];
        yield 'decreasing minimum heights' => [static fn (int $i): array => ['<fieldset style="min-height:'.(2000 - 40 * $i).'px"><legend>l</legend>x', '</fieldset>'], 'fieldset{margin:0;padding:0 1px;border:1px solid}legend{padding:0}', [64.0, 1024.0, 272.0, 16.0], [400.0, 2002.0]];
    }

    /**
     * The width an inline block takes from its aspect ratio holds the min-content width of its content, which an
     * intrinsic width around it measured again at each level of nesting.
     */
    #[DataProvider('aspectRatioLevels')]
    public function testNestedAspectRatioInlineBlocksMeasureTheirContentOncePerLevel(\Closure $level, float $width)
    {
        $result = $this->render($level);

        $this->assertSame([16.0, 16.0], \array_slice($this->bounds($result, '#leaf'), 2));
        $this->assertSame($width, $this->bounds($result, 'body > *')[2]);
    }

    public static function aspectRatioLevels(): iterable
    {
        yield 'inline blocks' => [static fn (int $i): array => ['<span style="display:inline-block;height:16px;aspect-ratio:1">', '</span>'], 16.0];
        yield 'floats' => [static fn (int $i): array => ['<div style="float:left"><span style="display:inline-block;height:16px;aspect-ratio:1">', '</span></div>'], 16.0];
    }

    /**
     * A column flex or a grid container of an aspect ratio is laid out at an automatic height before the height of its
     * ratio, which lays out its items at both: twice as many levels cost about twice as many lengths, not 2^32 times.
     */
    #[DataProvider('aspectRatioContainers')]
    public function testNestedAspectRatioContainersCostInProportionToTheirLevels(\Closure $level, array $leaf)
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $result = $this->render($level, userAgentStylesheet: '', depth: $depth, metrics: $metrics);
            $lengths[] = $metrics->lengths;
        }

        $this->assertSame($leaf, $this->bounds($result, '#leaf'));
        $this->assertLessThan(2.5 * $lengths[0], $lengths[1]);
    }

    public static function aspectRatioContainers(): iterable
    {
        yield 'column flex containers' => [static fn (int $i): array => ['<div style="display:flex;flex-direction:column;aspect-ratio:1">', '</div>'], [0.0, 0.0, 385.0, 16.0]];
        yield 'grid containers' => [static fn (int $i): array => ['<div style="display:grid;aspect-ratio:1">', '</div>'], [0.0, 0.0, 385.0, 385.0]];
        yield 'content taller than the ratio' => [static fn (int $i): array => ['<div style="display:flex;flex-direction:column;aspect-ratio:40">x', '</div>'], [0.0, 1024.0, 385.0, 16.0]];
    }

    /**
     * Intrinsic minimum and maximum widths measure the content they name, and items stretched to a definite height are
     * measured at it for the percentage heights in them, once per box and height: twice as many levels cost about twice
     * as many lengths.
     */
    #[DataProvider('intrinsicMeasureLevels')]
    public function testNestedIntrinsicLimitsAndStretchedMeasuresCostInProportionToTheirLevels(\Closure $level)
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $this->render($level, userAgentStylesheet: '', depth: $depth, metrics: $metrics);
            $lengths[] = $metrics->lengths;
        }

        $this->assertLessThan(2.5 * $lengths[0], $lengths[1]);
    }

    public static function intrinsicMeasureLevels(): iterable
    {
        yield 'content minimum and maximum widths' => [static fn (int $i): array => ['<div style="float:left;min-width:max-content;max-width:min-content"><div style="display:flex"><div style="min-width:fit-content;max-width:max-content">x ', '</div></div></div>']];
        yield 'stretched flex items' => [static fn (int $i): array => ['<div style="display:inline-flex;height:'.(2000 - 20 * $i).'px"><div><svg width="4" height="3" viewBox="0 0 4 3" style="display:block;height:50%"></svg>', '</div></div>']];
        yield 'grid items in fixed rows' => [static fn (int $i): array => ['<div style="display:inline-grid;grid-template-rows:'.(2000 - 20 * $i).'px"><div><svg width="4" height="3" viewBox="0 0 4 3" style="display:block;height:50%"></svg>', '</div></div>']];
    }

    /**
     * The placements shared in one pass are those of its scrollbars: a scroll container in a grid item of a
     * percentage height, which takes its scrollbar in a later pass, is laid out again with it.
     */
    public function testSharedPlacementsAreLaidOutAgainWhenScrollbarsChange()
    {
        $html = '<style>html,body{margin:0;font:16px/16px monospace}</style><div style="display:grid;width:160px"><div style="height:50%"><div id="scroller" style="overflow:auto;max-height:48px">'.str_repeat('word ', 40).'</div></div></div>';
        $result = new HtmlRenderer()->render($html, new RenderingContext(400, 200, null, null, self::scrollbars(10.0), new FontStyle('monospace', 16, 16), [], ''));
        $scroll = $result->getScrollGeometry($result->getDocument()->getElementById('scroller'));

        $this->assertTrue($scroll->verticalBar);
        $this->assertSame(150.0, $scroll->port->width);
    }

    public function testAPlacementIsNotSharedWithTheNextPassOfTheLayout()
    {
        // The page takes a vertical scrollbar in a second pass, and the list the one it lacked in the first: its item
        // ends at the bar, not at the right edge of the list
        $html = '<!DOCTYPE html><div style="display:flex;align-items:center;width:200px;height:48px"><ol style="box-sizing:border-box;display:flex;justify-content:end;overflow-x:hidden;min-width:0;height:32px;margin:0 auto 0 0;padding:2px"><li id="item" style="display:flex;flex:none;width:150px;height:32px"></li></ol><div style="flex:none;width:120px"></div></div><div style="height:400px"></div>';
        $result = new HtmlRenderer()->render($html, new RenderingContext(300, 200, null, null, self::scrollbars(8.0), null, [], ''));

        $this->assertSame(-80.0, $result->getBounds($result->getDocument()->getElementById('item'))[0]->x);
    }

    /**
     * A float narrower than its min-content width is measured at that width too: nested such floats measure each level's
     * content once per level, not once per ancestor.
     */
    public function testNestedFloatsWiderThanTheirRoomCostInProportionToTheirLevels()
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $result = $this->render(static fn (int $i): array => ['<div style="float:left">word'.$i.' x', '</div>'], around: ['<div style="width:8px">', '</div>'], depth: $depth, metrics: $metrics);
            $lengths[] = $metrics->lengths;
        }

        // The deepest float is as wide as its word, "word63", below the two lines of each float around it
        $this->assertSame([0.0, 2016.0, 48.0], \array_slice($this->bounds($result, 'div div:has(> #leaf)'), 0, 3));
        $this->assertLessThan(2.5 * $lengths[0], $lengths[1]);
    }

    /**
     * The items of an aspect ratio stretched along their rows take their widths from their heights, which the columns
     * are sized again for, and in a grid of an automatic height measured for its columns, from rows its other items are
     * laid out to estimate: each level does it again for each level around it, up to a budget of the pass.
     */
    #[DataProvider('ratioLevels')]
    public function testNestedGridItemsOfAnAspectRatioCostInProportionToTheirLevels(\Closure $level, array $leaf)
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $result = $this->render($level, userAgentStylesheet: '', depth: $depth, metrics: $metrics);
            $lengths[] = $metrics->lengths;
        }

        $this->assertSame($leaf, \array_slice($this->bounds($result, '#leaf'), 0, 3));
        $this->assertLessThan(2.5 * $lengths[0], $lengths[1]);
    }

    /**
     * A row subgrid in a column without a fixed maximum needs no rows for percentages of its edges, and is laid out at the
     * rows it needs once, then at the rows it gets, which leave out those percentages: nested such subgrids are laid out
     * again at each level around them, up to a budget of the pass.
     */
    #[DataProvider('subgridEdges')]
    public function testNestedRowSubgridsCostInProportionToTheirLevels(string $padding, array $leaf)
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $result = $this->render(static fn (int $i): array => ['<div style="display:grid;grid-row:span 2;grid-template-rows:subgrid;grid-template-columns:auto;padding:'.$padding.'">', '</div>'], around: ['<div style="display:grid;grid-template-rows:auto auto">', '</div>'], depth: $depth, metrics: $metrics);
            $lengths[] = $metrics->lengths;
        }

        $this->assertSame($leaf, \array_slice($this->bounds($result, '#leaf'), 0, 3));
        $this->assertLessThan(2.5 * $lengths[0], $lengths[1]);
    }

    /**
     * The minimum contributions column subgrids give automatic columns, and the columns of fixed lengths row subgrids place
     * as first measured, take no layout of their own, and column subgrids measured once are laid out again once when
     * stretched: nested such subgrids cost in proportion to their levels.
     */
    #[DataProvider('measuredSubgrids')]
    public function testNestedSubgridsMeasuredOnceCostInProportionToTheirLevels(array $around, \Closure $level)
    {
        $lengths = [];
        foreach ([16, 32] as $depth) {
            $metrics = self::countingMetrics();
            $this->render($level, around: $around, depth: $depth, metrics: $metrics);
            $lengths[] = $metrics->lengths;
        }

        $this->assertLessThan(2.5 * $lengths[0], $lengths[1]);
    }

    public static function measuredSubgrids(): iterable
    {
        yield 'column subgrids in automatic columns' => [['<div style="display:grid;grid-template-columns:fit-content(20px) auto">', '</div>'], static fn (int $i): array => ['<div style="display:grid;grid-column:span 2;grid-template-columns:subgrid;padding:1%"><s style="display:block;min-width:30px;overflow:auto">y</s>', '</div>']];
        yield 'row subgrids of columns of fixed lengths' => [['<div style="display:grid;grid-template-rows:auto auto">', '</div>'], static fn (int $i): array => ['<div style="display:grid;grid-row:span 2;grid-template-rows:subgrid;grid-template-columns:40px;padding:1%;justify-content:end">', '</div>']];
    }

    /**
     * Once nested row subgrids spend the budget of the pass, a row subgrid after them that holds none is still placed
     * again at the rows it gets, like Chrome, at the cost of one more layout of it.
     */
    public function testRowSubgridsAfterTheBudgetIsSpentAreStillPlacedAtTheRowsTheyGet()
    {
        $lengths = [];
        $simple = '<div style="display:grid;grid-template-columns:auto auto;grid-template-rows:auto auto"><div style="display:grid;grid-row:span 2;grid-template-rows:subgrid"><i id="first" style="display:block;height:5px"></i><i id="second" style="display:block;height:5px"></i></div><i style="display:block;height:40px;grid-row:1"></i><i style="display:block;height:30px;grid-row:2"></i></div>';
        foreach ([64, 128] as $depth) {
            $metrics = self::countingMetrics();
            $result = $this->render(static fn (int $i): array => ['<div style="display:grid;grid-row:span 2;grid-template-rows:subgrid;grid-template-columns:auto;padding:1%">', '</div>'], around: ['<div style="display:grid;grid-template-rows:auto auto">', '</div>'.$simple], depth: $depth, metrics: $metrics);
            $lengths[] = $metrics->lengths;

            $this->assertSame(40.0, $this->bounds($result, '#second')[1] - $this->bounds($result, '#first')[1]);
        }

        $this->assertLessThan(4.5 * $lengths[0], $lengths[1]);
    }

    /**
     * A grid of an automatic height sizes its rows with percentages as automatic ones, then again with the height they
     * give it: nested such grids lay out their items at the height of their areas, which does not change their layouts,
     * and those stretched to it once more, which their row subgrids count the percentages of their edges in.
     */
    #[DataProvider('percentageRowLevels')]
    public function testNestedGridsOfPercentageRowsCostInProportionToTheirLevels(string $item, array $leaf)
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $result = $this->render(static fn (int $i): array => ['<div style="display:grid;grid-template-rows:20% auto"><b style="display:block;height:5px"></b>'.$item, '</div></div>'], depth: $depth, metrics: $metrics);
            $lengths[] = $metrics->lengths;
        }

        $this->assertSame($leaf, \array_slice($this->bounds($result, '#leaf'), 0, 3));
        $this->assertLessThan(2.5 * $lengths[0], $lengths[1]);
    }

    public static function percentageRowLevels(): iterable
    {
        yield 'in blocks' => ['<div>', [0.0, 2284.8000000000006, 385.0]];
        yield 'in row subgrids of percentage edges' => ['<div style="display:grid;grid-row:span 2;grid-template-rows:subgrid;padding:5% 0"><i style="display:block;height:3px"></i>', [0.0, 3505.35, 385.0]];
        yield 'in row subgrids of percentage edges in one row' => ['<div style="display:grid;grid-row:2;grid-template-rows:subgrid;padding:5% 0"><i style="display:block;height:3px"></i>', [0.0, 3047.3999999999996, 385.0]];
    }

    /**
     * A row subgrid with a percentage gap of its own sizes its rows without it, then is laid out again in the rows it gets,
     * whose height the gap resolves against; the row subgrids in it then measure in that gap: nested such subgrids are laid
     * out again once per level, up to a budget of the pass.
     */
    #[DataProvider('subgridGapLevels')]
    public function testNestedRowSubgridsOfPercentageGapsCostInProportionToTheirLevels(string $gap, array $leaf)
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $result = $this->render(static fn (int $i): array => ['<div style="display:grid;grid-template-rows:subgrid;grid-row:1/span 2;row-gap:'.$gap.'"><i style="display:block;height:3px;grid-row:1"></i><b style="display:block;height:5px;grid-row:2"></b><div style="display:grid;grid-template-rows:subgrid;grid-row:1/span 2;grid-column:2;row-gap:20%">', '</div></div>'], around: ['<div style="display:grid;grid-template-rows:auto auto">', '</div>'], depth: $depth, metrics: $metrics);
            $lengths[] = $metrics->lengths;
        }

        $this->assertSame($leaf, \array_slice($this->bounds($result, '#leaf'), 0, 3));
        $this->assertLessThan(2.5 * $lengths[0], $lengths[1]);
    }

    public static function subgridGapLevels(): iterable
    {
        yield 'of percentages' => ['10%', [392.0, 0.0, 8.0]];
        yield 'of lengths' => ['10px', [392.0, 0.0, 8.0]];
    }

    /**
     * Like Chrome, a grid sizes its rows with the percentage heights of its items as automatic, a definite height of its own
     * too, and lays those items out again at the heights of their areas: nested such grids share both layouts.
     */
    #[DataProvider('percentageItemLevels')]
    public function testNestedGridItemsOfPercentageHeightsCostInProportionToTheirLevels(string $level, array $leaf)
    {
        $lengths = [];
        foreach ([24, 48] as $depth) {
            $metrics = self::countingMetrics();
            $result = $this->render(static fn (int $i): array => [$level, str_repeat('</div>', substr_count($level, '<div'))], depth: $depth, metrics: $metrics);
            $lengths[] = $metrics->lengths;
        }

        $this->assertSame($leaf, \array_slice($this->bounds($result, '#leaf'), 0, 3));
        $this->assertLessThan(2.5 * $lengths[0], $lengths[1]);
    }

    public static function percentageItemLevels(): iterable
    {
        yield 'of whole heights' => ['<div style="display:grid;height:100%"><i style="display:block;height:3px"></i><div style="height:100%">', [0.0, 234.5, 385.0]];
        yield 'in implicit rows' => ['<div style="display:grid;height:50%;grid-template-rows:auto"><i style="display:block;height:3px"></i><div style="height:50%">', [0.0, 172.3125, 400.0]];
        yield 'around blocks in definite heights' => ['<div style="display:grid;height:300px;grid-template-rows:auto"><i style="display:block;height:3px"></i><div style="height:50%"><div>', [0.0, 284.5, 385.0]];
        yield 'beside flexible rows of row subgrids of percentage edges' => ['<div style="display:grid;grid-template-rows:auto 1fr"><div style="display:grid;grid-row:1;grid-template-rows:subgrid;margin-bottom:10%"><i style="display:block;height:3px"></i></div><div style="grid-row:2;height:50%">', [0.0, 1992.0, 385.0]];
    }

    public static function subgridEdges(): iterable
    {
        yield 'of lengths' => ['1px', [64.0, 64.0, 272.0]];
        yield 'of percentages' => ['1%', [145.10929105457026, 145.10929105457026, 109.78141789085959]];
    }

    public static function ratioLevels(): iterable
    {
        yield 'beside items of an aspect ratio' => [static fn (int $i): array => ['<div style="display:grid;grid-template-columns:1fr 1fr"><div style="aspect-ratio:2"></div><div>', '</div></div>'], [2048.0, 0.0, 8.0]];
        yield 'in columns sized by such items' => [static fn (int $i): array => ['<div style="display:grid;grid-template-columns:auto auto"><div style="aspect-ratio:1"></div><div>x', '</div></div>'], [411.3040771484375, 1024.0, 54.4849853515625]];
        yield 'in such items' => [static fn (int $i): array => ['<div style="display:grid;grid-template-columns:auto 1fr"><div style="aspect-ratio:1;align-self:stretch">', '</div><div style="height:50px"></div></div>'], [0.0, 0.0, 50.0]];
        yield 'in grids whose rows other items size first' => [static fn (int $i): array => ['<div style="display:inline-grid;min-height:'.(2000 - 20 * $i).'px;grid-template-columns:auto auto"><div style="aspect-ratio:1"></div><div>x</div><div style="grid-column:span 2">', '</div></div>'], [0.0, 18071.75, 462.5]];
        yield 'across rows of their content in inline grids' => [static fn (int $i): array => ['<div style="display:inline-grid;grid-template-rows:auto auto"><b style="grid-row:1/span 2;aspect-ratio:1"></b><i style="display:block;height:10px;grid-row:1"></i><div style="grid-row:2">', '</div></div>'], [18218.0, 640.0, 8.0]];
    }

    /**
     * Each anchored box laid out again at its anchor laid out the anchored boxes nested in it, which their own layers
     * lay out again after it: each level was laid out once per level around it.
     */
    #[DataProvider('anchoredLevels')]
    public function testNestedAnchoredBoxesCostInProportionToTheirLevels(\Closure $level, array $leaf)
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $result = $this->render($level, depth: $depth, metrics: $metrics);
            $lengths[] = $metrics->lengths;
        }

        $this->assertSame($leaf, \array_slice($this->bounds($result, '#leaf'), 0, 2));
        $this->assertLessThan(2.5 * $lengths[0], $lengths[1]);
    }

    /**
     * Each anchored box laid out again positioned the anchored boxes nested in it, and the pass moved them with it, though
     * their own layers position them again: each level was positioned and moved once per level around it. The fragments
     * of positioned boxes count as the entries their copies give to the map of the engine that knows them.
     */
    #[DataProvider('anchoredLevels')]
    public function testNestedAnchoredBoxesArePositionedInProportionToTheirLevels(\Closure $level, array $leaf)
    {
        $positioned = [];
        foreach ([32, 64] as $depth) {
            $html = '<!doctype html><style>html,body{margin:0;font:16px/16px monospace}</style>';
            for ($i = 0; $i < $depth; ++$i) {
                $html .= $level($i)[0];
            }
            $html .= '<p id="leaf" style="margin:0">z</p>';
            for ($i = $depth - 1; $i >= 0; --$i) {
                $html .= $level($i)[1];
            }
            $document = \Dom\HTMLDocument::createFromString($html);
            $resources = new ResourceCollection(new ResourceLoader());
            $resolver = new StyleResolver($resources);
            $box = new BoxBuilder($resolver->resolve($document, 400, 200), $resolver, $resources, new \SplObjectStorage(), null, new \SplObjectStorage())->build($document->documentElement);
            $engine = new LayoutEngine(new MonospaceTextMeasurer());
            $fragments = [$engine->layout($box, 400, 200)];
            $positioned[] = \count(new \ReflectionProperty(LayoutEngine::class, 'positionedBoxes')->getValue($engine));
        }
        while (($fragment = array_pop($fragments)) && $fragment->node !== $document->getElementById('leaf')) {
            array_push($fragments, ...$fragment->children);
        }

        $this->assertSame($leaf, [$fragment->bounds->x, $fragment->bounds->y]);
        $this->assertLessThan(2.5 * $positioned[0], $positioned[1]);
    }

    /**
     * Each anchor and each anchored box looked for its anchor scope through all the elements around it: the styles of
     * each level were read once per level nested in it.
     */
    #[DataProvider('scopedAnchorLevels')]
    public function testNestedAnchorsReadTheStylesAroundThemInProportionToTheirLevels(\Closure $level)
    {
        $reads = [];
        foreach ([32, 64] as $depth) {
            $html = '<!doctype html>';
            for ($i = 0; $i < $depth; ++$i) {
                $html .= $level($i)[0];
            }
            $html .= '<p id="leaf">z</p>';
            for ($i = $depth - 1; $i >= 0; --$i) {
                $html .= $level($i)[1];
            }
            $document = \Dom\HTMLDocument::createFromString($html);
            $resources = new ResourceCollection(new ResourceLoader());
            $resolver = new StyleResolver($resources);
            $styles = new class extends \SplObjectStorage {
                public int $reads = 0;

                public function offsetGet($object): mixed
                {
                    ++$this->reads;

                    return parent::offsetGet($object);
                }
            };
            $resolved = $resolver->resolve($document, 400, 200);
            foreach ($resolved as $element) {
                $styles[$element] = $resolved[$element];
            }
            $styles->reads = 0;
            $box = new BoxBuilder($styles, $resolver, $resources, new \SplObjectStorage(), null, new \SplObjectStorage())->build($document->documentElement);
            $reads[] = $styles->reads;
        }
        $anchored = 0;
        for ($boxes = [$box]; $current = array_pop($boxes);) {
            $anchored += null !== $current->anchor ? 1 : 0;
            array_push($boxes, ...$current->children);
        }

        $this->assertSame(64, $anchored);
        $this->assertLessThan(2.5 * $reads[0], $reads[1]);
    }

    /**
     * Anchored boxes each looking up another name through the anchors around them kept an answer for each anchor they
     * passed, for each name: what the build keeps grows with the elements, not with the names times the depth.
     */
    public function testNestedAnchorsKeepLookupsInProportionToTheElements()
    {
        $kept = [];
        foreach ([32, 64] as $depth) {
            $html = '<!doctype html><style>body{margin:0;font:16px/16px monospace}</style>';
            for ($i = 0; $i < $depth; ++$i) {
                $html .= '<div style="anchor-name:--a'.$i.';height:1px">';
            }
            for ($i = 0; $i < $depth; ++$i) {
                $html .= '<div style="position:absolute;position-anchor:--a'.$i.';top:anchor(bottom)">x</div>';
            }
            $html .= str_repeat('</div>', $depth);
            $document = \Dom\HTMLDocument::createFromString($html);
            $resources = new ResourceCollection(new ResourceLoader());
            $resolver = new StyleResolver($resources);
            $builder = new BoxBuilder($resolver->resolve($document, 400, 200), $resolver, $resources, new \SplObjectStorage(), null, new \SplObjectStorage());
            $box = $builder->build($document->documentElement);
            $kept[] = array_sum(\array_map(\count(...), new \ReflectionProperty(BoxBuilder::class, 'nearestAnchors')->getValue($builder)));
        }
        $anchors = [];
        for ($boxes = [$box]; $current = array_pop($boxes);) {
            if (null !== $current->anchor) {
                $anchors[$current->style['position-anchor']] = $current->anchor->getAttribute('style');
            }
            array_push($boxes, ...$current->children);
        }

        $this->assertCount(64, $anchors);
        $this->assertSame('anchor-name:--a0;height:1px', $anchors['--a0']);
        $this->assertSame('anchor-name:--a63;height:1px', $anchors['--a63']);
        $this->assertGreaterThan(0, $kept[0]);
        $this->assertLessThan(2.5 * $kept[0], $kept[1]);
    }

    /**
     * Container queries and container units looked for the nearest container through every element around each element
     * they styled: the styles of each level were read once per level nested in it.
     */
    #[DataProvider('containerLevels')]
    public function testNestedContainerQueriesReadTheStylesAroundThemInProportionToTheirLevels(string $style, string $property, string $value)
    {
        $reads = [];
        foreach ([32, 64] as $depth) {
            $html = '<!doctype html><style>body{margin:0}.c{container-type:inline-size}'.$style.'</style><div class="c">'.str_repeat('<div>', $depth).'<p id="leaf">z</p>'.str_repeat('</div>', $depth).'</div>';
            $result = new HtmlRenderer()->render($html, new RenderingContext(400, 200));
            $document = $result->getDocument();
            $resolver = new StyleResolver();
            $resolved = $resolver->resolve($document, 400, 200);
            $styles = new class extends \SplObjectStorage {
                public int $reads = 0;

                public function offsetExists($object): bool
                {
                    ++$this->reads;

                    return parent::offsetExists($object);
                }

                public function offsetGet($object): mixed
                {
                    ++$this->reads;

                    return parent::offsetGet($object);
                }
            };
            foreach ($resolved as $element) {
                $styles[$element] = $resolved[$element];
            }
            $styles->reads = 0;
            $resolved = $resolver->resolve($document, 400, 200, [], null, 0, ContainerMetrics::collect($styles, $result->getLayout(), new \SplObjectStorage()));
            $reads[] = $styles->reads;
        }

        $this->assertSame($value, $resolved[$document->getElementById('leaf')][$property]);
        $this->assertGreaterThan(0, $reads[0]);
        $this->assertLessThan(2.5 * $reads[0], $reads[1]);
    }

    public static function containerLevels(): iterable
    {
        yield 'queries' => ['@container (min-width: 100px) { div, p { color: red } }', 'color', 'red'];
        yield 'units' => ['div div, p { padding-left: 1cqw }', 'padding-left', '4px'];
    }

    /**
     * Each list counted the lists around it, up to the root, to find its default marker, which no longer changes past two.
     */
    public function testNestedListsCountTheListsAroundThemInProportionToTheirLevels()
    {
        $counted = [];
        foreach ([32, 64] as $depth) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html>'.str_repeat('<ul><li>', $depth).'z');
            $levels = \array_map(ElementDefaults::listLevel(...), iterator_to_array($document->getElementsByTagName('ul'), false));
            $counted[] = array_sum($levels);
        }

        $this->assertLessThan(2.5 * $counted[0], $counted[1]);
        $this->assertSame([0, 1, 2, 2], \array_slice($levels, 0, 4));
    }

    public static function scopedAnchorLevels(): iterable
    {
        foreach (self::anchoredLevels() as $name => [$level]) {
            yield $name => [$level];
        }
        yield 'in scopes of their own' => [static fn (int $i): array => ['<div style="anchor-scope:--a'.$i.'"><div style="anchor-name:--a'.$i.'">a</div><div style="position:absolute;position-anchor:--a'.$i.';top:anchor(bottom)">x ', '</div></div>']];
        yield 'in scopes of all names' => [static fn (int $i): array => ['<div style="anchor-scope:all"><div style="anchor-name:--a">a</div><div style="position:absolute;position-anchor:--a;top:anchor(bottom)">x ', '</div></div>']];
    }

    public static function anchoredLevels(): iterable
    {
        yield 'below their anchors' => [static fn (int $i): array => ['<div style="anchor-name:--a'.$i.'">a</div><div style="position:absolute;position-anchor:--a'.$i.';top:anchor(bottom)">x ', '</div>'], [0.0, 184.0]];
        yield 'beside their anchors, as wide' => [static fn (int $i): array => ['<div style="position:relative;anchor-name:--a'.$i.'">a<div style="position:absolute;position-anchor:--a'.$i.';left:anchor(right);top:anchor(top);width:anchor-size(width)">x ', '</div></div>'], [0.0, 184.0]];
    }

    /**
     * A space that does not wrap joins the inline box after it to the text before it, which a line measures with that
     * box, its spaces at the end trimmed: each level copied the boxes nested in it to trim them, and measured the copies
     * again. Texts longer than the measurements of texts a layout keeps count the measurements.
     */
    #[DataProvider('directions')]
    public function testNestedInlineBoxesAfterSpacesThatDoNotWrapCostInProportionToTheirLevels(string $direction)
    {
        $measurements = [];
        foreach ([32, 64] as $depth) {
            $measurer = self::countingMeasurer();
            $html = '<p dir="'.$direction.'" style="margin:0;white-space:nowrap">'.str_repeat('<b>א '.str_repeat('a', 300).' ', $depth).str_repeat('</b>', $depth).'</p>';
            $result = new HtmlRenderer()->render($html, new RenderingContext(400, 200, $measurer, null, null, new FontStyle('monospace', 16, 16), [], ''));
            $measurements[] = $measurer->measurements;
        }

        // The line does not wrap
        $this->assertSame(16.0, $this->bounds($result, 'p')[3]);
        $this->assertLessThan(2.5 * $measurements[0], $measurements[1]);
    }

    /**
     * Grid items that span intrinsic columns grow their base sizes and growth limits with both of their content
     * contributions, which a grid sized under a max-content constraint measures once per level: texts longer than the
     * measurements of texts a layout keeps count the measurements. A font of a long name is memoized under a key too.
     */
    #[DataProvider('fontFamilies')]
    public function testNestedGridItemsSpanningColumnsCostInProportionToTheirLevels(string $family)
    {
        $measurements = [];
        foreach ([16, 32] as $depth) {
            $measurer = self::countingMeasurer();
            $html = '<style>.g{display:grid;grid-template-columns:auto minmax(10px,auto);width:max-content;font-family:'.$family.'}</style>';
            for ($i = 0, $item = 'x'; $i < $depth; ++$i) {
                $item = '<div class="g"><div style="grid-column:span 2">'.$item.'</div><div>'.str_repeat('a', 300).$i.' b</div><div>c</div></div>';
            }
            new HtmlRenderer()->render($html.$item, new RenderingContext(400, 200, $measurer, null, null, new FontStyle('monospace', 16, 16), [], ''));
            $measurements[] = $measurer->measurements;
        }

        $this->assertLessThan(2.5 * $measurements[0], $measurements[1]);
    }

    public static function fontFamilies(): iterable
    {
        yield 'short name' => ['monospace'];
        yield 'name longer than a font key keeps' => [str_repeat('a', 300).',monospace'];
    }

    /**
     * A grid sizes its columns from the min-content contributions of its items, and each level measured the grids inside
     * its items again, as its own layout and the levels around it measured it: twice as many levels cost about three
     * times as many measurements. Its min-content width is now measured once per pass.
     */
    #[DataProvider('minContentGridLevels')]
    public function testNestedGridsMeasureTheirMinContentWidthsOncePerLevel(string $grid, string $after, array $leaf)
    {
        $measurements = [];
        foreach ([16, 32] as $depth) {
            $measurer = self::countingMeasurer();
            $html = '<style>html,body{margin:0;font:16px/16px monospace}</style><div style="display:flex;height:400px">';
            for ($i = 0; $i < $depth; ++$i) {
                $html .= '<div style="display:grid;'.$grid.'"><div>'.str_repeat('a', 300).$i.'<div>';
            }
            $html .= '<p id="leaf" style="margin:0">z</p>'.str_repeat('</div></div>'.$after.'</div>', $depth).'</div>';
            $result = new HtmlRenderer()->render($html, new RenderingContext(400, 200, $measurer, null, null, new FontStyle('monospace', 16, 16), [], ''));
            $measurements[] = $measurer->measurements;
        }

        $this->assertSame($leaf, $this->bounds($result, '#leaf'));
        $this->assertLessThan(2.5 * $measurements[0], $measurements[1]);
    }

    public static function minContentGridLevels(): iterable
    {
        yield 'min-content columns' => ['grid-template-columns:min-content', '', [0.0, 512.0, 2416.0, 16.0]];
        yield 'automatic and flexible columns' => ['grid-template-columns:auto 1fr', '<div>b</div>', [0.0, 512.0, 2416.0, 16.0]];
        yield 'items spanning a flexible column' => ['grid-template-columns:auto 1fr;width:min-content', '<div style="grid-column:span 2;min-width:min-content">b</div>', [0.0, 512.0, 2416.0, 16.0]];
        yield 'stretched rows' => ['grid-template-rows:900px', '', [0.0, 512.0, 2416.0, 16.0]];
    }

    /**
     * The min-content width of a box holds those of the boxes in it, and each level measured those again, as its own
     * layout and the levels around it measured it: twice as many levels cost three times as many measurements. Texts
     * longer than the measurements of texts a layout keeps count the measurements.
     */
    #[DataProvider('minContentLevels')]
    public function testNestedBoxesMeasureTheirMinContentWidthsOncePerLevel(\Closure $level, array $leaf)
    {
        $measurements = [];
        foreach ([32, 64] as $depth) {
            $measurer = self::countingMeasurer();
            $result = $this->render($level, depth: $depth, measurer: $measurer);
            $measurements[] = $measurer->measurements;
        }

        $this->assertSame($leaf, $this->bounds($result, '#leaf'));
        $this->assertLessThan(2.5 * $measurements[0], $measurements[1]);
    }

    public static function minContentLevels(): iterable
    {
        yield 'inline blocks' => [static fn (int $i): array => ['<span style="display:inline-block">'.str_repeat('a', 300).$i.' ', ' b</span>'], [0.0, 1024.0, 2416.0, 16.0]];
        yield 'floats' => [static fn (int $i): array => ['<div style="float:left">'.str_repeat('a', 300).$i.' ', ' b</div>'], [0.0, 1024.0, 2416.0, 16.0]];
        yield 'flex items' => [static fn (int $i): array => ['<div style="display:flex"><div>'.str_repeat('a', 300).$i.'</div>', '</div>'], [154544.0, 0.0, 8.0, 16.0]];
        yield 'items of row flex containers' => [static fn (int $i): array => ['<div style="display:flex"><div>'.str_repeat('a', 300).$i.' ', ' b</div></div>'], [0.0, 1024.0, 2416.0, 16.0]];
        yield 'column flex containers in inline blocks' => [static fn (int $i): array => ['<div style="display:inline-block"><div style="display:flex;flex-direction:column">'.str_repeat('a', 300).$i.' ', ' b</div></div>'], [0.0, 1024.0, 2416.0, 16.0]];
    }

    /**
     * A float in an inline box is lifted out of it into the block around it, and each inline box around it kept an
     * empty box where the float was met: each level split its ancestors once more, into boxes that were all laid out.
     */
    public function testNestedInlineBoxesOfFloatsCostInProportionToTheirLevels()
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $html = '<!doctype html><style>html,body{margin:0;font:16px/16px monospace}</style><p>'.str_repeat('<span><span style="float:left">f</span>', $depth).'z'.str_repeat('</span>', $depth).'</p>';
            $result = new HtmlRenderer()->render($html, new RenderingContext(1200, 200, null, null, $metrics, new FontStyle('monospace', 16, 16)));
            $lengths[] = $metrics->lengths;
        }

        // Each inline box has a single box, after the 64 floats on its line
        foreach ($result->getDocument()->querySelectorAll('p > span, p > span span:not([style])') as $span) {
            $this->assertSame([[512.0, 16.0, 8.0, 16.0]], \array_map(static fn ($bounds): array => [$bounds->x, $bounds->y, $bounds->width, $bounds->height], $result->getBounds($span)));
        }
        $this->assertLessThan(2.5 * $lengths[0], $lengths[1]);
    }

    /**
     * Each float of an inline box cuts the decorated inline boxes around it, which hold as many boxes as the levels in
     * them, and the line of each inline box moves the lines of the boxes in it: the boxes are as many as the square of
     * the levels, but each line copied all the boxes it held, so that the levels cost as their cube (see
     * LineTranslationTest for the copies).
     */
    #[DataProvider('floatLevels')]
    public function testNestedInlineBoxesAroundFloatsCostInProportionToTheirBoxes(\Closure $level, array $leaf)
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $html = '<!doctype html><style>html,body{margin:0;font:16px/16px monospace}</style><p>';
            for ($i = 0; $i < $depth; ++$i) {
                $html .= $level($i)[0];
            }
            $html .= 'z <i id="leaf">abc</i>';
            for ($i = $depth - 1; $i >= 0; --$i) {
                $html .= $level($i)[1];
            }
            $result = new HtmlRenderer()->render($html.'</p>', new RenderingContext(800, 600, null, null, $metrics, new FontStyle('monospace', 16, 16)));
            $lengths[] = $metrics->lengths;
        }

        $this->assertSame($leaf, $this->bounds($result, '#leaf'));
        $this->assertLessThan(4.5 * $lengths[0], $lengths[1]);
    }

    public static function floatLevels(): iterable
    {
        yield 'decorated' => [static fn (int $i): array => ['<span style="border:1px solid red;padding:0 1px"><span style="float:left">f</span>', '</span>'], [16.0, 32.0, 24.0, 16.0]];
        yield 'after text' => [static fn (int $i): array => ['<span>t'.$i.'<b style="float:left">f</b>', 'u</span>'], [0.0, 64.0, 24.0, 16.0]];
    }

    /**
     * A decorated inline box whose first word does not fit after the content before it is cut again from the start of a
     * line, and the boxes nested in it were cut again with it: each level doubled the cuts of the levels in it, so that 14
     * levels around a word wider than the line ran out of inline fragments. Cut once per room, each level was still cut
     * at one more room than the level around it, as a box cut again from the start of a line would be with less room too.
     */
    public function testNestedDecoratedInlineBoxesAroundWordsWiderThanTheirLineCostInProportionToTheirLevels()
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $html = '<style>html,body{margin:0;font:16px/16px monospace}</style><p>'.str_repeat('<span style="padding:0 1px">', $depth).str_repeat(str_repeat('b', 300).' ', 2).'<i id="leaf">c</i>'.str_repeat('</span>', $depth).'</p>';
            $result = new HtmlRenderer()->render($html, new RenderingContext(400, 200, null, null, $metrics, new FontStyle('monospace', 16, 16), [], ''));
            $lengths[] = $metrics->lengths;
        }

        // Each word overflows a line of its own
        $this->assertSame([0.0, 32.0, 8.0, 16.0], $this->bounds($result, '#leaf'));
        $this->assertSame(16.0 * 3, $this->bounds($result, 'p')[3]);
        $this->assertLessThan(2.5 * $lengths[0], $lengths[1]);
    }

    /**
     * A decorated inline box joined to the text before it was cut for the room after that text also where its first word
     * did not fit there and the line then broke before that text: each such cut laid out the boxes nested in it at rooms
     * of their own, so that each level was cut once more per line before it. It is now cut once the line of that text is
     * known: twice as many levels cost about twice as many measurements, not four times.
     */
    #[DataProvider('provideNestedDecoratedInlineBoxesJoinedToTheTextBeforeThemCases')]
    public function testNestedDecoratedInlineBoxesJoinedToTheTextBeforeThemCostInProportionToTheirLevels(string $style, float $height)
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $html = '<style>html,body{margin:0;font:16px/16px monospace}</style><p style="'.$style.'">'.str_repeat('word a<span style="padding:0 1px">', $depth).'bb <i id="leaf">cc</i>'.str_repeat('</span>', $depth).'</p>';
            $result = new HtmlRenderer()->render($html, new RenderingContext(400, 200, null, null, $metrics, new FontStyle('monospace', 16, 16), [], ''));
            $lengths[] = $metrics->lengths;
        }

        $this->assertSame([33.0, $height - 16.0, 16.0, 16.0], $this->bounds($result, '#leaf'));
        $this->assertSame($height, $this->bounds($result, 'p')[3]);
        $this->assertLessThan(3 * $lengths[0], $lengths[1]);
    }

    public static function provideNestedDecoratedInlineBoxesJoinedToTheTextBeforeThemCases(): iterable
    {
        yield 'joined' => ['', 144.0];
        yield 'text-indent' => ['text-indent:16px', 144.0];
        yield 'overflow-wrap' => ['overflow-wrap:anywhere', 144.0];
        yield 'pre-wrap' => ['white-space:pre-wrap', 144.0];
        yield 'hyphens' => ['hyphens:auto', 144.0];
    }

    /**
     * A decorated inline box whose first text does not fit after the content before it was cut where it does not fit
     * before it was cut again from the start of the next line: the boxes nested in it were laid out at rooms of their own,
     * one more per line that the levels around them fill. It is now cut once its first text is known not to fit, and the
     * intrinsic widths that a cut does not change are kept: twice as many levels cost about twice as many measurements.
     */
    public function testNestedDecoratedInlineBoxesWhoseFirstTextOverflowsCostInProportionToTheirLevels()
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $html = '<!DOCTYPE html><style>html,body{margin:0;font:16px/16px monospace}</style><p style="width:200px">aaaa '.str_repeat('<span style="padding:0 1px">x ', $depth).'<span id="leaf" style="padding:0 5px">cccc cccc cccc</span>'.str_repeat('</span>', $depth).' jjjj</p>';
            $result = new HtmlRenderer()->render($html, new RenderingContext(400, 200, null, null, $metrics, new FontStyle('monospace', 16, 16), [], ''));
            $lengths[] = $metrics->lengths;
        }

        $this->assertSame([119.0, 80.0, 77.0, 16.0], $this->bounds($result, '#leaf'));
        $this->assertLessThan(3 * $lengths[0], $lengths[1]);
    }

    /**
     * Each inline box passes the boxes aligned with the top or bottom of the line in it on to the line around with how tall
     * the tallest of each alignment is, not with one entry per box below: what nested boxes pass on grows in proportion to
     * their levels.
     */
    public function testNestedInlineBoxesPassingBoxesAlignedWithTheTopOrBottomOfTheLinePassOnInProportionToTheirLevels()
    {
        $marks = [];
        foreach ([32, 64] as $depth) {
            $html = '<!DOCTYPE html><style>html,body{margin:0;font:16px/16px monospace}</style><p id="line" style="margin:0">';
            for ($i = 0; $i < $depth; ++$i) {
                $html .= '<span style="line-height:'.(16 + $i % 3 * 8).'px">a<span style="vertical-align:'.($i % 2 ? 'top' : 'bottom').';line-height:'.(24 + $i).'px">b</span>';
            }
            $result = new HtmlRenderer()->render($html.str_repeat('</span>', $depth).'</p>', new RenderingContext(20000, 200, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
            $length = 0;
            $walk = static function (Fragment $fragment) use (&$walk, &$length): void {
                $length += \strlen($fragment->style['-renderer-holds-aligned'] ?? '');
                \array_map($walk, $fragment->children);
            };
            $walk($result->getLayout());
            $marks[] = $length;
            // Like Chrome, the line is as tall as the tallest of those boxes
            $this->assertSame(24.0 + $depth - 1, $this->bounds($result, '#line')[3]);
        }

        $this->assertLessThan(3 * $marks[0], $marks[1]);
    }

    /**
     * Whether the first word of a decorated inline box overflows its first line is found by cutting its first text alone, a
     * trial charged to the budgets as any cut: it is run once per room, and not when the first word fits, so that the
     * levels of a chain whose first words fit use no more of the budgets than without it.
     */
    public function testTheFirstTextTrialsOfNestedDecoratedInlineBoxesRunOnlyForWordsThatOverflow()
    {
        $used = [];
        foreach ([32, 64] as $depth) {
            $used[] = self::budgetUsed('<p style="width:2400px">aaaa '.str_repeat('<span style="padding:0 1px">x ', $depth).'<span id="leaf" style="padding:0 5px">'.str_repeat('cccc ', 150).'</span>'.str_repeat('</span>', $depth).' jjjj</p>', 2400);
        }

        // Each level cuts its lines and the parts of the box around them, and places its box once
        $this->assertLessThan(12 * 32, $used[1][0] - $used[0][0], json_encode($used));
        $this->assertLessThan(1.5 * 32, $used[1][1] - $used[0][1], json_encode($used));
    }

    /**
     * Beside floats the line after a box has a room of its own: a box whose first word overflows, cut at once at the room
     * of a fresh line, was cut again at that of the line beside the floats, and the boxes in it at both, so that each level
     * multiplied the cuts of the levels in it. The trials of the first words are not run beside floats, and the cuts they
     * cost are charged to the budgets: a third more levels cost about a half more of the inline parts, not three times.
     */
    public function testNestedDecoratedInlineBoxesBesideFloatsCostTheirTrialsInProportionToTheirLevels()
    {
        $used = [];
        foreach ([16, 24] as $depth) {
            $floats = implode('', \array_map(static fn (int $i): string => '<div style="float:left;clear:left;width:'.(7 * ($i % 40)).'px;height:16px"></div>', range(1, 128)));
            $used[] = self::budgetUsed('<div style="width:400px">'.$floats.'aaaa '.str_repeat('<span style="padding:0 1px">wwwwwwwwwwww ', $depth).'<b style="padding:0 3px">z</b>'.str_repeat('</span>', $depth).'</div>', 400);
        }

        $this->assertLessThan(2.25 * $used[0][0], $used[1][0], json_encode($used));
    }

    /**
     * A first text that does not wrap at its spaces overflows as a whole, not by its first word: its trial found the box
     * moved, as cutting it does, and was charged on top of the cuts at the room of a fresh line. Such leads, and those that
     * are no text, are cut as without the trial.
     */
    public function testTheFirstTextTrialsOfNestedDecoratedInlineBoxesRunOnlyForTextsThatWrap()
    {
        $used = [];
        foreach ([16, 32] as $depth) {
            $used[] = self::budgetUsed('<p style="width:300px">aaaa '.str_repeat('<span style="padding:0 1px;white-space:nowrap">ww ww ww ww ww ww ww ww ww ww ', $depth).'<b style="padding:0 3px">z</b>'.str_repeat('</span>', $depth).'</p>', 300);
        }

        // Each level cuts its line and the parts of the box around it
        $this->assertLessThan(12 * 16, $used[0][0], json_encode($used));
        $this->assertLessThan(12 * 32, $used[1][0], json_encode($used));
    }

    /**
     * A first text that keeps its spaces wraps at them as one that collapses them does: its first word, when it overflows,
     * moves the box, which its trial finds at less cost than cutting the levels in it where it does not fit.
     */
    #[DataProvider('provideWhiteSpacesThatWrap')]
    public function testTheFirstTextTrialsOfNestedDecoratedInlineBoxesRunForTextsThatKeepTheirSpaces(string $whiteSpace)
    {
        $used = self::budgetUsed('<p style="width:100px">aaaa '.str_repeat('<span style="padding:0 1px;white-space:'.$whiteSpace.'">wwwwwwwwwwww ', 32).'<b style="padding:0 3px">z</b>'.str_repeat('</span>', 32).'</p>', 100);

        // Without the trials it used 3463 inline parts
        $this->assertLessThan(2500, $used[0], json_encode($used));
    }

    public static function provideWhiteSpacesThatWrap(): iterable
    {
        yield 'pre-wrap' => ['pre-wrap'];
        yield 'break-spaces' => ['break-spaces'];
    }

    /**
     * The line may break after the leading spaces a first text keeps, before its first word, which does not move the box
     * however wide: a trial would find nothing, at the cost of a cut.
     */
    public function testTheFirstTextTrialsOfNestedDecoratedInlineBoxesDoNotRunForTextsThatKeepTheirLeadingSpaces()
    {
        $used = self::budgetUsed('<p style="width:100px">aaaa '.str_repeat('<span style="padding:0 1px;white-space:pre-wrap">   wwwwwwwww ', 32).'<b style="padding:0 3px">z</b>'.str_repeat('</span>', 32).'</p>', 100);

        // Without the trials it used 1843 inline parts, and 5218 with them
        $this->assertLessThan(2500, $used[0], json_encode($used));
    }

    /**
     * Each level of a chain whose first words overflow every line is cut once at the room of a fresh line, its trial charged:
     * the levels lay out the lines of those in them about half as often as when they were cut where their first word does
     * not fit, then again on the next line.
     */
    public function testNestedDecoratedInlineBoxesWhoseFirstWordsOverflowEveryLineUseLessOfTheBudgetsWithTheirTrials()
    {
        $used = self::budgetUsed('<p style="width:100px">aaaa '.str_repeat('<span style="padding:0 1px">wwwwwwwwwwww ', 64).'<b style="padding:0 3px">z</b>'.str_repeat('</span>', 64).'</p>', 100);

        // A level holds a part per line of the levels in it, which the chain needs in any case; without the trials it used
        // 25478 inline parts
        $this->assertLessThan(4 * 64 * 64, $used[0], json_encode($used));
    }

    /**
     * A line kerns its texts across the inline boxes around them, which the widths of a shrink-to-fit box and the room
     * left on its lines count.
     */
    public function testNestedInlineBoxesOfKernedTextsCostInProportionToTheirLevels()
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $html = '<div id="leaf" style="float:left">'.str_repeat('<span>A<span>V</span> ', $depth).str_repeat('</span>', $depth).'</div>';
            $result = new HtmlRenderer()->render($html, new RenderingContext(4000, 200, self::kerningMeasurer(), null, $metrics, new FontStyle('monospace', 16, 16), [], ''));
            $lengths[] = $metrics->lengths;
        }

        // Each level kerns its "A" with the "V" after it, its space hanging at the end of the line
        $this->assertSame([(8.0 * 3 - 2.0) * 64 - 8.0, 16.0], \array_slice($this->bounds($result, '#leaf'), 2));
        $this->assertLessThan(2.5 * $lengths[0], $lengths[1]);
    }

    /**
     * An inline box joined to the text before it, or wider than its line, was split into one part per text in it, each
     * part in a copy of each box around that text, to find where a line may break: nested inline boxes that each start
     * with generated content, with no break between their texts, were split once per level into as many copies as the
     * square of their levels, which were all placed.
     */
    #[DataProvider('unbrokenLevels')]
    public function testNestedInlineBoxesOfTextsWithoutBreaksCostInProportionToTheirLevels(string $style, float $width, array $leaf)
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $html = '<style>html,body,p{margin:0;font:16px/16px monospace}'.$style.'</style><p>'.str_repeat('<span>', $depth).'<a id="leaf">z</a>'.str_repeat('</span>', $depth).'</p>';
            $result = new HtmlRenderer()->render($html, new RenderingContext($width, 200, null, null, $metrics, new FontStyle('monospace', 16, 16)));
            $lengths[] = $metrics->lengths;
        }

        // The texts make one word, on one line
        $this->assertSame($leaf, $this->bounds($result, '#leaf'));
        $this->assertSame([0.0, 0.0, 65 * 8.0, 16.0], $this->extent($result, 'p > span'));
        $this->assertLessThan(2.5 * $lengths[0], $lengths[1]);
    }

    public static function unbrokenLevels(): iterable
    {
        yield 'generated before' => ['span::before{content:"x"}', 800.0, [512.0, 0.0, 8.0, 16.0]];
        yield 'generated before, wider than the line' => ['span::before{content:"x"}', 200.0, [512.0, 0.0, 8.0, 16.0]];
        yield 'generated after, wider than the line' => ['span::after{content:"x"}', 200.0, [0.0, 0.0, 8.0, 16.0]];
    }

    /**
     * Nested inline boxes whose texts join are placed whole only when nothing breaks the word they make: a box that does
     * not take part in that (a vertical alignment) must change nothing.
     */
    #[DataProvider('wordBreaks')]
    public function testNestedInlineBoxesOfTextsThatBreakInTheirWordAreSplitLikeOthers(string $style, string $text, string $lang = 'en')
    {
        $bounds = [];
        foreach (['', ' style="vertical-align:baseline"'] as $alignment) {
            $html = '<style>html,body,p{margin:0;font:16px/16px monospace}span::before{content:"."}p{width:64px;'.$style.'}</style><p lang="'.$lang.'">xx<span'.$alignment.'><span>'.$text.'</span></span> yy</p>';
            $result = new HtmlRenderer()->render($html, new RenderingContext(400, 600, null, null, null, new FontStyle('monospace', 16, 16), hyphenator: new HeiglHyphenator()));
            $bounds[] = [$this->bounds($result, 'p > span'), $this->bounds($result, 'p > span > span')];
        }

        $this->assertSame($bounds[1], $bounds[0]);
    }

    public static function wordBreaks(): iterable
    {
        yield 'hyphens' => ['hyphens:auto', 'incomprehensibilities'];
        yield 'hyphens, German' => ['hyphens:auto', 'incomprehensibilities', 'de'];
        yield 'break-all' => ['word-break:break-all', 'incomprehensibilities'];
        yield 'anywhere' => ['line-break:anywhere', 'incomprehensibilities'];
        yield 'overflow-wrap' => ['overflow-wrap:anywhere', 'incomprehensibilities'];
        yield 'pre-wrap' => ['white-space:pre-wrap', 'incomprehensibilities'];
        yield 'break-spaces' => ['white-space:break-spaces', 'incomprehensibilities'];
        yield 'word break' => ['', 'incompre<wbr>hensibilities'];
        yield 'ideographs' => ['', '漢字漢字漢字漢字漢字漢字', 'ja'];
        yield 'emoji' => ['', 'abc😀😀😀😀😀😀😀😀'];
        yield 'fullwidth letters' => ['', 'ＡＢＣＤＥＦＧＨＩＪ'];
        yield 'fullwidth transform' => ['text-transform:full-width', 'abcdefghij'];
        yield 'hyphen' => ['', 'a-bcdefghij'];
    }

    /**
     * Punctuation that no line breaks around joins the texts of nested inline boxes as letters do.
     */
    #[DataProvider('unbrokenPunctuation')]
    public function testNestedInlineBoxesOfTextsWithPunctuationWithoutBreaksCostInProportionToTheirLevels(string $content)
    {
        $lengths = [];
        foreach ([32, 64] as $depth) {
            $metrics = self::countingMetrics();
            $html = '<style>html,body,p{margin:0;font:16px/16px monospace}span::before{content:"'.$content.'"}</style><p>'.str_repeat('<span>', $depth).'<a id="leaf">z</a>'.str_repeat('</span>', $depth).'</p>';
            $result = new HtmlRenderer()->render($html, new RenderingContext(200, 200, null, null, $metrics, new FontStyle('monospace', 16, 16)));
            $lengths[] = $metrics->lengths;
        }

        $this->assertSame([0.0, 0.0, (64 * \strlen($content) + 1) * 8.0, 16.0], $this->extent($result, 'p > span'));
        $this->assertLessThan(2.5 * $lengths[0], $lengths[1]);
    }

    public static function unbrokenPunctuation(): iterable
    {
        yield 'apostrophe' => ["don't"];
        yield 'period' => ['word.'];
        yield 'comma' => ['a,b'];
    }

    /**
     * An inline box placed whole is one part on its line, as its first part was: the empty box before it does not make
     * it start a line of its own (Chrome 159 lays the words out on the second and third lines).
     */
    public function testNestedInlineBoxesOfTextsWithoutBreaksAfterAnEmptyBoxStayOnTheirLine()
    {
        $html = '<style>html,body,p{margin:0;font:16px/20px monospace}p{width:119px}</style><p><br><span><span></span><span><span id="v">representationation</span>ation</span>x y</span></p>';
        $result = new HtmlRenderer()->render($html, new RenderingContext(400, 600, null, null, null, new FontStyle('monospace', 16, 20)));

        // On the second line, spanning the 16px content area of the font
        $this->assertSame([0.0, 22.0, 19 * 8.0, 16.0], $this->bounds($result, '#v'));
        $this->assertSame([0.0, 0.0, 119.0, 60.0], $this->bounds($result, 'p'));
    }

    /**
     * A background positions its image at a percentage of the box, which made the inline boxes that have one measure
     * the content of each other once per width they were measured in rather than once.
     */
    public function testNestedInlineBoxesOfABackgroundMeasureTheirContentAsOftenAsWithout()
    {
        $lengths = [];
        foreach (['', 'background:#eee;'] as $background) {
            $metrics = self::countingMetrics();
            $html = '<style>html,body{margin:0;font:16px/16px monospace}</style><p>'.str_repeat('<span style="'.$background.'padding:0 1px;border:1px solid red;margin:0 1px">', 32).str_repeat('lorem ipsum dolor ', 40).str_repeat('</span>', 32).'</p>';
            new HtmlRenderer()->render($html, new RenderingContext(800, 600, null, null, $metrics, new FontStyle('monospace', 16, 16)));
            $lengths[] = $metrics->lengths;
        }

        $this->assertSame($lengths[0], $lengths[1]);
    }

    public static function directions(): iterable
    {
        yield 'left to right' => ['ltr'];
        yield 'right to left' => ['rtl'];
    }

    /**
     * A measurer that counts the texts it measures.
     */
    private static function countingMeasurer(): TextRunMeasurerInterface
    {
        return new class implements TextRunMeasurerInterface {
            public int $measurements = 0;
            private MonospaceTextMeasurer $measurer;

            public function __construct()
            {
                $this->measurer = new MonospaceTextMeasurer();
            }

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                ++$this->measurements;

                return $this->measurer->measure($text, $font);
            }

            public function measureRun(string $text, FontStyle $font): TextMetrics
            {
                ++$this->measurements;

                return $this->measurer->measureRun($text, $font);
            }
        };
    }

    /**
     * A measurer that kerns "AV" by -2.
     */
    private static function kerningMeasurer(): RunContextTextMeasurerInterface
    {
        return new class implements RunContextTextMeasurerInterface {
            private MonospaceTextMeasurer $measurer;

            public function __construct()
            {
                $this->measurer = new MonospaceTextMeasurer();
            }

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $metrics = $this->measurer->measure($text, $font);

                return new TextMetrics($metrics->width - 2.0 * substr_count($text, 'AV'), $metrics->ascent, $metrics->descent);
            }

            public function measureInRun(string $previous, string $text, string $next, FontStyle $font): float
            {
                // The glyphs on both sides of a pair take half its kerning each
                return $this->measure($text, $font)->width - (str_ends_with($previous, 'A') && str_starts_with($text, 'V') ? 1.0 : 0.0) - (str_ends_with($text, 'A') && str_starts_with($next, 'V') ? 1.0 : 0.0);
            }
        };
    }

    /**
     * Metrics that change no length, and count those the layout constrains.
     */
    private static function countingMetrics(): LayoutMetricsInterface
    {
        return new class implements LayoutMetricsInterface {
            public int $lengths = 0;

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                ++$this->lengths;

                return $length;
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0.0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 15.0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
    }

    private static function scrollbars(float $thickness): LayoutMetricsInterface
    {
        return new class($thickness) implements LayoutMetricsInterface {
            public function __construct(private readonly float $thickness)
            {
            }

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                return $length;
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0.0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return $this->thickness;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
    }

    /**
     * Renders levels around a leaf, 32 unless told otherwise.
     *
     * @param \Closure(int): array{string, string} $level  The markup opening and closing each level
     * @param array{string, string}                $around The markup opening and closing the levels
     */
    private function render(\Closure $level, string $style = '', ?string $userAgentStylesheet = null, array $around = ['', ''], int $depth = 32, ?LayoutMetricsInterface $metrics = null, ?TextRunMeasurerInterface $measurer = null): RenderingResult
    {
        $html = '<style>html,body{margin:0;font:16px/16px monospace}'.$style.'</style>'.$around[0];
        for ($i = 0; $i < $depth; ++$i) {
            $html .= $level($i)[0];
        }
        $html .= '<p id="leaf" style="margin:0">z</p>';
        for ($i = $depth - 1; $i >= 0; --$i) {
            $html .= $level($i)[1];
        }

        return new HtmlRenderer()->render($html.$around[1], new RenderingContext(400, 200, $measurer, null, $metrics, new FontStyle('monospace', 16, 16), [], $userAgentStylesheet));
    }

    /**
     * Each level of nested boxes cut at their lines moves the parts of the levels in it, which keeps the coordinates of
     * every level exact: the copies grow with the cube of the depth, and count against a budget of their own that a few
     * hundred levels exceed, rather than taking gigabytes.
     */
    public function testNestedCutInlineBoxesCopyWithinABudgetOfTheirOwn()
    {
        $copies = [];
        foreach ([16, 32] as $depth) {
            $copies[] = self::budgetUsed('<p style="width:200px">aa '.str_repeat('<span style="border-left:1px solid;padding:0 1px">w ', $depth).'mid words here'.str_repeat(' z</span>', $depth).'</p>', 400)[2];
        }

        $this->assertLessThan(10 * $copies[0], $copies[1], json_encode($copies));
        // 400 levels, with about 3 kB of text, would make (400 / 32)³ times as many
        $this->assertGreaterThan(1000000 + 32 * 3000, $copies[1] * (400 / 32) ** 3, json_encode($copies));
    }

    /**
     * The inline parts, the placements and the copies of inline boxes a page uses of the layout budgets.
     *
     * @return array{int, int, int}
     */
    private static function budgetUsed(string $body, float $width): array
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}</style>'.$body);
        $resources = new ResourceCollection(new ResourceLoader());
        $resolver = new StyleResolver($resources);
        $box = new BoxBuilder($resolver->resolve($document, $width, 200), $resolver, $resources, new \SplObjectStorage(), null, new \SplObjectStorage())->build($document->documentElement);
        $engine = new LayoutEngine(new MonospaceTextMeasurer());
        $engine->layout($box, $width, 200);
        $budget = new \ReflectionProperty(LayoutEngine::class, 'budget')->getValue($engine);

        // The layout gives the inline parts a budget of their own, plus four per byte of text
        return [100000 + 4 * \strlen($document->documentElement->textContent) - $budget->inlineFragments, new \ReflectionProperty($budget, 'passPlacements')->getValue($budget) - $budget->placements, 1000000 + 32 * \strlen($document->documentElement->textContent) - $budget->lineCopies];
    }

    /**
     * @return array{float, float, float, float}
     */
    private function bounds(RenderingResult $result, string $selector): array
    {
        $bounds = $result->getBounds($result->getDocument()->querySelector($selector))[0];

        return [$bounds->x, $bounds->y, $bounds->width, $bounds->height];
    }

    /**
     * The box around the boxes of an element: those of a culled inline element are the boxes of its texts and of the
     * boxes in it.
     */
    private function extent(RenderingResult $result, string $selector): array
    {
        $bounds = $result->getBounds($result->getDocument()->querySelector($selector));
        $left = min(\array_map(static fn ($rect): float => $rect->x, $bounds));
        $top = min(\array_map(static fn ($rect): float => $rect->y, $bounds));

        return [$left, $top, max(\array_map(static fn ($rect): float => $rect->x + $rect->width, $bounds)) - $left, max(\array_map(static fn ($rect): float => $rect->y + $rect->height, $bounds)) - $top];
    }
}
