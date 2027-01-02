<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Font;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class NormalLineHeightTest extends TestCase
{
    public function testFamilyOnlyFirstLetterRestoresPreferredNormalFromPartialStyle()
    {
        $provider = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return new TextMetrics((preg_match_all('/\\X/u', $text) ?: 0) * 8, 14, 3, null, null, 'B' === $font->family ? 22 : null);
            }
        };
        $result = new HtmlRenderer()->render('<!doctype html><style>p{font-family:A;font-size:16px;line-height:normal;margin:0}#target::first-letter{font-family:B}</style><p id="target">Ab</p><p id="plain">Cd</p><p style="font-family:B">Ef</p>', new RenderingContext(400, 400, $provider));
        $this->assertSame(22.0, $this->text($result->getDisplayList()->getOperations(), 'A')['height']);
        $this->assertSame(19.203125, $this->text($result->getDisplayList()->getOperations(), 'Cd')['height']);
        $this->assertSame(22.0, $this->text($result->getDisplayList()->getOperations(), 'Ef')['height']);
    }

    public function testPreferredQueryRemeasuresDifferentFontsAndEachResolution()
    {
        $provider = new class implements TextMeasurerInterface {
            public float $height = 18;

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $extra = ('Tall' === $font->family ? 4 : 0) + ('small-caps' === $font->variantCaps ? 2 : 0);

                return new TextMetrics(8, 14, 3, null, null, $this->height + $extra);
            }
        };
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p{line-height:normal}#pseudo::before{content:"x";font-family:Tall;font-variant-caps:small-caps}</style><p id="a">a</p><p id="b" style="font-family:Tall">b</p><p id="c" style="font-variant-caps:small-caps">c</p><p id="reset" style="font-variant-caps:normal">r</p><p id="pseudo">p</p>');
        $resolver = new \Symfony\Component\HtmlRenderer\Css\StyleResolver(new \Symfony\Component\HtmlRenderer\Resource\ResourceLoader(), new FontStyle(), $provider);
        foreach ([18, 25] as $height) {
            $provider->height = $height;
            $styles = $resolver->resolve($document, 400, 400);
            foreach (['a' => 0, 'b' => 4, 'c' => 2, 'reset' => 0] as $id => $extra) {
                $this->assertSame(($height + $extra).'px', $styles[$document->getElementById($id)]['line-height']);
            }
            $this->assertSame(($height + 6).'px', $resolver->getPseudoStyle($document->getElementById('pseudo'), 'before')['line-height']);
        }
    }

    #[DataProvider('provideChromeFonts')]
    public function testPreferredNormalHeightAndBaselineFollowMeasuredFont(string $family, int $size, float $height, float $baseline)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>*{margin:0;padding:0}p{font-family:'.$family.';font-size:'.$size.'px;line-height:normal}</style><p id="target">Ag</p>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(400, 400, $this->chromeMetrics(), null, null, new FontStyle('Arial', 16, 19.2)));
        $target = $document->getElementById('target');
        $this->assertSame($height.'px', $result->getComputedStyle($target)['line-height']);
        $this->assertSame($height, $result->getBounds($target)[0]->height);
        $text = $this->text($result->getDisplayList()->getOperations(), 'Ag');
        $this->assertSame($baseline, $text['baseline'] - $text['y']);
    }

    public static function provideChromeFonts(): iterable
    {
        // Actual Chrome158 / macOS font boxes and baseline markers, not a universal size ratio.
        yield ['Arial', 16, 18.0, 14.0];
        yield ['Arial', 32, 37.0, 29.0];
        yield ['Times', 16, 18.0, 14.0];
        yield ['Times', 32, 37.0, 29.0];
    }

    #[DataProvider('provideAuthoredLeading')]
    public function testAuthoredHeightKeepsSignedLeading(float $height, float $baseline)
    {
        $provider = $this->chromeMetrics();
        $box = new Box(null, 'block', ['font-family' => 'Arial', 'font-size' => '16px', 'line-height' => $height.'px'], [], 'Ag');
        $fragment = new LayoutEngine($provider)->layout($box, 100, 100);
        $text = $this->text(new Painter($provider)->paint($fragment)->getOperations(), 'Ag');
        $this->assertSame($height, $fragment->bounds->height);
        $this->assertSame($height, $text['height']);
        $this->assertSame($baseline, $text['baseline'] - $text['y']);
    }

    public static function provideAuthoredLeading(): iterable
    {
        yield 'positive leading' => [24.0, 17.0];
        yield 'negative leading and visible ink overflow' => [8.0, 9.0];
    }

    public function testNormalInheritanceRemeasuresChildAndPseudoFontWithoutOverridingLengths()
    {
        $html =
            '<!doctype html><style>*{margin:0;padding:0}'
            .'#host::before{content:"generated";font-family:Times;font-size:32px}</style>'
            .'<section style="line-height:normal"><p id="larger" style="font-family:Times;font-size:32px">L</p>'
            .'<p id="literal" style="font-size:32px;line-height:18px">P</p>'
            .'<p id="initial" style="font-size:32px;line-height:initial">I</p></section>'
            .'<section style="line-height:1.5"><p id="unit" style="font-size:32px">U</p></section>'
            .'<section style="line-height:24px"><p id="length" style="font-size:32px">X</p></section>'
            .'<div id="host">owner</div>';
        $document = \Dom\HTMLDocument::createFromString($html);
        $result = new HtmlRenderer()->render($document, new RenderingContext(400, 1000, $this->chromeMetrics(), null, null, new FontStyle('Arial', 16, 19.2)));
        foreach (['larger' => '37px', 'literal' => '18px', 'initial' => '37px', 'unit' => '48px', 'length' => '24px'] as $id => $line) {
            $this->assertSame($line, $result->getComputedStyle($document->getElementById($id))['line-height'], $id);
        }
        $generated = $this->text($result->getDisplayList()->getOperations(), 'generated');
        $this->assertSame(37.0, $generated['height']);
        $this->assertSame(29.0, $generated['baseline'] - $generated['y']);
    }

    public function testDifferentFamilyAtSameSizeUsesItsOwnProviderMetric()
    {
        $provider = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $tall = 'Tall' === $font->family;

                return new TextMetrics((preg_match_all('/\X/u', $text) ?: 0) * 8, $tall ? 16 : 14, $tall ? 6 : 3, null, null, $tall ? 22 : 18);
            }
        };
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><section style="font-family:Arial;font-size:16px;line-height:normal"><p id="tall" style="font-family:Tall;margin:0">Ag</p></section>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(400, 400, $provider));
        $this->assertSame('22px', $result->getComputedStyle($document->getElementById('tall'))['line-height']);
        $text = $this->text($result->getDisplayList()->getOperations(), 'Ag');
        $this->assertSame(16.0, $text['baseline'] - $text['y']);
    }

    public function testGeneratedRubyAndMarkerKeepEachFontNormalOrOmittedFallback()
    {
        $html =
            '<!doctype html><style>*{margin:0;padding:0}.ruby{display:ruby}.base{display:ruby-base}'
            .'.annotation{display:ruby-text;font-size:8px;font-family:Unknown}'
            .'li::marker{content:"marker";font-family:Times;font-size:32px}'
            .'#host::before{content:"generated";font-family:Unknown;font-size:8px}</style><div><span class="ruby">'
            .'<span class="base">base</span><span class="annotation">annotation</span></span></div><ul>'
            .'<li>item</li></ul><div id="host">owner</div>';
        $result = new HtmlRenderer()->render($html, new RenderingContext(400, 1000, $this->chromeMetrics(), null, null, new FontStyle('Arial', 16, 24)));
        $ops = $result->getDisplayList()->getOperations();
        $this->assertSame(12.0, $this->text($ops, 'annotation')['height'], 'Provider omission keeps the context ratio fallback for this smaller font.');
        $this->assertSame(12.0, $this->text($ops, 'generated')['height']);
        $this->assertSame(37.0, $this->text($ops, 'marker')['height']);
    }

    public function testAuthoredLookalikeProvenanceCannotReplaceLiteralHeight()
    {
        $result = new HtmlRenderer()->render('<!doctype html><p id="target" style="font-family:Arial;font-size:16px;line-height:24px;normal-line-height:true;-renderer-normal-line-height:1;margin:0">Ag</p>', new RenderingContext(400, 400, $this->chromeMetrics()));
        $this->assertSame('24px', $result->getComputedStyle($result->getDocument()->getElementById('target'))['line-height']);
        $this->assertSame(24.0, $this->text($result->getDisplayList()->getOperations(), 'Ag')['height']);
    }

    public function testRawBoxNormalUsesProviderButOmissionKeepsExistingFallback()
    {
        $provider = $this->chromeMetrics();
        $fragment = new LayoutEngine($provider)->layout(new Box(null, 'block', ['font-family' => 'Arial', 'font-size' => '16px'], [], 'Ag'), 100, 100);
        $this->assertSame(18.0, $fragment->bounds->height);
        $omitted = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return new TextMetrics((preg_match_all('/\X/u', $text) ?: 0) * 8, 14, 3);
            }
        };
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p id="target" style="margin:0">Ag</p>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(400, 400, $omitted, null, null, new FontStyle('Arial', 16, 24)));
        $this->assertSame('24px', $result->getComputedStyle($document->getElementById('target'))['line-height']);
        $text = $this->text($result->getDisplayList()->getOperations(), 'Ag');
        $this->assertSame(17.5, $text['baseline'] - $text['y']);
    }

    public function testZeroNormalHeightIsAValidOwnedScalar()
    {
        $metrics = new TextMetrics(0, 0, 0, null, null, 0.0);
        $this->assertTrue(property_exists($metrics, 'normalLineHeight'));
        $this->assertSame(0.0, $metrics->normalLineHeight);
        $result = new HtmlRenderer()->render('<!doctype html><p id="zero" style="font-size:0;margin:0">Ag</p>', new RenderingContext(100, 100, $this->chromeMetrics()));
        $this->assertSame('0px', $result->getComputedStyle($result->getDocument()->getElementById('zero'))['line-height']);
    }

    #[DataProvider('provideInvalidPreferredHeights')]
    public function testPreferredHeightMustBeFiniteAndNonnegative(float $height)
    {
        $this->expectException(\InvalidArgumentException::class);
        new TextMetrics(8, 14, 3, null, null, $height);
    }

    public static function provideInvalidPreferredHeights(): iterable
    {
        yield [-1.0];
        yield [\INF];
        yield [\NAN];
    }

    private function chromeMetrics(): TextMeasurerInterface
    {
        return new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                if (0.0 === $font->size) {
                    return new TextMetrics(0, 0, 0, null, null, 0.0);
                }
                $times = str_contains(strtolower($font->family), 'times');
                [$ascent,$descent,$normal] = match ($font->size) {
                    16.0 => [14.0, $times ? 4.0 : 3.0, 18.0],32.0 => [29.0, $times ? 8.0 : 7.0, 37.0],default => [$font->size * .8, $font->size * .2, null],
                };

                return new TextMetrics((preg_match_all('/\X/u', $text) ?: 0) * $font->size / 2, $ascent, $descent, null, null, $normal);
            }
        };
    }

    private function text(array $ops, string $text): array
    {
        foreach ($ops as $op) {
            if ('text' === $op['type'] && $text === $op['text']) {
                return $op;
            }
        }
        $this->fail('Missing painted text '.$text);
    }
}
