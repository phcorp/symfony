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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Css\CurrentColor;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ShadowComputedTest extends TestCase
{
    public function testRelativeLengthsAndOriginSchemeAreInheritedWithoutFreezingCurrentColor()
    {
        $result = new HtmlRenderer()->render('<style>#parent{font-size:16px;color:red;color-scheme:light;text-shadow:1em .5em .25em color-mix(in srgb,light-dark(CanvasText,white),currentColor)}#child{font-size:32px;color:green;color-scheme:dark}</style><div id="parent"><span id="child">word</span></div>', new RenderingContext(400, 300));
        $parent = $result->getComputedStyle($result->getDocument()->getElementById('parent'));
        $child = $result->getComputedStyle($result->getDocument()->getElementById('child'));
        $this->assertStringStartsWith('16px 8px 4px', $parent['text-shadow']);
        $this->assertSame($parent['text-shadow'], $child['text-shadow']);
        $this->assertStringContainsString('currentColor', $child['text-shadow']);
        $color = substr($child['text-shadow'], \strlen('16px 8px 4px '));
        $actual = ColorValue::parse(CurrentColor::replace($color, $child['color']), 'dark');
        $this->assertEqualsWithDelta(0.25098039215686, $actual[0][1], 1e-12);
        $this->assertSame(0.0, $actual[0][0]);
    }

    public function testInvalidLiteralBlurRetainsPreviousDeclarationWhileMathBlurClamps()
    {
        $result = new HtmlRenderer()->render('<style>#a{text-shadow:1px 2px red;text-shadow:1px 2px -1px blue}#b{text-shadow:1px 2px calc(-1px) blue}</style><div id="a">a</div><div id="b">b</div>', new RenderingContext(200, 200));
        $a = $result->getComputedStyle($result->getDocument()->getElementById('a'));
        $b = $result->getComputedStyle($result->getDocument()->getElementById('b'));
        $this->assertSame([[1.0, 0.0, 0.0], 1.0], ColorValue::parse(substr($a['text-shadow'], strrpos($a['text-shadow'], ' ') + 1)));
        $this->assertStringStartsWith('1px 2px 0px', $b['text-shadow']);
    }

    public function testShadowTransitionUsesComputedTargetsWhileOwnRelativeShadowFollowsAnimatedFont()
    {
        $doc = \Dom\HTMLDocument::createFromString('<!doctype html><style>p{font-size:20px;box-shadow:1em 0 red;transition:font-size 1s linear,box-shadow 1s linear}</style><p>word</p>');
        $p = $doc->querySelector('p');
        $resolver = new \Symfony\Component\HtmlRenderer\Css\StyleResolver();
        $timeline = new \Symfony\Component\HtmlRenderer\Animation\Timeline();
        $resolver->resolve($doc, 400, 200, [], $timeline, 0);
        $p->setAttribute('style', 'font-size:40px;box-shadow:2em 0 red');
        $resolver->resolve($doc, 400, 200, [], $timeline, 0);
        $half = $resolver->resolve($doc, 400, 200, [], $timeline, .5)[$p];
        $this->assertSame('30px', $half['font-size']);
        $this->assertStringStartsWith('50px 0px', $half['box-shadow']);
    }

    public function testAnimatedFontAndRegisteredVariableFeedShadowAndPseudoValues()
    {
        $doc = \Dom\HTMLDocument::createFromString('<!doctype html><style>@property --x{syntax:"<length>";inherits:true;initial-value:0px}@keyframes grow{from{font-size:20px;--x:0px}to{font-size:40px;--x:20px}}p{animation:grow 1s linear both;text-shadow:var(--x) 1em red}p::before{content:"before";font-size:8px;box-shadow:1em 0 blue}</style><p><span>word</span></p>');
        $p = $doc->querySelector('p');
        $resolver = new \Symfony\Component\HtmlRenderer\Css\StyleResolver();
        $timeline = new \Symfony\Component\HtmlRenderer\Animation\Timeline();
        $resolver->resolve($doc, 400, 200, [], $timeline, 0);
        $half = $resolver->resolve($doc, 400, 200, [], $timeline, .5);
        $this->assertStringStartsWith('10px 30px', $half[$p]['text-shadow']);
        $this->assertSame($half[$p]['text-shadow'], $half[$doc->querySelector('span')]['text-shadow']);
        $this->assertStringStartsWith('8px 0px', $resolver->getPseudoStyle($p, 'before')['box-shadow']);
    }

    public function testColorAliasesCannotRewriteInterpolationSpacesOrChannelNames()
    {
        $resolver = static fn (string $value): array|false|null => ColorValue::parse($value, 'light', static fn (string $name): ?array => \in_array($name, ['in', 'srgb', 'r'], true) ? [[1.0, 0.0, 0.0], 1.0] : null);
        $mix = ColorValue::atOrigin('color-mix(in srgb,currentColor,in)', 'light', $resolver);
        $this->assertStringStartsWith('color-mix(in srgb, currentColor,', $mix);
        $this->assertSame([[1.0, 0.0, 0.0], 1.0], ColorValue::parse(CurrentColor::replace($mix, 'red')));
        $relative = ColorValue::atOrigin('rgb(from currentColor r g b)', 'light', $resolver);
        $this->assertSame('rgb(from currentColor r g b)', $relative);
    }

    public function testNonzeroUnitlessShadowDeclarationsAreInvalidInStandardsAndQuirksDocuments()
    {
        foreach (['<!doctype html>', ''] as $doctype) {
            $result = new HtmlRenderer()->render($doctype.'<style>#a{text-shadow:1px 2px red;text-shadow:1 2 blue}#b{box-shadow:1px 2px red;box-shadow:0 2 blue}#c{text-shadow:0 0 red}</style><div id="a">a</div><div id="b">b</div><div id="c">c</div>', new RenderingContext(400, 300));
            foreach (['a' => 'text-shadow', 'b' => 'box-shadow'] as $id => $property) {
                $style = $result->getComputedStyle($result->getDocument()->getElementById($id));
                $this->assertArrayHasKey($property, $style);
                $this->assertStringStartsWith('1px 2px', $style[$property]);
                $this->assertSame([[1.0, 0.0, 0.0], 1.0], ColorValue::parse(substr($style[$property], strrpos($style[$property], ' ') + 1)));
            }
            $this->assertStringStartsWith('0px 0px', $result->getComputedStyle($result->getDocument()->getElementById('c'))['text-shadow']);
        }
    }

    public function testSchemeDependentNamedLookupIsFixedAtTheShadowOrigin()
    {
        $lookup = static fn (string $name, string $scheme): ?array => 'white' === $name ? (['light' === $scheme ? [1.0, 0.0, 0.0] : [0.0, 0.0, 1.0], 1.0]) : null;
        $context = new RenderingContext(400, 300, null, null, null, null, [], '', [], null, null, $lookup);
        $result = new HtmlRenderer()->render('<style>#parent{color-scheme:light;text-shadow:1px 2px color-mix(in srgb,white,currentColor)}#child{color-scheme:dark;color:green}</style><div id="parent"><span id="child">text</span></div>', $context);
        $style = $result->getComputedStyle($result->getDocument()->getElementById('child'));
        $color = substr($style['text-shadow'], \strlen('1px 2px 0px '));
        $rgba = ColorValue::parse(CurrentColor::replace($color, $style['color']), 'dark');
        $this->assertSame(.5, $rgba[0][0]);
        $this->assertEqualsWithDelta(0.25098039215686, $rgba[0][1], 1e-12);
        $this->assertSame(0.0, $rgba[0][2]);
    }
}
