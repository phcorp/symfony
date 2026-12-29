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
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;

class GeometryCacheTest extends TestCase
{
    #[DataProvider('referencedEdges')]
    public function testLiveReferencedInputsAreNotCapturedBeforeOtherEdgeCallbacks(string $display, string $kind)
    {
        $left = '10px';
        $metrics = new class($left, $kind) implements LayoutMetricsInterface {
            public string $left;

            public function __construct(string &$left, private string $kind)
            {
                $this->left = &$left;
            }

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                if ($this->kind.'-top'.('border' === $this->kind ? '-width' : '') === $property && 1.0 === $length) {
                    $this->left = '20px';
                }
                if ('margin-top' === $property && \in_array($length, [2.0, 3.0], true)) {
                    $this->left = '10px';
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
        };
        $children = [];
        foreach ([2, 3] as $top) {
            $style = ['font-size' => '16px', 'line-height' => '16px', 'margin-top' => $top.'px'];
            $style[$kind.'-left'.('border' === $kind ? '-width' : '')] = &$left;
            $style[$kind.'-top'.('border' === $kind ? '-width' : '')] = '1px';
            $children[] = new Box(null, $display, $style, [new Box(null, 'inline', [], [], 'X')]);
        }
        $layout = (new LayoutEngine(new MonospaceTextMeasurer(), $metrics))->layout(new Box(null, 'block', [], $children), 100, 100);
        $this->assertSame(28.0, $layout->children[0]->bounds->width);
        $this->assertSame(18.0, $layout->children[1]->bounds->width);
        $this->assertSame('10px', $left);
    }

    public static function referencedEdges(): iterable
    {
        foreach (['inline-block', 'inline-flex'] as $display) {
            foreach (['padding', 'border'] as $kind) {
                yield $display.' '.$kind => [$display, $kind];
            }
        }
    }

    #[DataProvider('emptyEdges')]
    public function testAnExplicitEmptyValueIsDistinctFromTheAbsentDefault(string $kind)
    {
        $metrics = new class($kind) implements LayoutMetricsInterface {
            public function __construct(private string $kind)
            {
            }

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                return $this->kind.'-left'.('border' === $this->kind ? '-width' : '') === $property && 0.0 === $length ? 5.0 : $length;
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
        $style = ['font-size' => '16px', 'line-height' => '16px'];
        $children = [
            new Box(null, 'inline-block', $style, [new Box(null, 'inline', ['padding-left' => '', 'border-left-style' => 'none'], [], 'X')]),
            new Box(null, 'inline-block', $style + [$kind.'-left'.('border' === $kind ? '-width' : '') => ''], [new Box(null, 'inline', ['padding-left' => '', 'border-left-style' => 'none'], [], 'X')]),
        ];
        if ('border' === $kind) {
            foreach (['none', 'hidden'] as $borderStyle) {
                $children[] = new Box(null, 'inline-block', $style + ['border-left-style' => $borderStyle], [new Box(null, 'inline', ['padding-left' => '', 'border-left-style' => 'none'], [], 'X')]);
            }
        }
        $layout = (new LayoutEngine(new MonospaceTextMeasurer(), $metrics))->layout(new Box(null, 'block', [], $children), 100, 100);
        $this->assertSame(13.0, $layout->children[0]->bounds->width);
        foreach (\array_slice($layout->children, 1) as $child) {
            $this->assertSame(8.0, $child->bounds->width);
        }
    }

    public static function emptyEdges(): iterable
    {
        yield ['padding'];
        yield ['border'];
    }

    public function testPaddingAndBorderShorthandsKeepTheirSideOrderAndClamps()
    {
        $box = new Box(null, 'block', ['width' => '10px', 'height' => '10px', 'padding' => '1px 2px 3px 4px', 'border-width' => '5px 6px 7px 8px']);
        $engine = new LayoutEngine(new MonospaceTextMeasurer());
        $layout = $engine->layout($box, 100, 100);
        $this->assertSame(30.0, $layout->bounds->width);
        $this->assertSame(26.0, $layout->bounds->height);
        $box = new Box(null, 'block', ['width' => '10px', 'height' => '10px', 'padding' => '-1px -2px -3px -4px', 'border-width' => '-5px -6px -7px -8px']);
        $layout = $engine->layout($box, 100, 100);
        $this->assertSame(10.0, $layout->bounds->width);
        $this->assertSame(10.0, $layout->bounds->height);
    }

    public function testKeywordWidthsAndSuppressedBorderStylesStayDistinctWithinOneLayout()
    {
        $children = [];
        foreach (['thin', 'medium', 'thick'] as $width) {
            $children[] = new Box(null, 'inline-block', ['font-size' => '16px', 'line-height' => '16px', 'border-width' => $width], [new Box(null, 'inline', [], [], 'X')]);
        }
        foreach (['none', 'hidden'] as $style) {
            $children[] = new Box(null, 'inline-block', ['font-size' => '16px', 'line-height' => '16px', 'border-width' => 'thick', 'border-style' => $style], [new Box(null, 'inline', [], [], 'X')]);
        }
        $layout = (new LayoutEngine(new MonospaceTextMeasurer()))->layout(new Box(null, 'block', [], $children), 200, 100);
        $this->assertSame([10.0, 14.0, 18.0, 8.0, 8.0], \array_map(static fn ($child): float => $child->bounds->width, $layout->children));
    }

    public function testInlineBorderDevicePurposesAreNotReusedFromOrdinaryBorders()
    {
        $metrics = new class implements LayoutMetricsInterface {
            public array $purposes = [];

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                if (1.0 === $length && str_ends_with($property, 'border-left-width')) {
                    $this->purposes[] = $property;
                }

                return 'inline-border-left-width' === $property && 1.0 === $length ? 2.0 : $length;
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
        $style = ['font-size' => '16px', 'line-height' => '16px', 'border-left-width' => '1px'];
        $box = new Box(null, 'block', [], [
            new Box(null, 'inline-block', $style, [new Box(null, 'inline', [], [], 'X')]),
            new Box(null, 'inline', $style, [new Box(null, 'inline', [], [], 'X')]),
        ]);
        (new LayoutEngine(new MonospaceTextMeasurer(), $metrics))->layout($box, 100, 100);
        $this->assertContains('border-left-width', $metrics->purposes);
        $this->assertContains('inline-border-left-width', $metrics->purposes);
    }

    public function testPercentageEdgeBasesKeepFractionalBitsAtLowSerializationPrecision()
    {
        $previous = ini_set('serialize_precision', '3');
        try {
            $children = [];
            // Both are 100 at this precision; their 10% stays apart in layout units of 1/64 pixel
            foreach (['100.15625px', '100.3125px'] as $width) {
                $children[] = new Box(null, 'block', ['width' => $width], [
                    new Box(null, 'block', ['padding-left' => '10%'], [new Box(null, 'inline', [], [], 'X')]),
                ]);
            }
            $layout = (new LayoutEngine(new MonospaceTextMeasurer()))->layout(new Box(null, 'block', [], $children), 300, 100);
            $positions = [];
            $walk = static function ($fragment) use (&$walk, &$positions): void {
                if ('X' === $fragment->text) {
                    $positions[] = $fragment->bounds->x;
                }
                foreach ($fragment->children as $child) {
                    $walk($child);
                }
            };
            $walk($layout);
            $this->assertCount(2, $positions);
            $this->assertEqualsWithDelta(10.015625, $positions[0], 1e-10);
            $this->assertEqualsWithDelta(10.03125, $positions[1], 1e-10);
        } finally {
            if (false !== $previous) {
                ini_set('serialize_precision', $previous);
            }
        }
    }

    public function testStyleInsertionOrderDoesNotChangeUsedEdgesOrMutateTheSource()
    {
        $style = ['width' => '10px', 'height' => '10px', 'padding-top' => '1px', 'padding-right' => '2px', 'padding-bottom' => '3px', 'padding-left' => '4px'];
        $reversed = array_reverse($style, true);
        $children = [new Box(null, 'block', $style), new Box(null, 'block', $reversed)];
        $layout = (new LayoutEngine(new MonospaceTextMeasurer()))->layout(new Box(null, 'block', [], $children), 100, 100);
        $this->assertSame([16.0, 16.0], \array_map(static fn ($child): float => $child->bounds->width, $layout->children));
        $this->assertSame([14.0, 14.0], \array_map(static fn ($child): float => $child->bounds->height, $layout->children));
        $this->assertSame($style, $children[0]->style);
        $this->assertSame($reversed, $children[1]->style);
    }
}
