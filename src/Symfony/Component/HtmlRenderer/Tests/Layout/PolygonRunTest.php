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
use Symfony\Component\HtmlRenderer\Css\FloatShapeParser;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\FloatShapeGeometry;
use Symfony\Component\HtmlRenderer\Layout\FlowGeometry;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class PolygonRunTest extends TestCase
{
    #[DataProvider('browserBands')]
    public function testLocalRunsMatchMeasuredBrowserBands(array $case)
    {
        $shape = FloatShapeGeometry::resolve(FloatShapeParser::parse($case['shape']), new Rect(0, 0, 96, 96), static fn (string $v, float $base, bool $vertical): float => (float) $v, $case['margin']);
        $this->assertNotNull($shape);
        $float = ['side' => 'left', 'bounds' => new Rect(0, 0, 96, 96), 'shape' => $shape, 'shape-gap' => 0.0, 'shape-quantize' => static fn (float $distance): float => $distance];
        [$left, $room] = FlowGeometry::interval([$float], 0, $case['from'], 192, $case['height'], true);
        $this->assertEqualsWithDelta($case['result']['atom'][0], $left, .03125, $case['name']);
        $this->assertSame(192.0 - $left, $room);
    }

    public function testRetracedTextRetainsSourceOwnersAndFlow()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0}body{width:192px;font:16px/16px monospace}#owner{float:left;width:96px;height:96px;shape-outside:polygon(0 0,8px 0,8px 16px,96px 24px,8px 16px,8px 96px,0 96px)}#before{height:16px}</style><div id="owner"></div><div id="before"></div><span id="text">X</span>');
        $source = $document->saveHtml();
        $owner = $document->getElementById('owner');
        $text = $document->getElementById('text');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(192, 300));
        $ops = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && 'X' === $op['text']));
        $this->assertCount(1, $ops);
        $this->assertSame(8.0, $ops[0]['x']);
        $this->assertSame(16.0, $ops[0]['y']);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($owner, $document->getElementById('owner'));
        $this->assertSame($text, $document->getElementById('text'));
        $this->assertSame(96.0, $result->getBounds($owner)[0]->width);
    }

    public function testQueryQuotaChargesThePreparedRunsBeforeWork()
    {
        $shape = FloatShapeGeometry::resolve(FloatShapeParser::parse('polygon(0 0,8px 0,8px 16px,96px 24px,8px 16px,8px 96px,0 96px)'), new Rect(0, 0, 96, 96), static fn (string $v, float $base, bool $vertical): float => (float) $v, 0);
        $work = 4;
        $this->assertNull($shape->interval(16, 32, $work));
        $this->assertSame(-1, $work);
        $work = 6;
        $this->assertSame([0.0, 8.0], $shape->interval(16, 32, $work));
        $this->assertSame(0, $work);
    }

    public function testUncertainTinyTurnsKeepTheirOriginalQueries()
    {
        $shape = FloatShapeGeometry::resolve(FloatShapeParser::parse('polygon(0 0,8e-200px 0,8e-200px 16e-200px,96e-200px 24e-200px,8e-200px 16e-200px,8e-200px 96e-200px,0 96e-200px)'), new Rect(0, 0, 96, 96), static fn (string $v, float $base, bool $vertical): float => (float) $v, 0);
        $work = 7;
        $this->assertNull($shape->interval(16e-200, 32e-200, $work));
        $this->assertSame(-1, $work);
        $work = 8;
        $this->assertSame([0.0, 96e-200], $shape->interval(16e-200, 32e-200, $work));
        $this->assertSame(0, $work);
    }

    public function testNonfiniteTurnArithmeticKeepsTheOriginalPointBudget()
    {
        $shape = FloatShapeGeometry::resolve(FloatShapeParser::parse('polygon(-1e308px -1e308px,1e308px 0,0 1e308px,8px 16px)'), new Rect(0, 0, 96, 96), static fn (string $v, float $base, bool $vertical): float => (float) $v, 0);
        $work = 4;
        $this->assertNull($shape->interval(-1e308, -1e308, $work));
        $this->assertSame(-1, $work);
        $work = 5;
        $this->assertNull($shape->interval(-1e308, -1e308, $work));
        $this->assertSame(0, $work);
    }

    public function testLargestParsedCoincidentPolygonHasNoMarginOrigin()
    {
        $input = 'polygon('.implode(',', array_fill(0, 16382, '0 0')).')';
        $this->assertSame(65536, \strlen($input));
        $parsed = FloatShapeParser::parse($input);
        $this->assertCount(32764, $parsed['values']);
        foreach ([0.0, 8.0] as $margin) {
            $shape = FloatShapeGeometry::resolve($parsed, new Rect(0, 0, 96, 96), static fn (string $v, float $base, bool $vertical): float => (float) $v, $margin);
            $this->assertNotNull($shape);
            $work = 1;
            $this->assertNull($shape->interval(0, 16, $work));
            $this->assertSame(0, $work);
        }
    }

    public static function browserBands(): iterable
    {
        $receipt = json_decode(file_get_contents(__DIR__.'/../Fixtures/shape-polygon-runs-chrome.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($receipt['cases'] as $case) {
            yield $case['name'] => [$case];
        }
    }
}
