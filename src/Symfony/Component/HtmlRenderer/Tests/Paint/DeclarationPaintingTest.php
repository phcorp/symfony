<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Paint;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Paint\Filter;
use Symfony\Component\HtmlRenderer\Paint\GradientGeometry;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class DeclarationPaintingTest extends TestCase
{
    #[DataProvider('provideBorders')]
    public function testBorderGeometryAndPaint(string $css, array $widths, array $styles, string $color)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="p" style="width:100px;height:50px;'.$css.'"></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(300, 200, null, null, null, null, [], '', [], null, null, null, true));
        $bounds = $result->getBounds($document->getElementById('p'))[0];
        $this->assertSame(100.0 + $widths[1] + $widths[3], $bounds->width);
        $this->assertSame(50.0 + $widths[0] + $widths[2], $bounds->height);
        $borders = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'border' === $op['type']));
        if (0.0 === array_sum($widths)) {
            $this->assertSame([], $borders);

            return;
        }
        $this->assertCount(1, $borders);
        $border = $borders[0];
        foreach (['top', 'right', 'bottom', 'left'] as $index => $side) {
            $this->assertSame($widths[$index], $border['sides'][$side]['thickness'] ?? $border['thickness']);
            if ($widths[$index] > 0) {
                $this->assertSame($styles[$index], $border['sides'][$side]['style'] ?? $border['style']);
            }
        }
        $this->assertSame(ColorValue::parse($color), ColorValue::parse($border['color']));
    }

    public static function provideBorders(): iterable
    {
        yield 'testBorderShorthand solid' => ['border:1px solid red', [1.0, 1.0, 1.0, 1.0], ['solid', 'solid', 'solid', 'solid'], 'red'];
        yield 'testBorderShorthand double' => ['border:double', [3.0, 3.0, 3.0, 3.0], ['double', 'double', 'double', 'double'], '#000000'];
        yield 'testBorderShorthand none' => ['border:none', [0.0, 0.0, 0.0, 0.0], [], ''];
        yield 'testBorderShorthand zero' => ['border:0', [0.0, 0.0, 0.0, 0.0], [], ''];
        yield 'testBorderShorthand hidden' => ['border:1px hidden', [0.0, 0.0, 0.0, 0.0], [], ''];
        yield 'testBorderShorthand dashed' => ['border:5px dashed', [5.0, 5.0, 5.0, 5.0], ['dashed', 'dashed', 'dashed', 'dashed'], '#000000'];
        yield 'testBorderShorthand invalid' => ['border:1px wavy', [0.0, 0.0, 0.0, 0.0], [], ''];
        yield 'testBorderLonghands double' => ['border-style:double;border-color:blue', [3.0, 3.0, 3.0, 3.0], ['double', 'double', 'double', 'double'], 'blue'];
        yield 'testBorderLonghands two widths' => ['border:1px solid;border-width:1 0', [1.0, 0.0, 1.0, 0.0], ['solid', 'solid', 'solid', 'solid'], '#000000'];
        yield 'testBorderLonghands independent top and left' => ['border-top:1px double red;border-left:solid', [1.0, 0.0, 0.0, 3.0], ['double', 'none', 'none', 'solid'], 'red'];
        yield 'testBorderLonghands per side style' => ['border:1px solid;border-style:solid dashed double none', [1.0, 1.0, 1.0, 0.0], ['solid', 'dashed', 'double', 'none'], '#000000'];
        yield 'testBorderLonghands thick' => ['border:1px solid;border-top-width:thick', [5.0, 1.0, 1.0, 1.0], ['solid', 'solid', 'solid', 'solid'], '#000000'];
        yield 'testBorderLonghands bottom none' => ['border:1px solid;border-bottom:none', [1.0, 1.0, 0.0, 1.0], ['solid', 'solid', 'none', 'solid'], '#000000'];
        yield 'testBorderLonghands all none' => ['border:1px solid;border-style:none', [0.0, 0.0, 0.0, 0.0], [], ''];
        yield 'testLogicalBorderSides block' => ['border-block:1px double red', [1.0, 0.0, 1.0, 0.0], ['double', 'none', 'double', 'none'], 'red'];
        yield 'testLogicalBorderSides inline end none' => ['border-inline:1px solid;border-inline-end:none', [0.0, 0.0, 0.0, 1.0], ['none', 'none', 'none', 'solid'], '#000000'];
        yield 'testLogicalBorderSides mixed' => ['border-block-start:thin solid;border-block-end:1px solid;border-inline-start:1px solid', [1.0, 0.0, 1.0, 1.0], ['solid', 'none', 'solid', 'solid'], '#000000'];
        yield 'testAWidthOfZeroBeforeAStyleKeepsTheSideOff' => ['border-width:0;border-style:solid;border-color:#e5e7eb', [0.0, 0.0, 0.0, 0.0], [], ''];
        yield 'testAWidthOfZeroBeforeAStyleKeepsTheSideOff explicit top' => ['border-width:0;border-style:solid;border-top-width:1px', [1.0, 0.0, 0.0, 0.0], ['solid', 'solid', 'solid', 'solid'], '#000000'];
        yield 'testAWidthOfZeroBeforeAStyleKeepsTheSideOff medium' => ['border-style:solid', [3.0, 3.0, 3.0, 3.0], ['solid', 'solid', 'solid', 'solid'], '#000000'];
        yield 'testAWidthOfZeroBeforeAStyleKeepsTheSideOff later shorthand' => ['border-width:0;border:1px solid', [1.0, 1.0, 1.0, 1.0], ['solid', 'solid', 'solid', 'solid'], '#000000'];
        yield 'testATransparentBorderKeepsItsRoom' => ['border:1px solid transparent', [1.0, 1.0, 1.0, 1.0], ['solid', 'solid', 'solid', 'solid'], 'transparent'];
        yield 'testATransparentBorderKeepsItsRoom rgba' => ['border:1px solid;border-color:rgb(0 0 0 / 0)', [1.0, 1.0, 1.0, 1.0], ['solid', 'solid', 'solid', 'solid'], 'rgb(0 0 0 / 0)'];
        yield 'testATransparentBorderKeepsItsRoom later color' => ['border:1px solid transparent;border-color:red', [1.0, 1.0, 1.0, 1.0], ['solid', 'solid', 'solid', 'solid'], 'red'];
    }

    public function testRadiusIsIndependentOfDeclarationOrderAndBorderStyle()
    {
        foreach (['border:1px solid;border-radius:4px', 'border-radius:4px;border:1px solid', 'border:double;border-radius:4px'] as $css) {
            $ops = self::borderOperations($css);
            $this->assertSame([[4.0, 4.0], [4.0, 4.0], [4.0, 4.0], [4.0, 4.0]], $ops[0]['radii']);
        }
        $this->assertArrayNotHasKey('radii', self::borderOperations('border:solid;border-radius:0')[0]);
        $this->assertSame([], self::borderOperations('border-radius:4px'));
        $this->assertSame([[4.0, 4.0], [4.0, 4.0], [4.0, 4.0], [4.0, 4.0]], self::borderOperations('border:1px solid;border-radius:4px;border-radius:big')[0]['radii'] ?? []);
    }

    public function testOutlinesRemainSeparateFromBordersAndDoNotChangeTheirColor()
    {
        foreach ([['border:1px solid red;outline:2px solid cyan', -2.0, 106.0, '#ff0000', '#00ffff'], ['border:1px solid;outline-style:dashed;outline-color:green', -3.0, 108.0, '#000000', '#008000'], ['border:1px solid;outline:1px solid red', -1.0, 104.0, '#000000', '#ff0000']] as [$css, $x, $width, $borderColor, $outlineColor]) {
            $ops = self::borderOperations($css);
            $this->assertCount(2, $ops);
            $this->assertSame([$borderColor, $outlineColor], array_column($ops, 'color'));
            $this->assertSame(0.0, $ops[0]['x']);
            $this->assertSame($x, $ops[1]['x']);
            $this->assertSame(102.0, $ops[0]['width']);
            $this->assertSame($width, $ops[1]['width']);
        }
        $ops = self::borderOperations('border:1px solid red;outline:none');
        $this->assertCount(1, $ops);
        $this->assertSame('#ff0000', $ops[0]['color']);
        $ops = self::borderOperations('outline:2px solid cyan');
        $this->assertCount(1, $ops);
        $this->assertSame('#00ffff', $ops[0]['color']);
        $this->assertSame([], self::borderOperations('outline:1px none red'));
        $this->assertSame([], self::borderOperations('outline:0 solid red'));
        $ops = self::borderOperations('outline:1px dashed red;outline-offset:2');
        $this->assertSame(-3.0, $ops[0]['x']);
        $this->assertSame('dashed', $ops[0]['style']);
        $this->assertSame('#ff0000', $ops[0]['color']);
    }

    #[DataProvider('provideOutlineDeclarations')]
    public function testOutlineDeclarationGeometryAndTransparency(string $css, int $visibleCount, ?float $x, ?float $thickness)
    {
        $visible = [];
        foreach (self::borderOperations($css) as $operation) {
            if ('border' !== $operation['type']) {
                continue;
            }
            $rgba = ColorValue::parse($operation['color']);
            $this->assertIsArray($rgba);
            if ($rgba[1] > 0) {
                $visible[] = $operation;
            }
        }
        $this->assertCount($visibleCount, $visible);
        if (null !== $x) {
            $this->assertSame($x, $visible[array_key_last($visible)]['x']);
            $this->assertSame($thickness, $visible[array_key_last($visible)]['thickness']);
        }
    }

    public static function provideOutlineDeclarations(): iterable
    {
        yield 'testOutlines original dashed' => ['outline:1px dashed red;outline-offset:2', 1, -3.0, 1.0];
        yield 'testOutlines keyword thick' => ['outline-style:solid;outline-width:thick', 1, -5.0, 5.0];
        yield 'testOutlines none' => ['outline:1px none red', 0, null, null];
        yield 'testOutlines zero' => ['outline:0 solid red', 0, null, null];
        yield 'testOutlines separate zero offset' => ['border:1px solid;outline:1px solid red', 2, -1.0, 1.0];
        yield 'testOutlines separate offset' => ['border:1px solid;outline:1px solid red;outline-offset:1', 2, -2.0, 1.0];
        yield 'testOutlines source px ring' => ['border:1px solid;outline:2px solid red;outline-offset:2px', 2, -4.0, 2.0];
        yield 'testOutlines fractional rem' => ['outline:1px solid;outline-offset:.5rem', 1, -9.0, 1.0];
        yield 'testOutlines transparent shorthand' => ['outline:2px solid transparent;outline-offset:2px', 0, null, null];
        yield 'testOutlines transparent function' => ['outline-style:solid;outline-color:rgb(0 0 0 / 0)', 0, null, null];
        yield 'testOutlines transparent around border' => ['border:1px solid;outline:2px solid transparent;outline-offset:3', 1, 0.0, 1.0];
    }

    public function testOriginalImageResourceAndAllBackgroundLayersAreRetained()
    {
        $data = file_get_contents(__DIR__.'/../Fixtures/quadrants.png');
        $loaded = [];
        $loader = new ResourceLoader(static function (string $url) use (&$loaded, $data): ?string {
            $loaded[] = $url;

            return 'quadrants.png' === $url ? $data : null;
        });
        $ops = self::imageOperations('background-image:url("quadrants.png"), linear-gradient(red, blue)', $loader);
        $this->assertSame(['gradient', 'background-image'], array_column($ops, 'type'));
        $this->assertSame($data, $ops[1]['data']);
        $this->assertSame(['quadrants.png'], $loaded);
        $ops = self::imageOperations('background-image:url(quadrants.png)', $loader);
        $this->assertSame(['background-image'], array_column($ops, 'type'));
        $this->assertSame($data, $ops[0]['data']);
        $ops = self::imageOperations('background:navy url(quadrants.png) center / contain no-repeat', $loader);
        $image = array_values(array_filter($ops, static fn (array $op): bool => 'background-image' === $op['type']))[0];
        $this->assertSame($data, $image['data']);
        $this->assertSame(32.0, $image['pattern']['x']['size']);
        $this->assertSame(32.0, $image['pattern']['y']['size']);
        $this->assertSame(1, $image['pattern']['x']['count']);
        $this->assertSame([], self::imageOperations('background-image:url(nowhere.png)', $loader));
        $this->assertContains('nowhere.png', $loaded);
        $this->assertSame([], self::imageOperations('background-image:url(quadrants.png);background-image:none', $loader));
    }

    public function testGradientColorSpaceRetainsTheOriginalMidpointMeaningWithoutBakedStops()
    {
        $ops = self::imageOperations('background-image:linear-gradient(to right in hsl longer hue, #ff0000, #0000ff)');
        $this->assertCount(1, $ops);
        $this->assertSame('gradient', $ops[0]['type']);
        $this->assertSame('hsl', $ops[0]['gradient']['space']);
        $this->assertSame('longer', $ops[0]['gradient']['hue']);
        $this->assertSame([1.0, 0.0], $ops[0]['gradient']['direction']);
        $this->assertSame([[0.0, 1.0, 0.0], 1.0], GradientGeometry::sample($ops[0]['gradient'], 40, 16));
        $ops = self::imageOperations('background-image:linear-gradient(in srgb, #ff0000, #0000ff)');
        $this->assertCount(2, $ops[0]['gradient']['stops']);
        $this->assertSame([], self::imageOperations('background-image:linear-gradient(in oklab longer hue, red, blue)'));
    }

    public function testFilterFunctionsRetainOrderUnitsAndDefaultAmounts()
    {
        $this->assertSame([['grayscale', 0.5], ['hue-rotate', 180.0], ['brightness', 1.0], ['invert', 0.25]], Filter::parse('grayscale(50%) hue-rotate(0.5turn) brightness() invert(0.25)')->functions);
        $this->assertSame([['invert', 1.0]], Filter::parse('invert(1)')->functions);
        $this->assertNull(Filter::parse('none'));
        $this->assertNull(Filter::parse('grayscale(-1)'));
        $this->assertSame(['sepia(1)', ''], Filter::split('sepia(1) blur(2px)'));
        [$unsupported, $shadow] = Filter::split('sepia(1) url(#f)');
        $this->assertNull(Filter::parse($unsupported));
        $this->assertSame('', $shadow);
        $this->assertNull(Filter::parse('hue-rotate(10px)'));
        $this->assertNull(Filter::parse('brightness(1, 2)'));
        $this->assertSame(['sepia(1)', '2ch 1 red'], Filter::split('drop-shadow(2ch 1 red) sepia(1)'));
    }

    public function testShadowBlurSpreadAndNegativeSpreadRemainPaintOnly()
    {
        foreach ([['1ch 1 2ch 1ch red', 16.0, 8.0], ['1ch 1 0 -2ch red', 0.0, -16.0]] as [$value, $blur, $spread]) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="p" style="width:40px;height:20px;box-shadow:'.$value.'"></div><div id="next" style="height:10px"></div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], '', [], null, null, null, true));
            $shadows = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'box-shadow' === $operation['type']));
            $this->assertCount(1, $shadows);
            $this->assertSame(8.0, $shadows[0]['layers'][0]['x']);
            $this->assertSame(1.0, $shadows[0]['layers'][0]['y']);
            $this->assertSame($blur, $shadows[0]['layers'][0]['blur']);
            $this->assertSame($spread, $shadows[0]['layers'][0]['spread']);
            $this->assertSame(20.0, $result->getBounds($document->getElementById('p'))[0]->height);
            $this->assertSame(20.0, $result->getBounds($document->getElementById('next'))[0]->y);
        }
    }

    public function testOpacityAndInvertHaveActualPaintEffects()
    {
        foreach (['0.5' => [0.5], '50%' => [0.5], '1' => [], 'half' => []] as $value => $expected) {
            $result = (new HtmlRenderer())->render('<div style="opacity:'.$value.'">X</div>', new RenderingContext(200, 100, null, null, null, null, [], ''));
            $groups = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'push-opacity' === $op['type']));
            $this->assertSame($expected, array_column($groups, 'opacity'));
        }
        foreach (['invert(1)' => [[['invert', 1.0]]], 'invert()' => [[['invert', 1.0]]], 'none' => [], 'blur(2px)' => []] as $value => $expected) {
            $result = (new HtmlRenderer())->render('<div style="filter:'.$value.'">X</div>', new RenderingContext(200, 100, null, null, null, null, [], ''));
            $groups = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'push-filter' === $op['type']));
            $this->assertSame($expected, array_column($groups, 'functions'));
        }
        $this->assertSame([0, 255, 255], Filter::parse('invert(1)')->apply([255, 0, 0]));
    }

    public function testOriginalDropShadowInputsRetainSeparateOrderedFilterAndBoxEffects()
    {
        foreach ([['filter:drop-shadow(2ch 1 red) sepia(1)', false], ['filter:drop-shadow(2ch 1 red);box-shadow:3ch 1 blue', true]] as [$css, $boxShadow]) {
            $result = (new HtmlRenderer())->render('<div style="width:40px;height:20px;background:white;'.$css.'"></div>', new RenderingContext(200, 100, null, null, null, null, [], '', [], null, null, null, true));
            $operations = $result->getDisplayList()->getOperations();
            $drops = array_values(array_filter($operations, static fn (array $operation): bool => 'push-drop-shadow' === $operation['type']));
            $this->assertCount(1, $drops);
            $this->assertSame([16.0, 1.0, 0.0], [$drops[0]['x'], $drops[0]['y'], $drops[0]['blur']]);
            $this->assertSame([[1.0, 0.0, 0.0], 1.0], ColorValue::parse($drops[0]['color']));
            $boxes = array_values(array_filter($operations, static fn (array $operation): bool => 'box-shadow' === $operation['type']));
            if ($boxShadow) {
                $this->assertCount(1, $boxes);
                $this->assertSame(24.0, $boxes[0]['layers'][0]['x']);
            } else {
                $this->assertSame([], $boxes);
                $this->assertSame(['push-filter', 'push-drop-shadow'], \array_slice(array_column($operations, 'type'), 0, 2));
            }
        }
    }

    #[DataProvider('provideTransforms')]
    public function testTransformsRetainTheGenericMatrixRatherThanMutatingCssInsets(string $css, array $expected)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="p" style="width:10px;height:16px;'.$css.'">X</div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], '', [], null, null, null, true));
        $transforms = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'push-transform' === $operation['type']));
        $this->assertCount(1, $transforms);
        $this->assertSame($expected, $transforms[0]['matrix']);
        if (str_contains($css, 'right:2;')) {
            $this->assertSame('2', $result->getComputedStyle($document->getElementById('p'))['right']);
        }
    }

    public static function provideTransforms(): iterable
    {
        yield 'testTranslationsAndOverline translation' => ['transform:translate(2ch, 1)', [1.0, 0.0, 0.0, 1.0, 16.0, 1.0]];
        yield 'testTranslationsAndOverline scaled translate3d' => ['position:relative;transform:scale(2) translate3d(2ch, 1, 0)', [2.0, 0.0, 0.0, 2.0, 27.0, -6.0]];
        yield 'testTranslationsAndOverline absolute right' => ['position:absolute;right:2;transform:translateX(1)', [1.0, 0.0, 0.0, 1.0, 1.0, 0.0]];
        yield 'testTranslationsAndOverline sidebar' => ['position:fixed;left:0;transform:translateX(calc(0px - min(10ch, 80vw) - 1ch))', [1.0, 0.0, 0.0, 1.0, -88.0, 0.0]];
        yield 'testTranslationsAndOverline own percentage' => ['position:absolute;left:50%;transform:translate(-50%, 1)', [1.0, 0.0, 0.0, 1.0, -5.0, 1.0]];
    }

    public function testOriginalRotationKeepsFlowBoundsAndCarriesTheAffinePaintMatrix()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="p" style="width:10px;height:16px;transform:rotate(5deg)">X</div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], ''));
        $bounds = $result->getBounds($document->getElementById('p'))[0];
        $this->assertSame([0.0, 0.0, 10.0, 16.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        $transforms = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'push-transform' === $operation['type']));
        $angle = deg2rad(5);
        foreach ([cos($angle), sin($angle), -sin($angle), cos($angle), 5 - 5 * cos($angle) + 8 * sin($angle), 8 - 5 * sin($angle) - 8 * cos($angle)] as $index => $value) {
            $this->assertEqualsWithDelta($value, $transforms[0]['matrix'][$index], 1.0E-12);
        }
    }

    public function testMathInsetsUseContainingBlockPercentages()
    {
        foreach ([100 => 10.0, 4 => 1.0] as $height => $top) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="p" style="position:absolute;inset:max(1, 10%) 5% auto;left:calc(50% - 2ch)">X</div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(200, $height, null, null, null, null, [], '', [], null, null, null, true));
            $bounds = $result->getBounds($document->getElementById('p'))[0];
            $this->assertSame(84.0, $bounds->x);
            $this->assertSame($top, $bounds->y);
            $this->assertSame(106.0, $bounds->width);
        }
    }

    private static function borderOperations(string $css): array
    {
        $result = (new HtmlRenderer())->render('<div style="width:100px;height:50px;'.$css.'"></div>', new RenderingContext(300, 200, null, null, null, null, [], '', [], null, null, null, true));

        return $result->getDisplayList()->getOperations();
    }

    private static function imageOperations(string $css, ?ResourceLoader $loader = null): array
    {
        $result = (new HtmlRenderer())->render('<div style="width:80px;height:32px;'.htmlspecialchars($css, \ENT_QUOTES).'"></div>', new RenderingContext(160, 80, null, $loader, null, null, [], ''));

        return $result->getDisplayList()->getOperations();
    }
}
