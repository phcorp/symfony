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
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\Layout\MarginBoxMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class MarginBoxMetricsTest extends TestCase
{
    public function testFlexAllocatesMarginsOnceWithoutChangingTheConstrainedWidth()
    {
        $metrics = new RecordingMarginBoxMetrics();
        $session = (new HtmlRenderer())->createSession('<div style="display:flex"><div id="x" style="width:2.5px;height:1px;margin:0 .5px"></div><div id="y" style="width:1px;height:1px"></div></div>', new RenderingContext(30, 10, null, null, $metrics, null, [], ''));
        $result = $session->render();
        $x = $result->getBounds($session->getDocument()->querySelector('#x'))[0];
        $y = $result->getBounds($session->getDocument()->querySelector('#y'))[0];
        $this->assertSame([1.0, 3.0, 4.0], [$x->x, $x->width, $y->x]);
        $this->assertSame([[2.5, 3.0, [.5, .5], [1.0, 1.0], false]], $metrics->calls);
    }

    public function testBlockAllocationKeepsWidthAndMovesOnlyItsPhysicalMargins()
    {
        $metrics = new RecordingMarginBoxMetrics();
        $session = (new HtmlRenderer())->createSession('<div id="x" style="width:2.5px;height:1px;margin:0 .5px"></div>', new RenderingContext(30, 10, null, null, $metrics, null, [], ''));
        $bounds = $session->render()->getBounds($session->getDocument()->querySelector('#x'))[0];
        $this->assertSame([1.0, 3.0], [$bounds->x, $bounds->width]);
        $this->assertCount(1, $metrics->calls);
    }

    public function testFieldsetIntrinsicWidthKeepsTheExistingProviderTrace()
    {
        foreach (['', null] as $userAgent) {
            $legacy = new RecordingBasicMetrics();
            $optional = new RecordingMarginBoxMetrics();
            $outputs = [];
            foreach ([$legacy, $optional] as $metrics) {
                $session = (new HtmlRenderer())->createSession('<fieldset id="x" style="width:2.5px;padding:0;border:0;margin:0 .5px"><legend style="width:10px">L</legend></fieldset>', new RenderingContext(30, 10, null, null, $metrics, null, [], $userAgent));
                $result = $session->render();
                $outputs[] = serialize($result->getDisplayList());
                $this->assertSame(null === $userAgent ? 14.0 : 3.0, $result->getBounds($session->getDocument()->querySelector('#x'))[0]->width);
            }
            $this->assertSame($outputs[0], $outputs[1]);
            $this->assertSame($legacy->trace, $optional->trace);
            $this->assertSame([], $optional->calls);
        }
    }

    public function testCachedMarginEdgesDoNotRetainAnAllocationForAnotherWidth()
    {
        $metrics = new RecordingMarginBoxMetrics();
        $session = (new HtmlRenderer())->createSession('<div style="width:2.5px;margin:0 .5px"></div><div style="width:4.5px;margin:0 .5px"></div>', new RenderingContext(30, 10, null, null, $metrics, null, [], ''));
        $session->render();
        $this->assertSame([
            [2.5, 3.0, [.5, .5], [1.0, 1.0], false],
            [4.5, 5.0, [.5, .5], [1.0, 1.0], false],
        ], $metrics->calls);
    }

    public function testDefaultFloatLayoutDoesNotAllocateDeviceMargins()
    {
        $session = (new HtmlRenderer())->createSession('<div style="display:flex"><div style="width:2.5px;height:1px;margin:0 .5px"></div><div id="y" style="width:1px;height:1px"></div></div>', new RenderingContext(30, 10, null, null, null, null, [], ''));
        $this->assertSame(3.5, $session->render()->getBounds($session->getDocument()->querySelector('#y'))[0]->x);
    }

    #[DataProvider('provideExcludedStyles')]
    public function testExcludedStylesKeepExistingProviderCallsAndOutput(string $style, string $parent)
    {
        $html = '<div style="'.$parent.'"><div id="x" style="width:2.5px;height:1px;margin:0 .5px;'.$style.'"></div><div id="y" style="width:1px;height:1px"></div></div>';
        $legacy = new RecordingBasicMetrics();
        $optional = new RecordingMarginBoxMetrics();
        $outputs = $measurements = [];
        foreach ([$legacy, $optional] as $metrics) {
            $measurer = new RecordingMarginTextMeasurer();
            $session = (new HtmlRenderer())->createSession($html, new RenderingContext(30, 10, $measurer, null, $metrics, null, [], ''));
            $result = $session->render();
            $outputs[] = serialize($result->getDisplayList());
            $measurements[] = $measurer->calls;
        }
        $this->assertSame($outputs[0], $outputs[1]);
        $this->assertSame($measurements[0], $measurements[1]);
        $this->assertSame($legacy->trace, $optional->trace);
        $this->assertSame([], $optional->calls);
    }

    public static function provideExcludedStyles(): iterable
    {
        yield 'absent margins' => ['margin:0', 'display:block'];
        yield 'auto width' => ['width:auto', 'display:block'];
        yield 'intrinsic width' => ['width:min-content', 'display:block'];
        yield 'percentage minimum' => ['min-width:5%', 'display:block'];
        yield 'percentage maximum' => ['max-width:50%', 'display:block'];
        yield 'percentage width' => ['width:50%', 'display:block'];
        yield 'percentage margin' => ['margin-left:5%', 'display:block'];
        yield 'auto margin' => ['margin-left:auto', 'display:block'];
        yield 'negative margin' => ['margin-left:-.5px', 'display:block'];
        yield 'padding' => ['padding-left:1px', 'display:block'];
        yield 'border' => ['border:1px solid', 'display:block'];
        yield 'float' => ['float:left', 'display:block'];
        yield 'positioned' => ['position:absolute', 'display:block'];
        yield 'inline block' => ['display:inline-block', 'display:block'];
        yield 'grid child' => ['', 'display:grid'];
        yield 'flex column' => ['', 'display:flex;flex-direction:column'];
        yield 'growing flex child' => ['flex-grow:1', 'display:flex'];
        yield 'explicit flex basis' => ['flex-basis:4px', 'display:flex'];
        yield 'zero flex shorthand basis' => ['flex:0', 'display:flex'];
        yield 'vertical' => ['writing-mode:vertical-rl', 'display:block'];
        yield 'zero width' => ['width:0', 'display:block'];
    }

    public function testIntegerMarginValuesAreOwnedAfterValidation()
    {
        $left = 1;
        $metrics = new RecordingMarginBoxMetrics();
        $metrics->pair = [&$left, 0];
        $session = (new HtmlRenderer())->createSession('<div id="x" style="width:2.5px;margin:0 .5px"></div>', new RenderingContext(30, 10, null, null, $metrics, null, [], ''));
        $result = $session->render();
        $left = 10;
        $this->assertSame(1.0, $result->getBounds($session->getDocument()->querySelector('#x'))[0]->x);
    }

    #[DataProvider('provideInvalidPairs')]
    public function testInvalidProviderPairsAreRejected(array $pair)
    {
        $metrics = new RecordingMarginBoxMetrics();
        $metrics->pair = $pair;
        $session = (new HtmlRenderer())->createSession('<div style="width:2.5px;margin:0 .5px"></div>', new RenderingContext(30, 10, null, null, $metrics, null, [], ''));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Margin allocation must return two finite, non-negative lengths.');
        $session->render();
    }

    public static function provideInvalidPairs(): iterable
    {
        yield 'empty' => [[]];
        yield 'one' => [[1.0]];
        yield 'three' => [[1.0, 0.0, 0.0]];
        yield 'associative' => [['left' => 1.0, 'right' => 0.0]];
        yield 'negative' => [[-1.0, 0.0]];
        yield 'NaN' => [[\NAN, 0.0]];
        yield 'infinite' => [[\INF, 0.0]];
        yield 'numeric string' => [['1', 0.0]];
    }
}

