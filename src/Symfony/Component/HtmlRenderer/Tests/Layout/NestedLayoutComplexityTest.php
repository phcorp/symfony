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
     * are sized again for: each level sized its columns, and placed such items, again for each level around it.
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

    public static function ratioLevels(): iterable
    {
        yield 'beside items of an aspect ratio' => [static fn (int $i): array => ['<div style="display:grid;grid-template-columns:1fr 1fr"><div style="aspect-ratio:2"></div><div>', '</div></div>'], [392.0, 0.0, 8.0]];
        yield 'in columns sized by such items' => [static fn (int $i): array => ['<div style="display:grid;grid-template-columns:auto auto"><div style="aspect-ratio:1"></div><div>x', '</div></div>'], [1040.0, 1024.0, 8.0]];
        yield 'in such items' => [static fn (int $i): array => ['<div style="display:grid;grid-template-columns:auto 1fr"><div style="aspect-ratio:1;align-self:stretch">', '</div><div style="height:50px"></div></div>'], [0.0, 0.0, 50.0]];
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
            $kept[] = array_sum(array_map(\count(...), new \ReflectionProperty(BoxBuilder::class, 'nearestAnchors')->getValue($builder)));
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
            $levels = array_map(ElementDefaults::listLevel(...), iterator_to_array($document->getElementsByTagName('ul'), false));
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
            $this->assertSame([[512.0, 16.0, 8.0, 16.0]], array_map(static fn ($bounds): array => [$bounds->x, $bounds->y, $bounds->width, $bounds->height], $result->getBounds($span)));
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
    private function render(\Closure $level, string $style = '', ?string $userAgentStylesheet = null, array $around = ['', ''], int $depth = 32, ?LayoutMetricsInterface $metrics = null): RenderingResult
    {
        $html = '<style>html,body{margin:0;font:16px/16px monospace}'.$style.'</style>'.$around[0];
        for ($i = 0; $i < $depth; ++$i) {
            $html .= $level($i)[0];
        }
        $html .= '<p id="leaf" style="margin:0">z</p>';
        for ($i = $depth - 1; $i >= 0; --$i) {
            $html .= $level($i)[1];
        }

        return new HtmlRenderer()->render($html.$around[1], new RenderingContext(400, 200, null, null, $metrics, new FontStyle('monospace', 16, 16), [], $userAgentStylesheet));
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
        $left = min(array_map(static fn ($rect): float => $rect->x, $bounds));
        $top = min(array_map(static fn ($rect): float => $rect->y, $bounds));

        return [$left, $top, max(array_map(static fn ($rect): float => $rect->x + $rect->width, $bounds)) - $left, max(array_map(static fn ($rect): float => $rect->y + $rect->height, $bounds)) - $top];
    }
}
