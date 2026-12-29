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
use Symfony\Component\HtmlRenderer\Css\ColorSpace;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedColorValueTest extends TestCase
{
    #[DataProvider('provideOpaqueColors')]
    public function testExistingSrgbGamutMappingRetainsItsReferenceValues(string $value, string $expected, string $scheme)
    {
        $color = ColorValue::parse($value, $scheme);
        $this->assertIsArray($color);
        $mapped = [ColorSpace::mapToSrgbGamut($color[0]), $color[1]];
        $this->assertSame($expected, ColorValue::stringify($mapped));
    }

    public static function provideOpaqueColors(): iterable
    {
        foreach (json_decode(file_get_contents(__DIR__.'/../Fixtures/RetiredValueColors.json'), true, 512, \JSON_THROW_ON_ERROR) as $name => $row) {
            yield $name => [$row['value'], $row['expectedHex'], $row['scheme']];
        }
    }

    #[DataProvider('provideInvalidColors')]
    public function testInvalidColorsRemainInvalid(string $value)
    {
        $this->assertFalse(ColorValue::parse($value, 'dark'));
    }

    public static function provideInvalidColors(): iterable
    {
        yield 'unknown name' => ['notacolor'];
        yield 'bad hex' => ['#ff555'];
        yield 'palette out of range' => ['256'];
        yield 'rgb too short' => ['rgb(1 2)'];
        yield 'hsl too short' => ['hsl(1 2)'];
        yield 'rgb bad channel' => ['rgb(a b c)'];
        yield 'hsl bad angle unit' => ['hsl(10px 50% 50%)'];
        yield 'hwb legacy commas' => ['hwb(120, 0%, 0%)'];
        yield 'hwb too short' => ['hwb(120 0%)'];
        yield 'two alphas' => ['rgb(1 2 3 / 1 / 1)'];
        yield 'color unknown space' => ['color(cmyk 0 0 0)'];
        yield 'color no space' => ['color(1 0 0)'];
        yield 'oklch legacy commas' => ['oklch(0.5, 0.1, 30)'];
        yield 'lab hue unit' => ['lab(50 10deg 10)'];
        yield 'light-dark one argument' => ['light-dark(red)'];
        yield 'color-mix one color' => ['color-mix(in srgb, red)'];
        yield 'color-mix invalid color' => ['color-mix(in srgb, red, nope)'];
        yield 'contrast-color invalid color' => ['contrast-color(nope)'];
        yield 'math mixing a percentage and a number' => ['rgb(calc(50% + 2) 0 0)'];
        yield 'color-mix unknown space' => ['color-mix(in nope, red, blue)'];
        yield 'color-mix hue method of a rectangular space' => ['color-mix(in srgb longer hue, red, blue)'];
        yield 'color-mix percentage over 100' => ['color-mix(in srgb, red 120%, blue)'];
        yield 'color-mix percentages of 0' => ['color-mix(in srgb, red 0%, blue 0%)'];
        yield 'relative too short' => ['rgb(from #ff8800 r g)'];
        yield 'relative invalid origin' => ['rgb(from nope r g b)'];
        yield 'relative unknown keyword' => ['rgb(from #ff8800 q g b)'];
        yield 'relative color unknown space' => ['color(from red cmyk r g b)'];
        yield 'unknown tailwind family' => ['nope-500'];
    }

    public function testTransparencyAndAbsentPaintRetainDistinctRepresentations()
    {
        $this->assertSame([[0.0, 0.0, 0.0], 0.0], ColorValue::parse('transparent'));
        $this->assertNull(ColorValue::parse('none'));
        $this->assertNull(ColorValue::parse('initial'));
        $this->assertFalse(new CssParser()->supports('(color:none)'));
        $this->assertTrue(new CssParser()->supports('(color:initial)'));
    }

    public function testTerminalPaletteAliasesRequireAnExplicitStandaloneContext()
    {
        foreach (['bright-red' => '#ff0000', 'bright_red' => '#ff0000', '33' => '#0087ff', 'emerald-500' => '#10b981'] as $value => $expected) {
            $html = '<!doctype html><style>#b{color:#123456;color:'.$value.'}</style><p id="b">X</p>';
            $renderer = new HtmlRenderer();
            $default = $renderer->render($html, new RenderingContext(100, 100));
            $this->assertSame('#123456', $default->getComputedStyle($default->getDocument()->getElementById('b'))['color']);
            $custom = $renderer->render($html, new RenderingContext(100, 100, null, null, null, null, [], null, [$value => $expected]));
            $this->assertSame($expected, $custom->getComputedStyle($custom->getDocument()->getElementById('b'))['color']);
        }
    }

    public function testColorSupportsUsesTheDeclarationGrammar()
    {
        $parser = new CssParser();
        foreach (['color', 'background-color'] as $property) {
            foreach (['inherit', 'initial', 'unset', 'revert', 'revert-layer', 'var(--x)', 'currentcolor', 'transparent'] as $value) {
                $this->assertTrue($parser->supports('('.$property.':'.$value.')'), $property.':'.$value);
            }
            foreach (['none', 'notacolor', '1px', 'calc(1px + 2px)', '"var(--x)"'] as $value) {
                $this->assertFalse($parser->supports('('.$property.':'.$value.')'), $property.':'.$value);
            }
        }
        $result = new HtmlRenderer()->render('<!doctype html><style>#b{width:4px;height:4px}@supports(color:initial){#b{width:12px}}@supports(background-color:var(--future)){#b{height:8px}}</style><div id="b"></div>', new RenderingContext(100, 100));
        $bounds = $result->getBounds($result->getDocument()->getElementById('b'))[0];
        $this->assertSame([12.0, 8.0], [$bounds->width, $bounds->height]);
    }

    public function testQuotedFunctionNamesDoNotDeferInvalidDeclarations()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}#b{width:20px;width:"var(--x)";border:1px solid blue;border:"var(--border)";color:#123456;color:"var(--color)";background-color:#abcdef;background-color:"env(--background)"}</style><div id="b"></div>', new RenderingContext(400, 100));
        $b = $result->getDocument()->getElementById('b');
        $style = $result->getComputedStyle($b);
        $this->assertSame(22.0, $result->getBounds($b)[0]->width);
        $this->assertSame('solid', $style['border-top-style']);
        $this->assertSame('#123456', $style['color']);
        $this->assertSame('#abcdef', $style['background-color']);
    }

    public function testQuotedContentQuotesAndFontFamiliesStayLiteral()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}#b{font:italic 16px/16px "var(--family)"}#b::before{content:"var(--x)"}q{quotes:"var(--open)" "env(--close)"}</style><div id="b"><q>Q</q></div>', new RenderingContext(400, 100));
        $style = $result->getComputedStyle($result->getDocument()->getElementById('b'));
        $this->assertSame('"var(--family)"', $style['font-family']);
        $this->assertSame('italic', $style['font-style']);
        $this->assertSame('16px', $style['font-size']);
        $this->assertSame('16px', $style['line-height']);
        $texts = array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']);
        $this->assertSame('var(--x)var(--open)Qenv(--close)', implode('', array_column($texts, 'text')));
    }
}
