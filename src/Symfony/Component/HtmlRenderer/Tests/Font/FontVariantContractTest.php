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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Text\LineBreaks;

final class FontVariantContractTest extends TestCase
{
    public function testLayoutAndPaintReceiveTheSameInheritedFontVariants()
    {
        $measurer = new class implements TextMeasurerInterface {
            public array $observed = [];

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $this->observed[$text] = [$font->variantCaps, $font->variantNumeric, $font->variantPosition];
                $advance = 'small-caps' === $font->variantCaps ? 4.0 : 8.0;

                return new TextMetrics(LineBreaks::graphemeCount($text) * $advance, 8, 2);
            }
        };
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>section{font-variant-caps:small-caps;font-variant-numeric:tabular-nums;font-variant-position:super}</style><section><p>abcd</p></section>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(100, 100, $measurer));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && 'abcd' === $op['text']))[0];
        $this->assertSame(16.0, $text['width']);
        $this->assertSame('small-caps', $text['font-variant-caps']);
        $this->assertSame('tabular-nums', $text['font-variant-numeric']);
        $this->assertSame('super', $text['font-variant-position']);
        $this->assertSame(['small-caps', 'tabular-nums', 'super'], $measurer->observed['abcd']);
    }

    public function testDefaultContextAndExplicitResetsReachTheInjectedMeasurer()
    {
        $measurer = new class implements TextMeasurerInterface {
            public array $observed = [];

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $this->observed[$text] = [$font->variantCaps, $font->variantNumeric, $font->variantPosition];

                return new TextMetrics(LineBreaks::graphemeCount($text) * 4, 8, 2);
            }
        };
        $default = new FontStyle('monospace', 16, 16, 400, 'ltr', 'normal', 0, 0, 'small-caps', 'ordinal', 'super');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#normal{font-variant:normal}#initial{font-variant-caps:initial;font-variant-numeric:initial;font-variant-position:initial}#all{all:initial}</style><p>inherited</p><p id="normal">normal</p><p id="initial">initial</p><p id="all">all</p>');
        new HtmlRenderer()->render($document, new RenderingContext(300, 300, $measurer, null, null, $default));
        $this->assertSame(['small-caps', 'ordinal', 'super'], $measurer->observed['inherited']);
        foreach (['normal', 'initial', 'all'] as $text) {
            $this->assertSame(['normal', 'normal', 'normal'], $measurer->observed[$text]);
        }
    }

    public function testDifferentFeaturesNeverShareMeasuredWidths()
    {
        $measurer = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return new TextMetrics(LineBreaks::graphemeCount($text) * match (true) {
                    'small-caps' === $font->variantCaps && 'ordinal' === $font->variantNumeric && 'super' === $font->variantPosition => 1,
                    'super' === $font->variantPosition => 2,
                    'ordinal' === $font->variantNumeric => 6,
                    'small-caps' === $font->variantCaps => 4,
                    default => 8,
                }, 8, 2);
            }
        };
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>same</p><p style="font-variant-caps:small-caps">same</p><p style="font-variant-numeric:ordinal">same</p><p style="font-variant-position:super">same</p><p style="font-variant:small-caps ordinal super">same</p>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(100, 400, $measurer));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && 'same' === $op['text']));
        $this->assertSame([32.0, 16.0, 24.0, 8.0, 4.0], array_column($text, 'width'));
    }

    public function testChUsesFeatureAwareRawGlyphAdvance()
    {
        $measurer = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return new TextMetrics(LineBreaks::graphemeCount($text) * ('small-caps' === $font->variantCaps ? 4 : 8), 8, 2);
            }
        };
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p id="target" style="font-variant-caps:small-caps;letter-spacing:1ch">same</p>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(100, 100, $measurer));
        $this->assertSame('4px', $result->getComputedStyle($document->getElementById('target'))['letter-spacing']);
    }

    public function testShorthandsAndExplicitInitialResetInheritedVariants()
    {
        $document = \Dom\HTMLDocument::createFromString(
            '<!doctype html><style>#host{font-variant:small-caps diagonal-fractions super}'
            .'#reset{font-variant:normal}#font{font-variant-caps:small-caps;font:16px monospace}'
            .'#initial{font-variant-caps:initial;font-variant-numeric:initial;font-variant-position:initial}'
            .'#numeric{font-variant-numeric:ordinal;font-variant:small-caps}</style><section id="host">'
            .'<p id="inherited">A</p><p id="reset">B</p><p id="font">C</p><p id="initial">D</p>'
            .'<p id="numeric">E</p></section>',
        );
        $styles = new StyleResolver()->resolve($document, 100, 100);
        $inherited = $styles[$document->getElementById('inherited')];
        $this->assertSame('small-caps', $inherited['font-variant-caps']);
        $this->assertSame('diagonal-fractions', $inherited['font-variant-numeric']);
        $this->assertSame('super', $inherited['font-variant-position']);
        foreach (['reset', 'font', 'initial'] as $id) {
            $style = $styles[$document->getElementById($id)];
            foreach (['caps', 'numeric', 'position'] as $part) {
                $this->assertSame('normal', $style['font-variant-'.$part], $id.' '.$part);
            }
        }
        $this->assertSame('normal', $styles[$document->getElementById('numeric')]['font-variant-numeric']);
    }

    public function testAnonymousGeneratedRubyAndMarkerLeavesPreserveFeatures()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body{font-variant:small-caps ordinal super}p::before{content:"generated"}li::marker{content:"marker"}</style><p>direct</p><span style="display:ruby"><span style="display:ruby-base">base</span><span style="display:ruby-text">annotation</span></span><ul><li>item</li></ul>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(400, 400));
        $seen = [];
        foreach ($result->getDisplayList()->getOperations() as $operation) {
            if ('text' !== $operation['type']) {
                continue;
            }
            $seen[$operation['text']] = true;
            $this->assertSame('small-caps', $operation['font-variant-caps'] ?? 'normal', $operation['text']);
            $this->assertSame('ordinal', $operation['font-variant-numeric'] ?? 'normal', $operation['text']);
            $this->assertSame('super', $operation['font-variant-position'] ?? 'normal', $operation['text']);
        }
        foreach (['generated', 'direct', 'base', 'annotation', 'marker', 'item'] as $text) {
            $this->assertArrayHasKey($text, $seen);
        }
    }

    public function testInvalidConflictingShorthandPreservesEarlierValidDeclaration()
    {
        $document = \Dom\HTMLDocument::createFromString(
            '<!doctype html><style>p{font-variant:small-caps ordinal super}'
            .'#caps{font-variant:small-caps all-small-caps}#position{font-variant:super sub}'
            .'#numeric{font-variant:lining-nums oldstyle-nums}'
            .'#ligatures{font-variant:common-ligatures no-common-ligatures}#east{font-variant:jis78 jis90}'
            .'#width{font-variant:full-width proportional-width}</style><p id="caps">A</p><p id="position">B</p>'
            .'<p id="numeric">C</p><p id="ligatures">D</p><p id="east">E</p><p id="width">F</p>',
        );
        $styles = new StyleResolver()->resolve($document, 100, 100);
        foreach (['caps', 'position', 'numeric', 'ligatures', 'east', 'width'] as $id) {
            $style = $styles[$document->getElementById($id)];
            $this->assertSame('small-caps', $style['font-variant-caps'], $id);
            $this->assertSame('ordinal', $style['font-variant-numeric'], $id);
            $this->assertSame('super', $style['font-variant-position'], $id);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideOversizedFeature')]
    public function testOversizedUnknownFeaturesDoNotAliasNormalOrEachOther(string $field, string $property)
    {
        $measurer = new class($field) implements TextMeasurerInterface {
            public function __construct(private string $field)
            {
            }

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $advance = match (substr($font->{$this->field}, -1)) {
                    'a' => 3,'b' => 5,default => 8,
                };

                return new TextMetrics(LineBreaks::graphemeCount($text) * $advance, 8, 2);
            }
        };
        $children = [];
        foreach (['normal', str_repeat('x', 257).'a', str_repeat('x', 257).'b'] as $value) {
            $children[] = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', [$property => $value], [], 'same');
        }
        $box = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', [], $children);
        $fragment = new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine($measurer)->layout($box, 300, 300);
        $ops = new \Symfony\Component\HtmlRenderer\Paint\Painter($measurer)->paint($fragment)->getOperations();
        $this->assertSame([32.0, 12.0, 20.0], array_column(array_values(array_filter($ops, static fn (array $op): bool => 'text' === $op['type'])), 'width'));
    }

    public static function provideOversizedFeature(): iterable
    {
        yield ['variantCaps', 'font-variant-caps'];
        yield ['variantNumeric', 'font-variant-numeric'];
        yield ['variantPosition', 'font-variant-position'];
    }
}
