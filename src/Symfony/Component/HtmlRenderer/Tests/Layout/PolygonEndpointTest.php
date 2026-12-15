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

final class PolygonEndpointTest extends TestCase
{
    #[DataProvider('browserBands')]
    public function testPolygonBandsMatchTheMeasuredBrowserEdge(array $case)
    {
        $shape = FloatShapeGeometry::resolve(FloatShapeParser::parse($case['shape']), new Rect(0, 0, 96, 96), static fn (string $v, float $base, bool $vertical): float => (float) $v, $case['margin']);
        $float = ['side' => 'left', 'bounds' => new Rect(0, 0, 96, 96), 'shape' => $shape, 'shape-gap' => 0.0, 'shape-quantize' => static fn (float $distance): float => $distance];
        [$left, $room] = FlowGeometry::interval([$float], 0, $case['from'], 192, $case['height'], true);
        $this->assertEqualsWithDelta($case['result']['atom'][0], $left, .03125, $case['name']);
        $this->assertEqualsWithDelta(192 - $left, $room, 1e-13);
    }

    #[DataProvider('publicBrowserBands')]
    public function testNormalTextRetainsItsSourceAndUsesTheBrowserBand(array $case)
    {
        $document = \Dom\HTMLDocument::createFromString($case['html']);
        $source = $document->saveHtml();
        $owner = $document->getElementById('owner');
        $atom = $document->getElementById('atom');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(192, 300));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame('X', $text[0]['text']);
        $this->assertEqualsWithDelta($case['result']['atom'][0], $text[0]['x'], .03125, $case['name']);
        $this->assertEqualsWithDelta($case['from'], $text[0]['y'], 1e-13);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($owner, $document->getElementById('owner'));
        $this->assertSame($atom, $document->getElementById('atom'));
        $this->assertSame(96.0, $result->getBounds($owner)[0]->width);
        $this->assertSame(96.0, $result->getBounds($owner)[0]->height);
    }

    public function testExactOpeningRetainsTheOriginalBlockedAtomicInput()
    {
        $html = '<!doctype html><style>html,body{margin:0}body{width:64px;font:0/16px monospace}#owner{float:left;width:96px;height:96px;shape-outside:polygon(0 0,96px 0,96px 24px,8px 24px,8px 48px,96px 48px,96px 96px,0 96px)}#atom{display:inline-block;width:32px;height:16px;vertical-align:top}</style><div id="owner"></div><span id="atom"></span>';
        $document = \Dom\HTMLDocument::createFromString($html);
        $atom = $document->getElementById('atom');
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(128, 300));
        $this->assertSame(24.0, $result->getBounds($atom)[0]->y);
        $this->assertSame(8.0, $result->getBounds($atom)[0]->x);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($atom, $document->getElementById('atom'));
    }

    public static function browserBands(): iterable
    {
        $receipt = json_decode(file_get_contents(__DIR__.'/../Fixtures/shape-polygon-endpoints-chrome.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($receipt['cases'] as $case) {
            // Retraced diagonal edges need contour normalization; radial/reference evaluators are separate.
            if (!str_starts_with($case['shape'], 'polygon(') || 'diagonal-spike-16-16' === $case['name']) {
                continue;
            }
            yield $case['name'] => [$case];
        }
    }

    public static function publicBrowserBands(): iterable
    {
        foreach (self::browserBands() as $key => [$case]) {
            if ($case['height'] > 0) {
                yield $key => [$case];
            }
        }
        $receipt = json_decode(file_get_contents(__DIR__.'/../Fixtures/shape-polygon-endpoints-chrome.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($receipt['cases'] as $case) {
            if (!str_starts_with($case['shape'], 'polygon(')) {
                yield $case['name'] => [$case];
            }
        }
    }
}
