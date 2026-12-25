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

final class ShapeFitTest extends TestCase
{
    #[DataProvider('browserCases')]
    public function testBlockedAtomicUsesTheFirstBrowserGridOpportunity(array $case)
    {
        $document = \Dom\HTMLDocument::createFromString($case['html']);
        $source = $document->saveHtml();
        $atom = $document->getElementById('atom');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(128, 300));
        $bounds = $result->getBounds($atom)[0];
        foreach (['x', 'y', 'width', 'height'] as $i => $property) {
            $this->assertEqualsWithDelta($case['result']['atom'][$i], $bounds->$property, .03125, $case['name'].' '.$property);
        }
        $this->assertSame($atom, $document->getElementById('atom'));
        $this->assertSame($source, $document->saveHtml());
    }

    public static function browserCases(): iterable
    {
        $receipt = json_decode(file_get_contents(__DIR__.'/../Fixtures/shape-fit-chrome.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($receipt['cases'] as $case) {
            yield $case['name'] => [$case];
        }
    }

    public function testQueryAdmissionPrecedesComplexShapeWork()
    {
        $shape = $this->shape('circle(50% at 0 0)', 96, 96);
        $floats = $this->floats($shape, 96, 96);
        $work = 2;
        $this->assertSame([0.0, 0.0], FlowGeometry::interval($floats, 0, 0, 64, 16, true, $work));
        $this->assertSame(-1, $work);
        $work = 2;
        $this->assertSame(96.0, FlowGeometry::nextFit($floats, 0, 0, 64, 16, 32, $work));
        $this->assertSame(-1, $work);
        $work = 108;
        $this->assertSame(36.0, FlowGeometry::nextFit($floats, 0, 0, 64, 16, 32, $work));
        $this->assertSame(0, $work);
    }

    public function testNonMonotonicPolygonOpeningIsNotSkipped()
    {
        $shape = $this->shape('polygon(0 0,96px 0,96px 24.25px,8px 24.25px,8px 48px,96px 48px,96px 96px,0 96px)', 96, 96);
        $work = 16777216;
        $this->assertSame(25.0, FlowGeometry::nextFit($this->floats($shape, 96, 96), 0, 0, 64, 16, 32, $work));
        $this->assertGreaterThan(0, $work);
    }

    public function testTallShapeExhaustionKeepsTheExistingRectangle()
    {
        $work = 30;
        $this->assertSame(1.0e9, FlowGeometry::nextFit($this->floats($this->shape('circle(50% at 0 0)', 1.0e9, 1.0e9), 1.0e9, 1.0e9), 0, 0, 64, 16, 32, $work));
        $this->assertSame(-1, $work);
    }

    public function testFutureFloatBoundaryIsTestedBeforeItsOpening()
    {
        $floats = $this->floats($this->shape('circle(50% at 0 0)', 96, 96), 96, 96);
        $floats[] = ['side' => 'right', 'bounds' => new Rect(32, 20, 32, 40)];
        $work = 16777216;
        $this->assertSame(20.0, FlowGeometry::nextFit($floats, 0, 0, 64, 16, 32, $work));
        $this->assertGreaterThan(0, $work);
    }

    public function testPolygonReservationsCoverEdgesAndMarginCaps()
    {
        $shape = $this->shape('polygon(0 0,96px 0,0 96px)', 96, 96);
        $work = 3;
        $this->assertNull($shape->interval(0, 16, $work));
        $this->assertSame(-1, $work);
        $work = 4;
        $this->assertSame([0.0, 96.0], $shape->interval(0, 16, $work));
        $this->assertSame(0, $work);
        $shape = FloatShapeGeometry::resolve(FloatShapeParser::parse('polygon(0 0,96px 0,0 96px)'), new Rect(0, 0, 96, 96), static fn (string $v, float $base, bool $vertical): float => (float) $v, 8);
        $work = 18;
        $this->assertNull($shape->interval(0, 16, $work));
        $this->assertSame(-1, $work);
        $work = 19;
        $this->assertNotNull($shape->interval(0, 16, $work));
        $this->assertSame(0, $work);
    }

    public function testImageAdmissionUsesRowsBeforeWalkingAnExtremeMargin()
    {
        if (!\function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('GD is not installed.');
        }
        $image = imagecreatetruecolor(1, 100000);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        ob_start();
        imagepng($image);
        $resource = \Symfony\Component\HtmlRenderer\Resource\ImageResource::fromString(ob_get_clean());
        $alpha = \Symfony\Component\HtmlRenderer\Resource\ImageAlpha::fromImage($resource);
        $shape = FloatShapeGeometry::image($alpha, new Rect(0, 0, 96, 96), 1.0e9);
        $work = 100000;
        $this->assertNull($shape->interval(0, 16, $work));
        $this->assertSame(-1, $work);
        $work = 100001;
        $this->assertNotNull($shape->interval(0, 16, $work));
        $this->assertSame(0, $work);
    }

    public function testImageOpeningBetweenOpaqueBandsIsNotSkipped()
    {
        if (!\function_exists('imagecreatefromstring')) {
            $this->markTestSkipped('GD is not installed.');
        }
        $image = imagecreatetruecolor(1, 96);
        imagesavealpha($image, true);
        imagealphablending($image, false);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagefilledrectangle($image, 0, 24, 0, 47, imagecolorallocatealpha($image, 0, 0, 0, 127));
        ob_start();
        imagepng($image);
        $resource = \Symfony\Component\HtmlRenderer\Resource\ImageResource::fromString(ob_get_clean());
        $alpha = \Symfony\Component\HtmlRenderer\Resource\ImageAlpha::fromImage($resource);
        $work = 16777216;
        $this->assertSame(24.0, FlowGeometry::nextFit($this->floats(FloatShapeGeometry::image($alpha, new Rect(0, 0, 96, 96), 0), 96, 96), 0, 0, 64, 16, 32, $work));
        $this->assertGreaterThan(0, $work);
    }

    public function testZeroRoomTextCanSplitBeforeAWholeAtomicFits()
    {
        $html = '<!doctype html><style>body{margin:0;width:64px;font:16px/16px monospace}#owner{float:left;width:96px;height:96px;shape-outside:polygon(0 0,100% 0,0 100%)}</style><div id="owner"></div><span>A A A</span>';
        $document = \Dom\HTMLDocument::createFromString($html);
        $result = (new HtmlRenderer())->render($document, new RenderingContext(128, 300));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame('A', $text[0]['text']);
        $this->assertGreaterThan(0.0, $text[0]['y']);
        $atomic = \Dom\HTMLDocument::createFromString(str_replace('<span>A A A</span>', '<span id="atom" style="display:inline-block;width:32px;height:16px;vertical-align:top"></span>', $html));
        $result = (new HtmlRenderer())->render($atomic, new RenderingContext(128, 300));
        $this->assertSame(64.0, $result->getBounds($atomic->getElementById('atom'))[0]->y);
        $this->assertLessThan(64.0, $text[0]['y']);
    }

    public function testZeroHeightAndInvalidStepDoNotStartUnboundedSearch()
    {
        $floats = $this->floats($this->shape('circle(50% at 0 0)', 96, 96), 96, 96);
        $work = 30;
        $this->assertSame(96.0, FlowGeometry::nextFit($floats, 0, 0, 64, 0, 32, $work));
        $this->assertSame(30, $work);
        foreach ([0.0, -1.0, \INF, \NAN] as $step) {
            $this->assertSame(96.0, FlowGeometry::nextFit($floats, 0, 0, 64, 16, 32, $work, $this->metrics($step)));
            $this->assertSame(30, $work);
        }
    }

    public function testNestedStepCallbackAndFailureDoNotShareSearchState()
    {
        $html = '<!doctype html><style>body{margin:0;width:64px;font:0/16px monospace}#owner{float:left;width:96px;height:96px;shape-outside:circle(50% at 0 0)}#atom{display:inline-block;width:32px;height:16px;vertical-align:top}</style><div id="owner"></div><span id="atom"></span>';
        $document = \Dom\HTMLDocument::createFromString($html);
        $session = null;
        $nested = null;
        $metrics = $this->metrics(1, static function () use (&$session, &$nested): void {
            $nested = $session->render();
        });
        $context = new RenderingContext(128, 300, null, null, $metrics);
        $session = (new HtmlRenderer())->createSession($document, $context);
        $outer = $session->render();
        $this->assertSame(36.0, $outer->getBounds($document->getElementById('atom'))[0]->y);
        $this->assertSame($outer->getDisplayList()->getOperations(), $nested->getDisplayList()->getOperations());
        $metrics = $this->metrics(1, static function (): void { throw new \LogicException('step observer'); });
        $context = new RenderingContext(128, 300, null, null, $metrics);
        $session = (new HtmlRenderer())->createSession($document, $context);
        try {
            $session->render();
            $this->fail('The observer must throw.');
        } catch (\LogicException $e) {
            $this->assertSame('step observer', $e->getMessage());
        }
        $next = $session->render();
        $this->assertSame($outer->getDisplayList()->getOperations(), $next->getDisplayList()->getOperations());
    }

    private function metrics(float $step, ?\Closure $callback = null): \Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface
    {
        return new class($step, $callback) implements \Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface {
            public function __construct(private readonly float $step, private ?\Closure $callback)
            {
            }

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?\Symfony\Component\HtmlRenderer\Font\FontStyle $font = null): float
            {
                if ('shape-fit-step' !== $property) {
                    return $length;
                }
                $callback = $this->callback;
                $this->callback = null;
                $callback?->__invoke();

                return $this->step;
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
    }

    private function shape(string $value, float $width, float $height): FloatShapeGeometry
    {
        return FloatShapeGeometry::resolve(FloatShapeParser::parse($value), new Rect(0, 0, $width, $height), static fn (string $v, float $base, bool $vertical): float => str_ends_with($v, '%') ? (float) $v / 100 * $base : (float) $v, 0);
    }

    private function floats(FloatShapeGeometry $shape, float $width, float $height): array
    {
        return [['side' => 'left', 'bounds' => new Rect(0, 0, $width, $height), 'shape' => $shape, 'shape-gap' => 0.0, 'shape-quantize' => static fn (float $distance): float => $distance]];
    }
}
