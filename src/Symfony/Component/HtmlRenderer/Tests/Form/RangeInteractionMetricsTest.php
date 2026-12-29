<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Form;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RangeInteractionMetricsTest extends TestCase
{
    #[DataProvider('provideTravel')]
    public function testExplicitTravelKeepsFractionalGeometryAndLiveValues(bool $enabled, ?float $travel, float $expectedTravel, int $width, int $height, int $resolution)
    {
        $metrics = $enabled ? new RangeTravelMetrics($travel) : null;
        $session = new HtmlRenderer()->createSession('<!doctype html><style>body{margin:0}input{width:120.5px;height:16px;border:0;padding:0}</style><input type="range" id="r" min="0" max="100" step="0.01" value="25">', new RenderingContext($width, $height, null, null, $metrics, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $range = $document->getElementById('r');
        $track = $session->render()->getBounds($range, 'track')[0];
        $this->assertSame(120.5, $track->width);
        $session->handlePointer(new PointerEvent('down', $track->x + $expectedTravel / 2, $track->y + 1));
        $this->assertSame($expectedTravel > 0 ? '50' : '25', $session->getValue($range));
        $session->handlePointer(new PointerEvent('move', $track->x + $expectedTravel, $track->y + 1));
        $this->assertSame($expectedTravel > 0 ? '100' : '25', $session->getValue($range));
        $session->handlePointer(new PointerEvent('move', $track->x, $track->y + 1));
        $this->assertSame($expectedTravel > 0 ? '0' : '25', $session->getValue($range));
        $session->handlePointer(new PointerEvent('up', $track->x, $track->y + 1));
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($range, $document->getElementById('r'));
        if (null !== $metrics) {
            $this->assertNotEmpty($metrics->travelCalls);
            foreach ($metrics->travelCalls as $call) {
                $this->assertSame([120.5, false], $call);
            }
        }
    }

    #[DataProvider('provideInvalidTravel')]
    public function testInvalidDeviceTravelIsRejected(float $travel)
    {
        $session = new HtmlRenderer()->createSession('<input id="r" type="range">', new RenderingContext(390, 844, null, null, new RangeTravelMetrics($travel)));
        $track = $session->render()->getBounds($session->getDocument()->getElementById('r'), 'track')[0];
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/^Range travel must be finite and nonnegative\.$/D');
        $session->handlePointer(new PointerEvent('down', $track->x, $track->y + 1));
    }

    public static function provideInvalidTravel(): iterable
    {
        yield 'negative' => [-1.0];
        yield 'infinite' => [\INF];
        yield 'not a number' => [\NAN];
    }

    public static function provideTravel(): iterable
    {
        foreach (['default' => [false, null, 120.5], 'identity' => [true, null, 120.5], 'fractional' => [true, 47.25, 47.25], 'zero' => [true, 0.0, 0.0]] as $profile => [$enabled, $travel, $expected]) {
            foreach (['mobile' => [390, 844], 'tablet' => [768, 1024], 'desktop' => [1440, 900]] as $viewport => [$width, $height]) {
                foreach ([1, 2] as $resolution) {
                    yield $profile.' '.$viewport.' @'.$resolution => [$enabled, $travel, $expected, $width, $height, $resolution];
                }
            }
        }
    }
}

final class RangeTravelMetrics implements LayoutMetricsInterface
{
    public array $travelCalls = [];

    public function __construct(private readonly ?float $travel)
    {
    }

    public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
    {
        return $resolved;
    }

    public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
    {
        if ('range-travel-width' === $property) {
            $this->travelCalls[] = [$length, $vertical];

            return $this->travel ?? $length;
        }

        return $length;
    }

    public function outsideMarkerGutter(float $naturalGroupWidth): float
    {
        return 0.0;
    }

    public function scrollbarThickness(bool $vertical, bool $thin = false): float
    {
        return 0.0;
    }

    public function distribute(array $lengths, bool $vertical): array
    {
        return $lengths;
    }
}
