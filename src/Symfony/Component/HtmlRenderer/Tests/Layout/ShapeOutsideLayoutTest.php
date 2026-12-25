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
use Symfony\Component\HtmlRenderer\Layout\FlowGeometry;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ShapeOutsideLayoutTest extends TestCase
{
    public function testCircleUsesEachContinuousTextBandAndKeepsTheFloatBox()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body{margin:0;width:192px;font:16px/16px monospace}p{margin:0}#float{float:left;width:96px;height:96px;shape-outside:circle()}</style><div id="float"></div><p id="text">'.str_repeat('ab cd ef gh ij kl mn op qr st uv wx yz ', 4).'</p>');
        $source = $document->saveHtml();
        $owner = $document->getElementById('float');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(192, 300));
        $lines = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        foreach ([48 + sqrt(48 ** 2 - 32 ** 2), 48 + sqrt(48 ** 2 - 16 ** 2), 96.0, 96.0, 48 + sqrt(48 ** 2 - 16 ** 2), 48 + sqrt(48 ** 2 - 32 ** 2)] as $i => $x) {
            $this->assertSame($x, $lines[$i]['x']);
            $this->assertSame((float) ($i * 16), $lines[$i]['y']);
        }
        $this->assertSame(0.0, $lines[6]['x']);
        $this->assertSame(96.0, $result->getBounds($owner)[0]->width);
        $this->assertSame(96.0, $result->getBounds($owner)[0]->height);
        $this->assertSame($document->getElementById('text'), $result->getElementAt($lines[0]['x'] + 1, 8));
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($owner, $document->getElementById('float'));
    }

    public function testFloatPlacementAndClearStillUseTheMarginBox()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body{margin:0;width:192px;font:16px/16px monospace}p{margin:0}</style><div id="first" style="float:left;width:96px;height:96px;shape-outside:inset(0 100% 0 0)"></div><div id="second" style="float:left;width:32px;height:16px"></div><p>ab cd ef</p><p id="clear" style="clear:both">after</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(192, 300));
        $this->assertSame(96.0, $result->getBounds($document->getElementById('second'))[0]->x);
        $this->assertSame(96.0, $result->getBounds($document->getElementById('clear'))[0]->y);
        $lines = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(128.0, $lines[0]['x']);
    }

    public function testEscapingShapeRetainsItsCoordinatesAndSourceOwner()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body{margin:0;width:224px;font:16px/16px monospace}p{margin:0}</style><section style="margin-left:16px;margin-top:32px"><div id="float" style="float:left;width:96px;height:96px;shape-outside:circle()"></div></section><p>ab cd ef gh ij kl mn op qr st uv wx yz</p>');
        $source = $document->saveHtml();
        $owner = $document->getElementById('float');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(224, 300));
        $bounds = $result->getBounds($owner)[0];
        $lines = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(16.0, $bounds->x);
        $this->assertSame(32.0, $bounds->y);
        $this->assertSame($bounds->x + 48 + sqrt(48 ** 2 - 32 ** 2), $lines[0]['x']);
        $this->assertSame($bounds->y, $lines[0]['y']);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($owner, $document->getElementById('float'));
    }

    public function testFormattingRootAvoidsTheBoxEvenWhenTheShapeIsEmpty()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body{margin:0;width:192px;font:16px/16px monospace}</style><div style="float:left;width:96px;height:96px;shape-outside:inset(0 100% 0 0)"></div><div id="root" style="display:flow-root;width:64px">text</div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(192, 300));
        $this->assertSame(96.0, $result->getBounds($document->getElementById('root'))[0]->x);
        $this->assertSame(0.0, $result->getBounds($document->getElementById('root'))[0]->y);
    }

    public function testFractionalShapeGeometryIsIndependentOfDeviceCells()
    {
        $shape = FloatShapeGeometry::resolve(FloatShapeParser::parse('circle(1.25px)'), new Rect(0.0, 0.0, 2.5, 2.5), static fn (string $value, float $base, bool $vertical): float => (float) $value, 0.0);
        $distance = sqrt(1.25 ** 2 - .5 ** 2);
        $this->assertEqualsWithDelta([1.25 - $distance, 1.25 + $distance], $shape->interval(.25, .75), 1.0E-14);
        $floats = [['side' => 'left', 'bounds' => new Rect(10.125, 20.25, 2.5, 2.5), 'shape' => $shape, 'shape-gap' => 0.0, 'shape-quantize' => static fn (float $value): float => $value]];
        $this->assertSame([12.625, 7.5], FlowGeometry::interval($floats, 10.125, 20.5, 10.0, .5));
        [$left, $room] = FlowGeometry::interval($floats, 10.125, 20.5, 10.0, .5, true);
        $this->assertEqualsWithDelta(10.125 + 1.25 + $distance, $left, 1.0E-14);
        $this->assertEqualsWithDelta(10.0 - (1.25 + $distance), $room, 1.0E-14);
    }

    public function testRightPolygonAndEmptyInsetPreserveTextAndBoxQueries()
    {
        $length = static fn (string $value, float $base, bool $vertical): float => str_ends_with($value, '%') ? (float) $value / 100 * $base : (float) $value;
        $shape = FloatShapeGeometry::resolve(FloatShapeParser::parse('polygon(100% 0,100% 100%,0 100%)'), new Rect(0.0, 0.0, 96.0, 96.0), $length, 0.0);
        $entry = ['side' => 'right', 'bounds' => new Rect(96.0, 0.0, 96.0, 96.0), 'shape' => $shape, 'shape-gap' => 0.0, 'shape-quantize' => static fn (float $value): float => $value];
        $this->assertSame([0.0, 176.0], FlowGeometry::interval([$entry], 0.0, 0.0, 192.0, 16.0, true));
        $this->assertSame([0.0, 96.0], FlowGeometry::interval([$entry], 0.0, 0.0, 192.0, 16.0));
        $this->assertSame([0.0, 96.0], FlowGeometry::interval([$entry], 0.0, 80.0, 192.0, 16.0, true));
        $entry['side'] = 'left';
        $entry['shape'] = FloatShapeGeometry::resolve(FloatShapeParser::parse('inset(0 100% 0 0)'), new Rect(0.0, 0.0, 96.0, 96.0), $length, 0.0);
        $this->assertSame([0.0, 192.0], FlowGeometry::interval([$entry], 0.0, 0.0, 192.0, 16.0, true));
    }

    public function testSmallPolygonEdgesDoNotBecomeHorizontalByTolerance()
    {
        $shape = FloatShapeGeometry::resolve(FloatShapeParser::parse('polygon(0 0,2px .0000002px,0 .0000002px)'), new Rect(0.0, 0.0, 2.0, .0000002), static fn (string $value, float $base, bool $vertical): float => (float) $value, 0.0);
        $this->assertSame([0.0, .5], $shape->interval(0.0, .00000005));
    }

    public function testShapeOutsideItsMarginBoxDoesNotRetainTheDeviceGap()
    {
        $shape = FloatShapeGeometry::resolve(FloatShapeParser::parse('circle(1.25px at -10px 50%)'), new Rect(0.0, 0.0, 2.5, 2.5), static fn (string $value, float $base, bool $vertical): float => (float) $value, 0.0);
        $entry = ['side' => 'left', 'bounds' => new Rect(0.0, 0.0, 3.0, 2.5), 'shape' => $shape, 'shape-gap' => .5, 'shape-quantize' => static fn (float $value): float => $value];
        $this->assertSame([0.0, 10.0], FlowGeometry::interval([$entry], 0.0, .25, 10.0, .5, true));
        $this->assertSame([3.0, 7.0], FlowGeometry::interval([$entry], 0.0, .25, 10.0, .5));
    }
}
