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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;

final class DropShadowComputedTest extends TestCase
{
    public function testInheritedLengthsKeepTheDeclaringFontAndReceivingCurrentColor()
    {
        $doc = \Dom\HTMLDocument::createFromString('<!doctype html><style>#p{font-size:20px;color:red;filter:brightness(.5) drop-shadow(1em 2em .5em currentColor) invert(.2)}#c{font-size:10px;color:green;filter:inherit}#p::before{content:"X";font-size:30px;filter:drop-shadow(1em 0 currentColor)}</style><div id="p"><div id="c">X</div></div>');
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($doc, 400, 200);
        $p = $doc->getElementById('p');
        $c = $doc->getElementById('c');
        $this->assertSame('brightness(.5) drop-shadow(20px 40px 10px currentColor) invert(.2)', $styles[$p]['filter']);
        $this->assertSame($styles[$p]['filter'], $styles[$c]['filter']);
        $this->assertSame('drop-shadow(30px 0px 0px currentColor)', $resolver->getPseudoStyle($p, 'before')['filter']);
        $this->assertNotSame($styles[$p]['color'], $styles[$c]['color']);
    }

    public function testKeyframeRelativeLengthsFollowTheAnimatedFont()
    {
        $doc = \Dom\HTMLDocument::createFromString('<!doctype html><style>@keyframes f{from{font-size:20px;filter:drop-shadow(1em 0 red)}to{font-size:40px;filter:drop-shadow(2em 0 blue)}}p{font-size:20px;animation:f 1s linear both}</style><p>X</p>');
        $p = $doc->querySelector('p');
        $resolver = new StyleResolver();
        $timeline = new \Symfony\Component\HtmlRenderer\Animation\Timeline();
        $resolver->resolve($doc, 400, 200, [], $timeline, 0);
        $half = $resolver->resolve($doc, 400, 200, [], $timeline, .5)[$p];
        $this->assertStringContainsString('45px', $half['filter']);
        $this->assertStringNotContainsString('em', $half['filter']);
    }

    public function testTransitionInterpolatesComputedTargets()
    {
        $doc = \Dom\HTMLDocument::createFromString('<!doctype html><style>p{font-size:20px;filter:drop-shadow(1em 0 red);transition:filter 1s linear}</style><p>X</p>');
        $p = $doc->querySelector('p');
        $resolver = new StyleResolver();
        $timeline = new \Symfony\Component\HtmlRenderer\Animation\Timeline();
        $resolver->resolve($doc, 400, 200, [], $timeline, 0);
        $p->setAttribute('style', 'filter:drop-shadow(2em 0 red)');
        $resolver->resolve($doc, 400, 200, [], $timeline, 0);
        $half = $resolver->resolve($doc, 400, 200, [], $timeline, .5)[$p];
        $this->assertStringContainsString('30px', $half['filter']);
    }

    public function testOriginSchemeIsFrozenWithoutFreezingCurrentColor()
    {
        $doc = \Dom\HTMLDocument::createFromString('<!doctype html><style>#p{font-size:20px;color:red;color-scheme:light;filter:drop-shadow(1em 0 color-mix(in srgb, light-dark(CanvasText, white), currentColor))}#c{filter:inherit;font-size:10px;color:green;color-scheme:dark}</style><div id="p"><div id="c">X</div></div>');
        $styles = new StyleResolver()->resolve($doc, 400, 200);
        $parent = $styles[$doc->getElementById('p')];
        $child = $styles[$doc->getElementById('c')];
        $this->assertSame($parent['filter'], $child['filter']);
        $this->assertStringContainsString('20px', $child['filter']);
        $this->assertStringContainsString('currentColor', $child['filter']);
        $this->assertStringNotContainsString('light-dark', $child['filter']);
    }

    public function testColorOnlyFiltersRemainByteExact()
    {
        $doc = \Dom\HTMLDocument::createFromString('<!doctype html><p style="filter:brightness(.5) invert(.2)">X</p>');
        $styles = new StyleResolver()->resolve($doc, 400, 200);
        $this->assertSame('brightness(.5) invert(.2)', $styles[$doc->querySelector('p')]['filter']);
    }

    public function testMathematicalBlurClampsAndDropShadowRejectsMultipleLayers()
    {
        $doc = \Dom\HTMLDocument::createFromString('<!doctype html><p id="math" style="filter:drop-shadow(1px 2px calc(-3px) red)">X</p><p id="literal" style="filter:drop-shadow(1px 2px -3px red)">X</p><p id="layers" style="filter:drop-shadow(1px 2px red, 3px 4px blue)">X</p><p id="spread" style="filter:drop-shadow(1px 2px 3px 4px red)">X</p>');
        $styles = new StyleResolver()->resolve($doc, 400, 200);
        $this->assertStringStartsWith('drop-shadow(1px 2px 0px ', $styles[$doc->getElementById('math')]['filter']);
        foreach (['literal', 'layers', 'spread'] as $id) {
            $this->assertArrayNotHasKey('filter', $styles[$doc->getElementById($id)]);
        }
    }

