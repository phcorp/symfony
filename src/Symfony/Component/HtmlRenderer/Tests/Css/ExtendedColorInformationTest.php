<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Paint\GradientGeometry;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Text\TextRun;
use Symfony\Component\HtmlRenderer\Text\TextSelection;

final class ExtendedColorInformationTest extends TestCase
{
    #[DataProvider('wideColors')]
    public function testPublicComputedAndPaintColorsPreserveExtendedChannels(string $color)
    {
        $result = (new HtmlRenderer())->render('<p style="color:'.$color.'">X</p>', new RenderingContext(100, 40, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16), [], 'html,body,p{display:block;margin:0}'));
        $expected = ColorValue::parse($color);
        $this->assertSame($expected, ColorValue::parse($result->getComputedStyle($result->getDocument()->querySelector('p'))['color']));
        $texts = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame($expected, ColorValue::parse($texts[0]['color']));
    }

    public static function wideColors(): iterable
    {
        yield 'p3 green' => ['color(display-p3 0 1 0)'];
        yield 'oklch' => ['oklch(100% .4 30)'];
        yield 'relative' => ['oklch(from #2b7fff calc(l + .1) c h)'];
        yield 'tiny excursion' => ['color(srgb 1.0000001 0 0)'];
        yield 'alpha precision' => ['color(srgb 1.1 0 .5 / .1234567891234567)'];
    }

    public function testCurrentColorInheritanceAndGradientUseTheUnmappedColor()
    {
        $color = 'color(display-p3 0 1 0)';
        $result = (new HtmlRenderer())->render('<div style="color:'.$color.'"><p style="color:currentColor;background:linear-gradient(to right,currentColor,white)">X</p></div>', new RenderingContext(100, 40, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16), [], 'html,body,div,p{display:block;margin:0}'));
        $this->assertSame(ColorValue::parse($color), ColorValue::parse($result->getComputedStyle($result->getDocument()->querySelector('p'))['color']));
        $gradients = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'gradient' === $op['type']));
        $this->assertCount(1, $gradients);
        $this->assertSame(ColorValue::parse($color), GradientGeometry::sample($gradients[0]['gradient'], 0, 0));
    }

    public function testSelectionForegroundRetainsTheExtendedColor()
    {
        $color = 'color(display-p3 0 1 0)';
        $run = new TextRun(0, 1, new TextSelection(0, 1, false, $color, 'transparent'));
        $fragment = new Fragment(null, new Rect(0, 0, 8, 16), ['color' => 'black', 'font-size' => '16'], 'X', [], null, null, [], $run);
        $texts = array_values(array_filter((new Painter())->paint($fragment)->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(ColorValue::parse($color), ColorValue::parse($texts[0]['color']));
    }

    public function testInGamutSerializationKeepsItsExistingBytes()
    {
        $this->assertSame('#ff0000', ColorValue::stringify([[1.0, 0.0, 0.0], 1.0]));
        $this->assertSame('#1a334d', ColorValue::stringify([[.1, .2, .3], 1.0]));
        $this->assertSame('rgba(26, 51, 77, 0.5)', ColorValue::stringify([[.1, .2, .3], .5]));
        $this->assertSame('rgba(26, 51, 77, 0.123457)', ColorValue::stringify([[.1, .2, .3], .123456789]));
        $this->assertSame('rgba(0, 0, 0, 0)', ColorValue::stringify([[0.0, 0.0, 0.0], 0.0]));
    }

    public function testExtendedSerializationIsLocaleIndependentAndKeepsScientificValues()
    {
        $original = setlocale(\LC_NUMERIC, '0');
        $color = [[1.0E20, -1.0E-20, -0.0], .1234567891234567];
        try {
            foreach (['C', 'fr_FR.UTF-8', 'de_DE.UTF-8'] as $locale) {
                if (false === setlocale(\LC_NUMERIC, $locale)) {
                    continue;
                }
                $serialized = ColorValue::stringify($color);
                $this->assertSame($color, ColorValue::parse($serialized));
                $this->assertStringNotContainsString(',', $serialized);
                $this->assertStringNotContainsString('-0', $serialized);
            }
        } finally {
            setlocale(\LC_NUMERIC, $original);
        }
    }

    public function testCurrentColorPaintDecorationsKeepTheUnmappedColor()
    {
        $color = 'color(display-p3 0 1 0)';
        $result = (new HtmlRenderer())->render('<p style="color:'.$color.';background:currentColor;border:1px solid currentColor;box-shadow:1px 1px currentColor;text-shadow:1px 1px currentColor">X</p>', new RenderingContext(100, 40, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16), [], 'html,body,p{display:block;margin:0}'));
        $expected = ColorValue::parse($color);
        $found = [];
        foreach ($result->getDisplayList() as $operation) {
            if ('rectangle' === $operation['type']) {
                $this->assertSame($expected, ColorValue::parse($operation['color']));
                $found[] = 'background';
            } elseif ('border' === $operation['type']) {
                $colors = isset($operation['sides']) ? array_column($operation['sides'], 'color') : [$operation['color']];
                foreach ($colors as $borderColor) {
                    $this->assertSame($expected, ColorValue::parse($borderColor));
                }
                $found[] = 'border';
            } elseif (\in_array($operation['type'], ['text-shadow', 'box-shadow'], true)) {
                $this->assertSame($expected, ColorValue::parse($operation['layers'][0]['color']));
                $found[] = $operation['type'];
            }
        }
        $this->assertSame(['box-shadow', 'background', 'border', 'text-shadow'], $found);
    }
}
