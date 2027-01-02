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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\Layout\RemainderAllocation;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FlexSpaceDistributionTest extends TestCase
{
    #[DataProvider('provideAxes')]
    public function testMainSpacesUseTheCurrentDeviceAndPhysicalAxis(string $axis, string $direction, array $expected)
    {
        $metrics = new FlexSpaceRecordingMetrics();
        $html = $this->html('flex-direction:'.$axis.';direction:'.$direction.';justify-content:space-between');
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(80, 160, null, null, $metrics, null, [], ''));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $result = $session->render();
        $column = str_starts_with($axis, 'column');
        foreach ($expected as $index => $position) {
            $bounds = $result->getBounds($document->getElementById('c'.$index))[0];
            $this->assertSame($position, $column ? $bounds->y : $bounds->x);
        }
        $this->assertContains([$column, $column ? [0.0, 56.0, 56.0, 0.0] : [0.0, 28.0, 28.0, 0.0]], $metrics->calls);
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($result, $session->render());
    }

    #[DataProvider('provideWrappedAxes')]
    public function testWrappedCrossSpacesUseTheirPhysicalAxis(string $axis, string $direction, string $wrap, array $expected)
    {
        $metrics = new FlexSpaceRecordingMetrics();
        $column = 'column' === $axis;
        $html = $this->html('flex-direction:'.$axis.';direction:'.$direction.';flex-wrap:'.$wrap.';align-content:space-between', 9, $column ? 'width:8px;height:48px' : 'width:24px');
        $result = (new HtmlRenderer())->render($html, new RenderingContext(80, 160, null, null, $metrics, null, [], ''));
        foreach ($expected as $line => $position) {
            $bounds = $result->getBounds($result->getDocument()->getElementById('c'.($line * 3)))[0];
            $this->assertSame($position, $column ? $bounds->x : $bounds->y);
        }
        $this->assertContains([!$column, $column ? [0.0, 28.0, 28.0, 0.0] : [0.0, 56.0, 56.0, 0.0]], $metrics->calls);
    }

    public function testCrossSpacesAreDistributedBeforeTheMainLineSpaces()
    {
        $metrics = new FlexSpaceRecordingMetrics();
        $html = $this->html('flex-wrap:wrap;align-content:space-between;justify-content:space-between', 9, 'width:8px;margin-right:16px');
        $result = (new HtmlRenderer())->render($html, new RenderingContext(80, 160, null, null, $metrics, null, [], ''));
        foreach ([0.0, 80.0, 144.0] as $line => $y) {
            $this->assertSame($y, $result->getBounds($result->getDocument()->getElementById('c'.($line * 3)))[0]->y);
        }
        $spaces = array_values(array_filter($metrics->calls, static fn (array $call): bool => 4 === \count($call[1]) && 0.0 === $call[1][0] && 0.0 === $call[1][3]));
        $this->assertSame([true, [0.0, 56.0, 56.0, 0.0]], $spaces[0]);
        $this->assertGreaterThanOrEqual(2, \count($spaces));
        $this->assertFalse($spaces[1][0]);
    }

    public function testMutableDistributionIsFreshForEachLayout()
    {
        $metrics = new FlexSpaceRecordingMetrics();
        $session = (new HtmlRenderer())->createSession($this->html('justify-content:space-between'), new RenderingContext(80, 160, null, null, $metrics, null, [], ''));
        $document = $session->getDocument();
        $middle = $document->getElementById('c1');
        foreach ([[8.0, 40.0], [4.0, 36.0]] as [$unit, $expected]) {
            $metrics->horizontal = $unit;
            $session->invalidate();
            $result = $session->render();
            $this->assertSame($expected, $result->getBounds($middle)[0]->x);
            $this->assertSame($middle, $result->getDocument()->getElementById('c1'));
        }
        $metrics->horizontal = 8.0;
        $session->invalidate();
        $this->assertSame(40.0, $session->render()->getBounds($middle)[0]->x);
    }

    public function testZeroSpacesDoNotAddDistributionCalls()
    {
        $metrics = new FlexSpaceRecordingMetrics();
        (new HtmlRenderer())->render($this->html(''), new RenderingContext(80, 160, null, null, $metrics, null, [], ''));
        $this->assertSame([[false, [8.0, 8.0, 8.0]], [true, [160.0]]], $metrics->calls);
    }

    public function testAutoMarginsUseTheSameDeviceDistribution()
    {
        $metrics = new FlexSpaceRecordingMetrics();
        $result = (new HtmlRenderer())->render($this->html('', 1, 'width:8px;margin-left:auto;margin-right:auto'), new RenderingContext(80, 160, null, null, $metrics, null, [], ''));
        $this->assertSame(40.0, $result->getBounds($result->getDocument()->getElementById('c0'))[0]->x);
        $this->assertContains([false, [36.0, 36.0]], $metrics->calls);
    }

    public function testWithoutDeviceMetricsTheGeometryRemainsFractional()
    {
        $result = (new HtmlRenderer())->render($this->html('justify-content:space-between'), new RenderingContext(80, 160, null, null, null, null, [], ''));
        $this->assertSame(36.0, $result->getBounds($result->getDocument()->getElementById('c1'))[0]->x);
    }

    public static function provideAxes(): iterable
    {
        foreach (['ltr', 'rtl'] as $direction) {
            yield 'row '.$direction => ['row', $direction, 'ltr' === $direction ? [0.0, 40.0, 72.0] : [72.0, 32.0, 0.0]];
            yield 'row-reverse '.$direction => ['row-reverse', $direction, 'ltr' === $direction ? [72.0, 32.0, 0.0] : [0.0, 40.0, 72.0]];
            yield 'column '.$direction => ['column', $direction, [0.0, 80.0, 144.0]];
            yield 'column-reverse '.$direction => ['column-reverse', $direction, [144.0, 64.0, 0.0]];
        }
    }

    public static function provideWrappedAxes(): iterable
    {
        foreach (['ltr', 'rtl'] as $direction) {
            foreach (['wrap', 'wrap-reverse'] as $wrap) {
                yield 'row '.$direction.' '.$wrap => ['row', $direction, $wrap, 'wrap' === $wrap ? [0.0, 80.0, 144.0] : [144.0, 64.0, 0.0]];
                yield 'column '.$direction.' '.$wrap => ['column', $direction, $wrap, ('rtl' === $direction) !== ('wrap-reverse' === $wrap) ? [72.0, 32.0, 0.0] : [0.0, 40.0, 72.0]];
            }
        }
    }

    private function html(string $style, int $count = 3, string $item = 'width:8px'): string
    {
        $html = '<!doctype html><style>html,body{margin:0;font:16px/16px monospace}main{display:flex;width:80px;height:160px;align-items:flex-start}span{flex:none;height:16px}</style><main style="'.$style.'">';
        for ($index = 0; $index < $count; ++$index) {
            $html .= '<span id="c'.$index.'" style="'.$item.'"></span>';
        }

        return $html.'</main>';
    }
}

final class FlexSpaceRecordingMetrics implements LayoutMetricsInterface
{
    public array $calls = [];
    public float $horizontal = 8.0;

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
        return 0.0;
    }

    public function distribute(array $lengths, bool $vertical): array
    {
        $this->calls[] = [$vertical, $lengths];
        $unit = $vertical ? 16.0 : $this->horizontal;

        return \array_map(static fn (int $length): float => $length * $unit, RemainderAllocation::round(\array_map(static fn (float $length): float => $length / $unit, $lengths)));
    }
}