class RecordingBasicMetrics implements LayoutMetricsInterface
{
    public array $trace = [];

    public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
    {
        $this->trace[] = ['unit', $number, $unit, $vertical, $resolved];

        return $resolved;
    }

    public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
    {
        $this->trace[] = ['length', $length, $property, $vertical, null === $font ? null : get_object_vars($font)];

        return round($length);
    }

    public function outsideMarkerGutter(float $naturalGroupWidth): float
    {
        $this->trace[] = ['marker', $naturalGroupWidth];

        return 0.0;
    }

    public function scrollbarThickness(bool $vertical, bool $thin = false): float
    {
        $this->trace[] = ['scrollbar', $vertical, $thin];

        return 0.0;
    }

    public function distribute(array $lengths, bool $vertical): array
    {
        $this->trace[] = ['distribute', $lengths, $vertical];

        return $lengths;
    }
}

class RecordingMarginBoxMetrics extends RecordingBasicMetrics implements MarginBoxMetricsInterface
{
    public array $calls = [];
    public array $pair = [1.0, 0.0];

    public function constrainMarginBox(float $preferredSize, float $usedSize, array $preferredMargins, array $usedMargins, bool $vertical): array
    {
        $this->calls[] = [$preferredSize, $usedSize, $preferredMargins, $usedMargins, $vertical];

        return $this->pair;
    }
}

class RecordingMarginTextMeasurer implements TextMeasurerInterface
{
    public array $calls = [];

    public function measure(string $text, FontStyle $font): TextMetrics
    {
        $this->calls[] = [$text, get_object_vars($font)];

        return (new MonospaceTextMeasurer())->measure($text, $font);
    }
}
