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
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;

class FontResolutionCacheTest extends TestCase
{
    public function testRepeatedTypographyResolvesAConstantNumberOfDeviceFontConstraints()
    {
        $metrics = new class implements LayoutMetricsInterface {
            public int $fontConstraints = 0;

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                if (null !== $font) {
                    ++$this->fontConstraints;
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
        $paragraphs = [];
        for ($index = 0; $index < 50; ++$index) {
            $paragraphs[] = new Box(null, 'block', ['background-color' => '#'.str_pad(dechex($index), 6, '0', \STR_PAD_LEFT)], [new Box(null, 'inline', [], [], 'One word')]);
        }
        $box = new Box(null, 'block', ['font-size' => '16px', 'line-height' => '16px'], $paragraphs);
        $layout = (new LayoutEngine(new MonospaceTextMeasurer(), $metrics))->layout($box, 320, 160);
        $this->assertSame(800.0, $layout->bounds->height);
        $this->assertLessThan(16, $metrics->fontConstraints);
    }

    public function testAReusedEngineRefreshesProvidersAndRootRelativeUnitsOnEveryLayout()
    {
        $measurer = new class implements TextMeasurerInterface {
            public float $height = 18;
            public float $advance = 8;
            public array $trace = [];

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $this->trace[] = [$text, $font->family, $font->size, $font->lineHeight];

                return new TextMetrics(mb_strlen($text) * $this->advance, $this->height * .75, $this->height * .25, null, null, $this->height);
            }
        };
        $box = new Box(null, 'block', ['font-size' => '16px', 'line-height' => 'normal'], [new Box(null, 'block', ['width' => '2rlh', 'height' => '1px']), new Box(null, 'block', [], [new Box(null, 'inline', [], [], 'ABC')])]);
        $layout = new LayoutEngine($measurer);
        $observed = [];
        foreach ([[18.0, 8.0], [26.0, 12.0], [18.0, 8.0]] as [$height, $advance]) {
            $measurer->height = $height;
            $measurer->advance = $advance;
            $measurer->trace = [];
            $fragment = $layout->layout($box, 320, 160);
            $text = $fragment->children[1]->children[0]->bounds;
            $observed[] = [$fragment->children[0]->bounds->width, $text->width, $text->height, $measurer->trace];
        }
        $this->assertSame([36.0, 24.0, 18.0], \array_slice($observed[0], 0, 3));
        $this->assertSame([52.0, 36.0, 26.0], \array_slice($observed[1], 0, 3));
        $this->assertSame($observed[0], $observed[2]);
    }

    public function testRootFontBootstrapDoesNotReuseItsInitialRelativeUnitEpoch()
    {
        $box = new Box(null, 'block', ['font-size' => '20px', 'line-height' => '1rem'], [new Box(null, 'inline', [], [], 'A')]);
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 320, 160);
        $this->assertSame(20.0, $fragment->bounds->height);
        $this->assertSame(20.0, $fragment->children[0]->bounds->height);
    }

    public function testCanvasBackgroundCanResolveTypographyBeforeTheFirstLayout()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><html></html>');
        $root = new Fragment($document->documentElement, new Rect(0, 0, 100, 100));
        $layout = new LayoutEngine(new MonospaceTextMeasurer());
        $background = $layout->canvasBackground($root, $document->documentElement, ['font-size' => '16px', 'line-height' => '16px', 'background-color' => 'blue']);
        $this->assertSame(['background-color' => 'blue'], $background->style);
    }

    public function testFractionalFontKeysDoNotDependOnSerializePrecision()
    {
        $precision = ini_set('serialize_precision', '3');
        try {
            $measurer = new class implements TextMeasurerInterface {
                public function measure(string $text, FontStyle $font): TextMetrics
                {
                    return new TextMetrics(mb_strlen($text) * $font->size, $font->size * .75, $font->size * .25);
                }
            };
            $children = [];
            foreach (['16.01px', '16.02px'] as $size) {
                $children[] = new Box(null, 'block', [], [new Box(null, 'inline', ['font-size' => $size], [], 'X')]);
            }
            $fragment = (new LayoutEngine($measurer))->layout(new Box(null, 'block', [], $children), 320, 160);
            // Their advances of 16.01 and 16.02, rounded up to layout units of 1/64 pixel like Chrome's
            $this->assertSame(16.015625, $fragment->children[0]->children[0]->bounds->width);
            $this->assertSame(16.03125, $fragment->children[1]->children[0]->bounds->width);
        } finally {
            ini_set('serialize_precision', $precision);
        }
    }

    public function testIntrinsicFontsIncludeTheInheritedTypography()
    {
        $children = [];
        foreach (['10px', '20px'] as $size) {
            $children[] = new Box(null, 'inline-block', ['font-size' => $size, 'line-height' => '20px'], [new Box(null, 'inline', [], [], 'XX')]);
        }
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout(new Box(null, 'block', [], $children), 320, 160);
        $this->assertSame(10.0, $fragment->children[0]->bounds->width);
        $this->assertSame(20.0, $fragment->children[1]->bounds->width);
    }
}
