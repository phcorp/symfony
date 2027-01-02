<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Paint;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class OutlinePaintingTest extends TestCase
{
    public function testResolvedOutlineGeometryIsSeparateFromCssValues()
    {
        $result = (new HtmlRenderer())->render('<div style="outline:0.125px solid red;outline-offset:-0.375px">A</div>', new RenderingContext(100, 100, null, null, null, null, [], ''));
        $pending = [$result->getLayout()];
        while ($pending) {
            $fragment = array_pop($pending);
            foreach ($fragment->style as $property => $value) {
                $this->assertIsString($value, $property);
            }
            array_push($pending, ...$fragment->children);
        }
        $outline = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'border' === $operation['type']))[0];
        // Like Chrome's, the width of .125px and the offset of -.375px are one pixel
        $this->assertSame(1.0, $outline['thickness']);
        $this->assertSame(0.0, $outline['x']);
    }

    public function testFractionalOutlineDoesNotChangeLayoutAndPaintsOutsideOwnClip()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="a" style="width:20.5px;height:10.25px;overflow:hidden;outline:1.5px dashed red;outline-offset:2.25px">A</div>');
        $element = $document->getElementById('a');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(100, 100, null, null, null, null, [], ''));
        $bounds = $result->getBounds($element)[0];
        $this->assertSame(20.5, $bounds->width);
        $this->assertSame(10.25, $bounds->height);
        $outlines = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'border' === $op['type']));
        $this->assertCount(1, $outlines);
        // Like Chrome's, the width of 1.5px is 1px and the offset of 2.25px is 2px
        $this->assertSame(-3.0, $outlines[0]['x']);
        $this->assertSame(26.5, $outlines[0]['width']);
        $this->assertSame(1.0, $outlines[0]['thickness']);
        $this->assertSame('dashed', $outlines[0]['style']);
    }

    public function testOutlineOfAnInlineBoxThatPassesOnAllItHoldsSurroundsItsClientRect()
    {
        // Like Chrome, in quirks mode, an inline box whose only content is a box it passes on to the top or bottom of the
        // line keeps its content area, which its outline surrounds, in a line with or without a strut
        foreach (['<!doctype html public "-//W3C//DTD HTML 3.2//EN">'] as $doctype) {
            foreach (['<span><span style="vertical-align:top">x</span></span>', '<span><b><span style="vertical-align:bottom;font-size:30px">x</span></b></span>', 'a<span><b><span style="vertical-align:top">x</span></b></span>'] as $inner) {
                $document = \Dom\HTMLDocument::createFromString($doctype.'<body style="margin:8px"><table><tr><td>'.preg_replace('/<span>/', '<span id="a" style="outline:2px solid red">', $inner, 1).'</td></tr></table>', \LIBXML_NOERROR);
                $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100));
                $rects = $result->getBounds($document->getElementById('a'));
                $this->assertCount(1, $rects);
                $this->assertGreaterThan(0.0, $rects[0]->height);
                $outlines = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'border' === $op['type']));
                $this->assertCount(1, $outlines);
                $this->assertEqualsWithDelta([$rects[0]->y - 2.0, $rects[0]->height + 4.0], [$outlines[0]['y'], $outlines[0]['height']], 1e-6, $doctype.$inner);
            }
        }
    }

    public function testInlineBoxPaintsItsBackgroundAndOutlineOverItsContentArea()
    {
        // Like Chrome, which paints them over its client rect, not over its line height
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p style="line-height:30px">aa <span id="o" style="outline:1px solid red">bb cc</span> dd <span id="b" style="background:yellow">ee</span></p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100));
        [$outline] = self::rectangles($result, 'border');
        [$background] = self::rectangles($result, 'rectangle');
        $this->assertSame(self::inflated($result->getBounds($document->getElementById('o'))[0], 1.0), $outline);
        $rect = $result->getBounds($document->getElementById('b'))[0];
        $this->assertLessThan(30.0, $rect->height);
        $this->assertSame([$rect->x, $rect->y, $rect->width, $rect->height], $background);
    }

    #[DataProvider('provideBlockEdges')]
    public function testInlineBoxPaintsItsBordersOverItsContentAreaWithOrWithoutBackground(string $style)
    {
        // Like Chrome, which paints the borders of an inline box around its client rect whether it paints a background or
        // not, not over its line height
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p style="line-height:40px">aa <span id="b" style="'.$style.'">bb</span> cc</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100));
        $rect = $result->getBounds($document->getElementById('b'))[0];
        $this->assertLessThan(40.0, $rect->height);
        $this->assertSame([[$rect->x, $rect->y, $rect->width, $rect->height]], self::rectangles($result, 'border'));
    }

    public static function provideBlockEdges(): iterable
    {
        foreach (['' => '', ' and a background' => ';background:yellow'] as $label => $background) {
            yield 'top'.$label => ['border-top:2px solid red'.$background];
            yield 'bottom'.$label => ['border-bottom:2px solid red'.$background];
            yield 'top and bottom'.$label => ['border-top:2px solid red;border-bottom:2px solid red'.$background];
            yield 'top and padding'.$label => ['border-top:2px solid red;padding-top:3px'.$background];
        }
    }

    /**
     * @param list<string> $atomics The ids of the atomic inlines the outline of #o spans with its own box
     */
    #[DataProvider('provideAtomicInlines')]
    public function testOutlineOfAnInlineBoxSpansTheAtomicInlinesInIt(string $html, array $atomics)
    {
        // Like Chrome's: over the boxes of the atomic inlines in it, through the inline boxes in it, but not over the
        // content areas of these inline boxes, nor over the floats and positioned boxes in it
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>x '.$html.' y</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(300, 200));
        $rects = $result->getBounds($document->getElementById('o'));
        foreach ($atomics as $id) {
            $rects = [...$rects, ...$result->getBounds($document->getElementById($id))];
        }
        $left = min(\array_map(static fn ($rect): float => $rect->x, $rects));
        $top = min(\array_map(static fn ($rect): float => $rect->y, $rects));
        $right = max(\array_map(static fn ($rect): float => $rect->x + $rect->width, $rects));
        $bottom = max(\array_map(static fn ($rect): float => $rect->y + $rect->height, $rects));
        $this->assertSame([self::inflated(new Rect($left, $top, $right - $left, $bottom - $top), 1.0)], self::rectangles($result, 'border', '#ff0000'));
    }

    public static function provideAtomicInlines(): iterable
    {
        $box = static fn (string $id, string $style): string => \sprintf('<span id="%s" style="display:inline-block;width:20px;height:50px;%s"></span>', $id, $style);
        yield 'on the baseline' => ['<span id="o" style="outline:1px solid red">a'.$box('i', '').'b</span>', ['i']];
        yield 'aligned with the top of the line' => ['<span id="o" style="outline:1px solid red">a'.$box('i', 'vertical-align:top').'b</span>', ['i']];
        yield 'alone' => ['<span id="o" style="outline:1px solid red">'.$box('i', 'vertical-align:top').'</span>', ['i']];
        yield 'in an inline box' => ['<span id="o" style="outline:1px solid red">a<span>b'.$box('i', 'vertical-align:top').'</span>c</span>', ['i']];
        yield 'above the line' => ['<span id="o" style="outline:1px solid red">a'.$box('i', 'margin-top:-30px').'b</span>', ['i']];
        yield 'relatively positioned' => ['<span id="o" style="outline:1px solid red">a'.$box('i', 'position:relative;top:30px').'b</span>', ['i']];
        yield 'an image' => ['<span id="o" style="outline:1px solid red">a<img id="i" style="width:20px;height:50px;vertical-align:bottom">b</span>', ['i']];
        yield 'a larger font' => ['<span id="o" style="outline:1px solid red">a<span style="font-size:40px;border:1px solid blue">B</span>c</span>', []];
        yield 'positioned' => ['<span id="o" style="outline:1px solid red">a<span style="position:absolute;width:20px;height:50px"></span>b</span>', []];
    }

    public function testEmptyInlineBoxWithoutAreaHasNoOutline()
    {
        // Like Chrome, which paints the outline of an empty inline box on a line of text, as tall as its font and not wide,
        // but none for one on an empty line, or without an area
        foreach (['<div><span style="outline:2px solid red;outline-offset:3px"></span></div>', '<div>x <span style="outline:2px solid red;font-size:0"></span> y</div>', '<div><span style="outline:2px solid red"><span style="position:absolute;width:10px;height:10px"></span></span></div>'] as $html) {
            $result = (new HtmlRenderer())->render('<!doctype html>'.$html, new RenderingContext(200, 100));
            $this->assertSame([], self::rectangles($result, 'border'), $html);
        }
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div>x <span id="o" style="outline:1px solid red"></span> y</div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100));
        $rect = $result->getBounds($document->getElementById('o'))[0];
        $this->assertSame(0.0, $rect->width);
        $this->assertSame([self::inflated($rect, 1.0)], self::rectangles($result, 'border'));
    }

    public function testOutlineOfAnInlineBoxGoesOnceAroundItsPartsOnALineAndAroundTheFloatsInIt()
    {
        // Like Chrome 159, whose screenshots show one ring around "xx yy", which the float cuts into two parts, and one
        // around the border box of the float, not its margin box, moved out by the outline offset: at x 5 and 6 for a float
        // whose border box starts at x 10, with a width of 2px and an offset of 3px
        foreach (['2px solid red' => 2.0, '2px solid red;outline-offset:3px' => 5.0] as $outline => $by) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><body style="margin:0"><div style="width:200px">aa <span id="s" style="outline:'.$outline.'">xx <span id="f" style="float:left;width:30px;height:30px;margin:5px;border:2px solid green"></span>yy</span></div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(300, 100));
            $span = $result->getBounds($document->getElementById('s'));
            $this->assertCount(1, $span);
            $this->assertSame([self::inflated($span[0], $by), self::inflated($result->getBounds($document->getElementById('f'))[0], $by)], self::rectangles($result, 'border', '#ff0000'), $outline);
        }
    }

    public function testPartsOfAnInlineBoxThatTouchOnALineHaveOneOutlineWithAnOffsetThatMovesItIn()
    {
        // Like Chrome 159, whose screenshots show one ring, without a seam between them, around the two parts of "xx yy"
        // that an empty float cuts, for an auto outline and for an offset of -3px
        foreach (['auto red' => 1.0, '2px solid red;outline-offset:-3px' => -1.0] as $outline => $by) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><body style="margin:0"><div style="width:200px">aa <span id="s" style="outline:'.$outline.'">xx <span style="float:left;width:10px;height:10px"></span>yy</span></div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(300, 100));
            $span = $result->getBounds($document->getElementById('s'));
            $this->assertCount(1, $span);
            $this->assertContains(self::inflated($span[0], $by), self::rectangles($result, 'border', '#ff0000'), $outline);
            $this->assertCount(2, self::rectangles($result, 'border', '#ff0000'), $outline);
        }
    }

    public function testAutoOutlineIsARingOfTwoPixelsAcrossTheEdgeWhateverItsWidth()
    {
        // Like Chrome 159, whose screenshots show the ring of an auto outline two pixels wide for widths from 0 to 20px,
        // one pixel out of the box and one in, moved out by the offset, in the outline color or else the text color
        foreach (['outline:auto' => [1.0, '#000000'], 'outline:0 auto red' => [1.0, '#ff0000'], 'outline:20px auto red' => [1.0, '#ff0000'], 'outline:auto;color:green' => [1.0, '#008000'], 'outline:auto;outline-offset:3px' => [4.0, '#000000']] as $style => [$by, $color]) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><body style="margin:0"><div id="a" style="width:40px;height:20px;'.$style.'"></div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(100, 100));
            $outlines = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'border' === $op['type']));
            $this->assertCount(1, $outlines, $style);
            $this->assertSame([self::inflated($result->getBounds($document->getElementById('a'))[0], $by), 2.0, 'solid', $color], [[$outlines[0]['x'], $outlines[0]['y'], $outlines[0]['width'], $outlines[0]['height']], $outlines[0]['thickness'], $outlines[0]['style'], $outlines[0]['color']], $style);
            $this->assertArrayNotHasKey('width-keyword', $outlines[0], $style);
        }
    }

    public function testNegativeOffsetMovesTheOutlineInNoFurtherThanTheMiddleOfTheBox()
    {
        // Like Chrome 159, whose screenshots show a square of 4px for a box of 10px with an outline of 2px moved in by 8px,
        // one of 5px for a box of 11px by 7px, and one of 4px around an empty float in a span with an offset of -3px
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><body style="margin:0"><div style="position:absolute;left:10px;top:10px;width:10px;height:10px;outline:2px solid red;outline-offset:-8px"></div><div style="position:absolute;left:40px;top:10px;width:11px;height:7px;outline:2px solid red;outline-offset:-8px"></div><div style="position:absolute;left:0;top:30px;width:200px">aa <span style="outline:2px solid blue;outline-offset:-3px">xx <span id="f" style="float:left"></span>yy</span></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(300, 100));
        $this->assertSame([[13.0, 13.0, 4.0, 4.0], [43.0, 11.0, 5.0, 5.0]], self::rectangles($result, 'border', '#ff0000'));
        $this->assertContains(self::inflated($result->getBounds($document->getElementById('f'))[0], 2.0), self::rectangles($result, 'border', '#0000ff'));
    }

    public function testAutoRingGoesAroundNoBoxItsOffsetLeavesEmpty()
    {
        // Like Chrome 159, whose screenshots show no ring around an empty float in a span with an auto outline, nor around a
        // box of 20px moved in by 15px, and a ring of 12px around one moved in by 5px
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><body style="margin:0"><div style="position:absolute;left:70px;top:10px;width:20px;height:20px;outline:auto red;outline-offset:-15px"></div><div style="position:absolute;left:110px;top:10px;width:20px;height:20px;outline:auto red;outline-offset:-5px"></div><div style="position:absolute;left:0;top:40px;width:200px">aa <span id="s" style="outline:auto blue">xx <span style="float:left"></span>yy</span></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(300, 100));
        $this->assertSame([[114.0, 14.0, 12.0, 12.0]], self::rectangles($result, 'border', '#ff0000'));
        $this->assertSame([self::inflated($result->getBounds($document->getElementById('s'))[0], 1.0)], self::rectangles($result, 'border', '#0000ff'));
    }

    public function testAutoRingMovesInOverABorderOnEverySideAndRoundsItsCorners()
    {
        // Like Chrome 159, whose screenshots show the ring of an auto outline inside a box with a border of 3px, its outer
        // corners rounded by 4px, the 3px of a focus ring past the line it runs across, or by those of the box moved out
        // by the offset when they are larger
        $operations = static function (string $style): array {
            $result = (new HtmlRenderer())->render('<!doctype html><body style="margin:0"><div style="position:absolute;left:10px;top:10px;width:20px;height:20px;'.$style.'"></div>', new RenderingContext(100, 100));
            $rings = [];
            foreach ($result->getDisplayList()->getOperations() as $operation) {
                if ('border' === $operation['type'] && '#ff0000' === $operation['color']) {
                    $rings[] = [[$operation['x'], $operation['y'], $operation['width'], $operation['height']], $operation['radii'] ?? null];
                }
            }

            return $rings;
        };
        $corners = static fn (float ...$radii): array => \array_map(static fn (float $radius): array => [$radius, $radius], $radii);
        $this->assertSame([[[10.0, 10.0, 26.0, 26.0], $corners(4, 4, 4, 4)]], $operations('outline:auto red;border:3px solid blue'));
        $this->assertSame([[[9.0, 9.0, 22.0, 22.0], $corners(4, 4, 4, 4)]], $operations('outline:auto red'));
        $this->assertSame([[[9.0, 9.0, 22.0, 22.0], $corners(11, 4, 11, 4)]], $operations('outline:auto red;border-radius:10px 1px'));
        $this->assertSame([[[5.0, 5.0, 30.0, 30.0], $corners(15, 15, 15, 15)]], $operations('outline:auto red;outline-offset:4px;border-radius:10px'));
    }

    /**
     * @return list<array{float, float, float, float}>
     */
    private static function rectangles(RenderingResult $result, string $type, ?string $color = null): array
    {
        $rectangles = [];
        foreach ($result->getDisplayList()->getOperations() as $operation) {
            if ($type === $operation['type'] && (null === $color || $color === $operation['color'])) {
                $rectangles[] = [$operation['x'], $operation['y'], $operation['width'], $operation['height']];
            }
        }

        return $rectangles;
    }

    /**
     * @return array{float, float, float, float}
     */
    private static function inflated(Rect $rect, float $by): array
    {
        return [$rect->x - $by, $rect->y - $by, $rect->width + 2 * $by, $rect->height + 2 * $by];
    }

    public function testEarlyOutlinePaintsAfterFlowAndBeforePositivePositionedContexts()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="owner" style="width:40px;height:40px;outline:5px solid red"><div id="flow">flow</div><div id="positive" style="position:relative;z-index:1">layer</div></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(100, 100));
        $steps = \Symfony\Component\HtmlRenderer\Paint\PaintOrder::build($result->getLayout());
        $events = [];
        foreach ($steps as $step) {
            if ('outline' === $step['type'] || 'content' === $step['type'] && null !== $step['fragment']->text) {
                $events[] = 'outline' === $step['type'] ? 'outline' : $step['fragment']->text;
            }
        }
        $this->assertSame(['flow', 'outline', 'layer'], $events);
    }

    public function testOutlineRetainsAncestorClipAndTransformWithoutItsOwnOverflowClip()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><section style="width:30px;height:30px;overflow:hidden"><div id="a" style="width:20px;height:10px;overflow:hidden;transform:translate(2.5px,1.25px);outline:1px solid blue">A</div></section>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(100, 100));
        $outline = array_values(array_filter(\Symfony\Component\HtmlRenderer\Paint\PaintOrder::build($result->getLayout()), static fn (array $step): bool => 'outline' === $step['type']))[0];
        $this->assertCount(1, $outline['clips']);
        $this->assertSame('section', $outline['clips'][0]['owner']->node->localName);
        $this->assertSame([1.0, 0.0, 0.0, 1.0, 2.5, 1.25], $outline['matrix']);
    }

    public function testShorthandCompetesBeforeCascadeAndResetsOmittedParts()
    {
        $result = (new HtmlRenderer())->render('<style>div {outline:thick dashed red;outline:solid;outline-offset:-0.5px} #off{outline:0 solid red}</style><div>A</div><div id="off">B</div>', new RenderingContext(100, 100));
        $outlines = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'border' === $operation['type']));
        $this->assertCount(1, $outlines);
        $this->assertSame(3.0, $outlines[0]['thickness']);
        $this->assertSame('solid', $outlines[0]['style']);
        $this->assertSame('#000000', $outlines[0]['color']);
    }

    public function testSharedRingGeometryPreservesIntegerDeviceCoordinates()
    {
        for ($width = 1; $width <= 10; ++$width) {
            for ($height = 1; $height <= 10; ++$height) {
                for ($offset = -5; $offset <= 5; ++$offset) {
                    $outer = \Symfony\Component\HtmlRenderer\Paint\OutlineGeometry::outer(new Rect(3, 7, $width, $height), 1, 1, $offset, $offset);
                    // A negative offset moves the outline in no further than the middle of the box
                    $distanceX = max($offset, -intdiv($width, 2)) + 1;
                    $distanceY = max($offset, -intdiv($height, 2)) + 1;
                    $this->assertSame([(float) (3 - $distanceX), (float) (7 - $distanceY), (float) ($width + 2 * $distanceX), (float) ($height + 2 * $distanceY)], [$outer->x, $outer->y, $outer->width, $outer->height]);
                }
            }
        }
    }
}