    public function testUnitlessExtensionUsesTheExistingAxisPolicyOnlyWhenEnabled()
    {
        $metrics = new class implements \Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface {
            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return '' === $unit ? $number * ($vertical ? 16 : 8) : $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?\Symfony\Component\HtmlRenderer\Font\FontStyle $font = null): float
            {
                return $length;
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
        $doc = \Dom\HTMLDocument::createFromString('<!doctype html><p style="filter:drop-shadow(1 2 red)">X</p>');
        $p = $doc->querySelector('p');
        $standard = new StyleResolver()->resolve($doc, 400, 200);
        $this->assertArrayNotHasKey('filter', $standard[$p]);
        $resolver = new StyleResolver(new \Symfony\Component\HtmlRenderer\Resource\ResourceLoader(), new \Symfony\Component\HtmlRenderer\Font\FontStyle(), new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer(), [], '', [], null, null, $metrics, true);
        $styles = $resolver->resolve($doc, 400, 200);
        $this->assertStringStartsWith('drop-shadow(8px 32px 0px ', $styles[$p]['filter']);
    }

    public function testMixedUnitKeyframesResolveAfterInterpolation()
    {
        $doc = \Dom\HTMLDocument::createFromString('<!doctype html><style>@keyframes f{from{filter:drop-shadow(1em 0 red)}to{filter:drop-shadow(40px 0 blue)}}p{font-size:20px;animation:f 1s linear both}</style><p>X</p>');
        $p = $doc->querySelector('p');
        $resolver = new StyleResolver();
        $timeline = new \Symfony\Component\HtmlRenderer\Animation\Timeline();
        $resolver->resolve($doc, 400, 200, [], $timeline, 0);
        $half = $resolver->resolve($doc, 400, 200, [], $timeline, .5)[$p];
        $this->assertStringContainsString('30px', $half['filter']);
        $this->assertStringNotContainsString('em', $half['filter']);
    }

    public function testSpatialFilterAdmissionPrecedesMeasurementWork()
    {
        $measure = new class implements \Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface {
            public array $queries = [];

            public function measure(string $text, \Symfony\Component\HtmlRenderer\Font\FontStyle $font): \Symfony\Component\HtmlRenderer\Font\TextMetrics
            {
                $this->queries[] = [$text, get_object_vars($font)];

                return new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer()->measure($text, $font);
            }
        };
        $resolve = static function (string $filter) use ($measure): array {
            $measure->queries = [];
            $doc = \Dom\HTMLDocument::createFromString('<!doctype html><p style="filter:'.$filter.'">X</p>');
            $resolver = new StyleResolver(new \Symfony\Component\HtmlRenderer\Resource\ResourceLoader(), new \Symfony\Component\HtmlRenderer\Font\FontStyle(), $measure);
            $styles = $resolver->resolve($doc, 400, 200);

            return [$styles[$doc->querySelector('p')], $measure->queries];
        };
        [, $baselineQueries] = $resolve('none');
        foreach ([127, 128] as $count) {
            [$style] = $resolve(implode(' ', array_fill(0, $count, 'drop-shadow(1px 0 red)')));
            $this->assertSame($count, substr_count($style['filter'], 'drop-shadow('));
        }
        [$style, $queries] = $resolve(implode(' ', array_fill(0, 129, 'drop-shadow(1ch 0 red)')));
        $this->assertArrayNotHasKey('filter', $style);
        $this->assertSame($baselineQueries, $queries);
        $prefix = 'drop-shadow(1px ';
        $suffix = '0 red)';
        foreach ([65536, 65537] as $bytes) {
            $filter = $prefix.str_repeat(' ', $bytes - \strlen($prefix) - \strlen($suffix)).$suffix;
            $this->assertSame($bytes, \strlen($filter));
            [$style, $queries] = $resolve($filter);
            if (65536 === $bytes) {
                $this->assertStringStartsWith('drop-shadow(1px 0px 0px ', $style['filter']);
            } else {
                $this->assertArrayNotHasKey('filter', $style);
                $this->assertSame($baselineQueries, $queries);
            }
        }
        [$style] = $resolve('drop-shadow(10% 0 red)');
        $this->assertArrayNotHasKey('filter', $style);
    }
}
