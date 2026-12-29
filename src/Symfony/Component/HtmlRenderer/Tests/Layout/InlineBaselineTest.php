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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class InlineBaselineTest extends TestCase
{
    private function measurer(): TextMeasurerInterface
    {
        return new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return new TextMetrics(\strlen($text) * 5.0, 'low' === $font->family ? 5.0 : 8.0, 'low' === $font->family ? 5.0 : 2.0);
            }
        };
    }

    public function testDifferentFontMetricsShareOneBaselineAndExpandLineDescent()
    {
        $box = new Box(null, 'block', ['font-size' => '10px', 'line-height' => '10px'], [new Box(null, 'inline', ['font-family' => 'low'], [], 'A'), new Box(null, 'inline', [], [], 'B')]);
        $layout = (new LayoutEngine($this->measurer()))->layout($box, 100, 100);
        $text = array_values(array_filter((new Painter())->paint($layout)->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(8.0, $text[0]['baseline']);
        $this->assertSame(8.0, $text[1]['baseline']);
        $this->assertSame(3.0, $text[0]['y']);
        $this->assertSame(13.0, $layout->bounds->height);
    }

    public function testSuperSubAndPercentageOffsetsRemainFractionalAndSemantic()
    {
        // Chrome raises super by a third of the font size plus one pixel and lowers sub by a fifth plus one, in 1/64 px
        foreach ([['super', 4.328125], ['sub', -3.0], ['22.5%', 2.25], ['2.25px', 2.25]] as [$align,$shift]) {
            $box = new Box(null, 'block', ['font-size' => '10px', 'line-height' => '10px'], [new Box(null, 'inline', [], [], 'A'), new Box(null, 'inline', ['vertical-align' => $align], [], '2')]);
            $layout = (new LayoutEngine($this->measurer()))->layout($box, 100, 100);
            $text = array_values(array_filter((new Painter())->paint($layout)->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
            $this->assertSame($shift, $text[0]['baseline'] - $text[1]['baseline']);
            $this->assertSame($shift, $text[1]['baseline-shift']);
            if (\in_array($align, ['super', 'sub'], true)) {
                $this->assertSame($align, $text[1]['vertical-align']);
                $this->assertSame('2', $text[1]['text']);
            }
        }
    }

    public function testTopAndBottomUseLineBoxEdges()
    {
        $box = new Box(null, 'block', ['font-size' => '10px', 'line-height' => '10px'], [new Box(null, 'inline-block', ['height' => '20px', 'width' => '5px']), new Box(null, 'inline', ['vertical-align' => 'top'], [], 'T'), new Box(null, 'inline', ['vertical-align' => 'bottom'], [], 'B')]);
        $layout = (new LayoutEngine($this->measurer()))->layout($box, 100, 100);
        $this->assertSame(0.0, $layout->children[1]->bounds->y);
        $this->assertSame(12.0, $layout->children[2]->bounds->y);
        $this->assertSame(22.0, $layout->bounds->height);
    }

    public function testMiddleUsesParentMetricApproximationAndRelativeOffsetsRemainVisual()
    {
        $box = new Box(null, 'block', ['font-size' => '10px', 'line-height' => '10px'], [new Box(null, 'inline', [], [], 'A'), new Box(null, 'inline', ['vertical-align' => 'middle'], [], 'M')]);
        $layout = (new LayoutEngine($this->measurer()))->layout($box, 100, 100);
        $text = array_values(array_filter((new Painter())->paint($layout)->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(.5, $text[1]['y']);
        $this->assertSame('middle', $text[1]['vertical-align']);
        $this->assertSame(10.5, $layout->bounds->height);
        $box = new Box(null, 'block', ['font-size' => '10px', 'line-height' => '10px'], [new Box(null, 'inline', ['position' => 'relative', 'top' => '2.25px'], [], 'A'), new Box(null, 'inline', [], [], 'B')]);
        $layout = (new LayoutEngine($this->measurer()))->layout($box, 100, 100);
        $this->assertSame(2.25, $layout->children[0]->bounds->y);
        $this->assertSame(0.0, $layout->children[1]->bounds->y);
        $this->assertSame(10.0, $layout->bounds->height);
    }

    public function testDeviceConstraintsQuantizeUsedBaselinePositionBeforeHitTesting()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><main><input></main>');
        $input = $document->querySelector('input');
        $box = new Box($document->querySelector('main'), 'block', ['font-size' => '16px', 'line-height' => '16px'], [new Box(null, 'inline-block', ['width' => '10px', 'height' => '28.8px']), new Box($input, 'inline-block', ['width' => '10px', 'height' => '16px'])]);
        $measurer = new MonospaceTextMeasurer();
        $headless = (new LayoutEngine($measurer))->layout($box, 100, 100);
        // 28.8px is 28.796875px in Chrome's layout units of 1/64 pixel, which put the baseline at 12.796875px
        $this->assertEqualsWithDelta(12.796875, $headless->children[1]->bounds->y, 1e-12);
        $metrics = new class implements LayoutMetricsInterface {
            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                return 'inline-baseline-position' === $property ? floor($length / 16) * 16 : $length;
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
        };
        $device = (new LayoutEngine($measurer, $metrics))->layout($box, 100, 100);
        $this->assertSame(0.0, $device->children[1]->bounds->y);
        $result = new RenderingResult($document, new \SplObjectStorage(), $device, (new Painter())->paint($device));
        $this->assertSame($input, $result->getElementAt(15, 8));
    }

    public function testDeviceConstraintsQuantizeAForcedBreakMovedToTheBaselineOfItsParent()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><main>a<sup>b<br>c</sup></main>');
        $sup = $document->querySelector('sup');
        $raised = ['vertical-align' => '5px'];
        $box = new Box($document->querySelector('main'), 'block', ['font-size' => '16px', 'line-height' => '16px'], [
            new Box($document->querySelector('main')->firstChild, 'inline', [], [], 'a'),
            // The break is lifted out of the box around it, which is cut in two parts
            new Box($sup, 'inline', $raised, [new Box($sup->firstChild, 'inline', [], [], 'b')]),
            new Box($document->querySelector('br'), 'line-break', ['-renderer-forced-break' => '1']),
            new Box($sup, 'inline', $raised, [new Box($sup->lastChild, 'inline', [], [], 'c')]),
        ]);
        $metrics = new class implements LayoutMetricsInterface {
            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                return 'inline-baseline-position' === $property ? floor($length / 4) * 4 : $length;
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
        };
        $layout = (new LayoutEngine(new MonospaceTextMeasurer(), $metrics))->layout($box, 100, 100);
        $fragments = [];
        $stack = [$layout];
        while ($stack) {
            $fragment = array_pop($stack);
            $fragments[$fragment->text ?? $fragment->node?->nodeName] ??= $fragment;
            array_push($stack, ...$fragment->children);
        }
        // The break moved to the baseline of its raised parent is put on a position the device allows, as the items are
        $this->assertSame('line-break', $fragments['BR']->style['display']);
        $this->assertSame(floor(($fragments['b']->bounds->y + (float) $fragments['b']->style['-renderer-baseline'] - (float) $fragments['BR']->style['-renderer-baseline']) / 4) * 4, $fragments['BR']->bounds->y);
    }

    public function testTextInputsAlignTheirTextWithTheLineDespiteTheirOverflowClip()
    {
        // Chrome: the label at 17px, the top of the input text (1px padding), not 34px past its 50px border box
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>body{margin:0;font:16px/16px monospace}</style><label>City</label><input style="border:solid;border-width:16px 8px;font:inherit"><label>Size</label><input type="number" value="1" style="border:solid;border-width:16px 8px;font:inherit">', new RenderingContext(640, 240));
        $document = $session->getDocument();
        $result = $session->render();
        $input = $result->getBounds($document->querySelector('input'))[0];
        $label = $result->getBounds($document->querySelector('label'))[0];
        $this->assertSame(0.0, $input->y);
        $this->assertSame(17.0, $label->y, 'The baseline of its text, at its top border and padding.');
        $this->assertSame(17.0, $result->getBounds($document->querySelectorAll('label')[1])[0]->y);
    }
}
