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
use Symfony\Component\HtmlRenderer\Css\FloatShapeParser;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\FloatShapeGeometry;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ShapeMarginGeometryTest extends TestCase
{
    public function testPolygonMarginIsCircularRatherThanSquareExpansion()
    {
        $shape = $this->shape('polygon(100% 0,100% 100%,0 100%)', 48, 48, 8);
        $offset = 8 * sqrt(2);
        $this->assertEqualsWithDelta([32 - $offset, 56], $shape->interval(0, 16), 1e-13);
        $this->assertEqualsWithDelta([16 - $offset, 56], $shape->interval(16, 32), 1e-13);
        $this->assertSame([-8.0, 56.0], $shape->interval(32, 48));
        $mirror = $this->shape('polygon(0 0,100% 100%,0 100%)', 48, 48, 8);
        $this->assertEqualsWithDelta([-8, 16 + $offset], $mirror->interval(0, 16), 1e-13);
    }

    public function testPublicTriangleKeepsSourceAndContinuousFractionalEdges()
    {
        $html = '<!doctype html><style>body{margin:0;width:128px;font:16px/16px monospace}#float{float:right;width:48px;height:48px;shape-outside:polygon(100% 0,100% 100%,0 100%);shape-margin:8px}p{margin:0;text-align:right}</style><div id="float"></div><p>X</p><p>X</p><p>X</p>';
        $document = \Dom\HTMLDocument::createFromString($html);
        $source = $document->saveHtml();
        $owner = $document->getElementById('float');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(128, 200));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        foreach ([16 + 8 * sqrt(2), 32 + 8 * sqrt(2), 48.0] as $i => $edge) {
            $this->assertEqualsWithDelta($edge, 128 - $text[$i]['x'] - $text[$i]['width'], 1e-13);
            $this->assertSame($i * 16.0, $text[$i]['y']);
        }
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($owner, $document->getElementById('float'));
    }

    public function testEllipseMarginRetainsTheMeasuredChromiumRadiusExpansion()
    {
        $shape = $this->shape('ellipse(24px 12px at 0 50%)', 48, 64, 8);
        $this->assertEqualsWithDelta([-19.2, 19.2], $shape->interval(0, 16), 1e-13);
        $this->assertSame([-32.0, 32.0], $shape->interval(16, 32));
        $flat = $this->shape('ellipse(40px 4px at 0 50%)', 48, 64, 8);
        $this->assertNull($flat->interval(0, 16));
        $this->assertSame([-48.0, 48.0], $flat->interval(16, 32));
    }

    public function testFractionalEllipseControlsDiscriminateAgainstCircularParallelCurves()
    {
        $fixture = json_decode(file_get_contents(__DIR__.'/../Fixtures/shape-ellipse-margin-chrome.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($fixture['cases'] as $case) {
            $shape = $this->shape('ellipse('.$case['a'].'px '.$case['b'].'px at 0 50%)', 96, 96, $case['grow']);
            $span = $shape->interval($case['from'], $case['to']);
            $this->assertNotNull($span, $case['name']);
            $this->assertEqualsWithDelta($case['x'], $span[1], $fixture['tolerance'], $case['name']);
        }
    }

    public function testConcaveCornersUseDisksAndWindingDoesNotChangeTheContour()
    {
        $shape = $this->shape('polygon(0 0,100% 0,50% 50%,100% 100%,0 100%)', 48, 48, 8);
        $this->assertEqualsWithDelta(32 + 8 * sqrt(2), $shape->interval(16, 32)[1], 1e-13);
        $reverse = $this->shape('polygon(0 100%,100% 100%,50% 50%,100% 0,0 0)', 48, 48, 8);
        $this->assertEqualsWithDelta($shape->interval(16, 32), $reverse->interval(16, 32), 1e-13);
    }

    public function testDegeneratePolygonsDoNotAcquireAnAreaFromTheMargin()
    {
        foreach (['polygon(50% 50%,50% 50%,50% 50%)', 'polygon(0 0,100% 100%,0 0)'] as $value) {
            $shape = $this->shape($value, 48, 48, 8);
            $this->assertNull($shape->interval(0, 48));
        }
        $this->assertNull($this->shape('ellipse(0 12px)', 48, 48, 0)->interval(0, 48));
    }

    public function testFractionalCapsulesKeepTheirContinuousCoordinates()
    {
        $shape = $this->shape('polygon(0 0,100% 100%,0 100%)', 2.5, 2.5, .125);
        $this->assertEqualsWithDelta([-.125, 1.25 + .125 * sqrt(2)], $shape->interval(.5, 1.25), 1e-14);
    }

    public function testUnrepresentableExtremeOffsetsUseTheExistingBoxFallback()
    {
        $shape = $this->shape('polygon(-1e308px 0,1e308px 0,0 1px)', 1, 1, 8);
        $floats = [['side' => 'left', 'bounds' => new Rect(0, 0, 1, 1), 'shape' => $shape, 'shape-gap' => 0.0, 'shape-quantize' => static fn (float $distance): float => $distance]];
        $this->assertSame([1.0, 9.0], \Symfony\Component\HtmlRenderer\Layout\FlowGeometry::interval($floats, 0, 0, 10, .5, true));
    }

    public function testZeroRadiusMarginGrowsAfterTheExistingRadiusClamp()
    {
        $ellipse = $this->shape('ellipse(0 12px at 0 50%)', 48, 64, 8);
        $this->assertEqualsWithDelta([-4.8, 4.8], $ellipse->interval(0, 16), 1e-13);
        $this->assertSame([-8.0, 8.0], $ellipse->interval(16, 32));
        foreach (['circle(0 at 50% 50%)', 'ellipse(0 0 at 50% 50%)'] as $value) {
            $shape = $this->shape($value, 48, 64, 8);
            $this->assertNull($shape->interval(0, 16));
            $this->assertSame([16.0, 32.0], $shape->interval(16, 32));
        }
    }

    public function testTransparentImageDoesNotGainPixelsFromItsMargin()
    {
        if (!\function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('GD is not installed.');
        }
        $resource = \Symfony\Component\HtmlRenderer\Resource\ImageResource::fromString(file_get_contents(__DIR__.'/../Fixtures/shape-quarters.png'));
        $alpha = \Symfony\Component\HtmlRenderer\Resource\ImageAlpha::fromImage($resource, 1.0);
        $shape = FloatShapeGeometry::image($alpha, new Rect(0, 0, 32, 32), 8);
        $this->assertNull($shape->interval(-8, 48));
    }

    public function testHugeFiniteGrowthStaysBoundedByTheFloatQuery()
    {
        foreach (['polygon(0 0,1px .1px,0 1px)', 'polygon(0 0,.1px 1px,1px 0)', 'ellipse(1px 1px)'] as $value) {
            $shape = $this->shape($value, 1, 1, 1.0e308);
            $span = $shape->interval(0, .5);
            $this->assertFalse(is_nan($span[0]));
            $this->assertFalse(is_nan($span[1]));
            $floats = [['side' => 'left', 'bounds' => new Rect(0, 0, 1, 1), 'shape' => $shape, 'shape-gap' => 0.0, 'shape-quantize' => static fn (float $distance): float => $distance]];
            $this->assertSame([1.0, 9.0], \Symfony\Component\HtmlRenderer\Layout\FlowGeometry::interval($floats, 0, 0, 10, .5, true));
        }
    }

    private function shape(string $value, float $width, float $height, float $grow): ?FloatShapeGeometry
    {
        return FloatShapeGeometry::resolve(FloatShapeParser::parse($value), new Rect(0, 0, $width, $height), static fn (string $v, float $base, bool $vertical): float => str_ends_with($v, '%') ? (float) $v / 100 * $base : (float) $v, $grow);
    }
}
