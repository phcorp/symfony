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
use Symfony\Component\HtmlRenderer\Animation\Timeline;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class InheritedLengthOriginTest extends TestCase
{
    #[DataProvider('provideOriginCases')]
    public function testExplicitInheritanceKeepsTheDeclaringFont(array $case, string $expected)
    {
        $session = new HtmlRenderer()->createSession($case['html'], new RenderingContext(400, 300));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $result = $session->render();
        $child = $document->getElementById('child');
        $this->assertSame($expected, $result->getComputedStyle($child)[$case['property']]);
        if (str_contains($case['value'], 'var(')) {
            $this->assertSame('1em', $result->getComputedStyle($child)['--gap']);
        }
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideOriginCases(): iterable
    {
        $expected = ['20px', '20px', '20px', '20px', '20px', 'calc(10% + 20px)', 'min(10%, 20px)', 'clamp(20px, 25%, 60px)', 'calc(2500% + 400000px)', 'calc(10% + 20px)', 'calc(10% + 20px)', 'calc(50% + 20px)', '10%', '10%', '10%', '50%', '40px', '40px', '40px', '40px', '20px', '1em', '20px', '1em', '1rem', '1rem'];
        foreach (json_decode(file_get_contents(__DIR__.'/../Fixtures/InheritedLengthOrigins.json'), true, 512, \JSON_THROW_ON_ERROR) as $index => $case) {
            yield $case['property'].' '.$case['value'].' '.$case['childValue'] => [$case, $expected[$index]];
        }
    }

    public function testMixedPercentagesKeepTheReceiverContainingBlock()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>body{margin:0}</style><div id="parent" style="font-size:20px;width:calc(50% + 1em)"><div id="child" style="font-size:10px;width:inherit">Text</div></div>', new RenderingContext(400, 300));
        $result = $session->render();
        $this->assertSame(220.0, $result->getBounds($session->getDocument()->getElementById('parent'))[0]->width);
        $this->assertSame(130.0, $result->getBounds($session->getDocument()->getElementById('child'))[0]->width);
    }

    public function testPseudoAndImplicitTextIndentKeepTheirOrigin()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#parent{font-size:20px;padding-left:1em;text-indent:calc(10% + 1em)}#parent::before{content:"X";font-size:10px;padding-left:inherit}</style><div id="parent"><div id="child" style="font-size:10px">Text</div></div>');
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 400, 300);
        $this->assertSame('20px', $resolver->getPseudoStyle($document->getElementById('parent'), 'before')['padding-left']);
        $this->assertSame('calc(10% + 20px)', $styles[$document->getElementById('child')]['text-indent']);
    }

    public function testExistingSpacingAndLineHeightSemanticsAreKept()
    {
        foreach (['1em' => ['20px', '20px'], '2' => ['40px', '20px']] as $line => [$parentLine, $childLine]) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="parent" style="font-size:20px;letter-spacing:1em;word-spacing:1em;line-height:'.$line.'"><div id="child" style="font-size:10px">Text</div></div>');
            $styles = new StyleResolver()->resolve($document, 400, 300);
            $parent = $styles[$document->getElementById('parent')];
            $child = $styles[$document->getElementById('child')];
            $this->assertSame($parentLine, $parent['line-height']);
            $this->assertSame($childLine, $child['line-height']);
            $this->assertSame('20px', $child['letter-spacing']);
            $this->assertSame('20px', $child['word-spacing']);
        }
    }

    public function testPreparedResolutionKeepsDeclarationProvenanceAndFreshUnitBasis()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="parent" style="font-size:20px;width:1em"><div id="child" style="font-size:10px;width:inherit">Text</div></div>');
        $metrics = new InheritedOriginMetrics();
        $full = self::resolver($metrics);
        $prepared = self::resolver($metrics);
        $timeline = new Timeline();
        $prepared->resolve($document, 400, 300, [], $timeline, 0, null, null, null, [], null, true);
        foreach ([[1.0, 'calc(20 * 1px)'], [2.0, 'calc(10 * 1px)'], [1.0, 'calc(20 * 1px)']] as [$basis, $expected]) {
            $metrics->basis = $basis;
            $actual = $prepared->resolvePrepared($timeline, 0);
            $styles = $full->resolve($document, 400, 300, [], new Timeline(), 0);
            $child = $document->getElementById('child');
            $this->assertSame($expected, $actual[$child]['width']);
            $this->assertSame($styles[$child], $actual[$child]);
            $this->assertSame($full->getCascadeRecord($child), $prepared->getCascadeRecord($child));
            $record = $prepared->getCascadeRecord($child);
            $this->assertSame('inherit', $record['cascaded']['width']);
            $this->assertSame('inherit', $record['declarations']['width']['value']);
            $this->assertSame('inherit', $record['declarations']['width']['source-value']);
            $this->assertSame('1em', $prepared->getCascadeRecord($document->getElementById('parent'))['declarations']['width']['value']);
        }
    }

    #[DataProvider('provideDegenerateBases')]
    public function testDegeneratePixelBasisDoesNotCreateNonfiniteCss(float $basis, string $value, bool $safeZero, string $expected)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="parent" style="font-size:20px;width:'.$value.'"><div id="child" style="font-size:10px;width:inherit">Text</div></div>');
        $metrics = new InheritedOriginMetrics();
        $metrics->basis = $basis;
        $metrics->safeZero = $safeZero;
        $styles = self::resolver($metrics)->resolve($document, 400, 300);
        $this->assertSame($expected, $styles[$document->getElementById('child')]['width']);
    }

    public static function provideDegenerateBases(): iterable
    {
        yield 'zero basis nonzero amount' => [0.0, '1em', true, '1em'];
        yield 'infinite basis nonzero amount' => [\INF, '1em', true, '1em'];
        yield 'NaN basis nonzero amount' => [\NAN, '1em', true, '1em'];
        yield 'zero amount zero basis' => [0.0, '0em', true, '0px'];
        yield 'zero amount infinite basis' => [\INF, '0em', true, '0px'];
        yield 'zero amount NaN basis' => [\NAN, '0em', true, '0px'];
        yield 'unsafe zero and infinite basis' => [\INF, '0em', false, '0em'];
        yield 'unsafe zero and NaN basis' => [\NAN, '0em', false, '0em'];
        yield 'overflowing coefficient' => [1e-323, '1em', true, '1em'];
        yield 'underflowing coefficient' => [1e308, '1e-308em', true, '1e-308em'];
    }

    public function testSharedOutputStillObservesEveryPrimitiveAndFreshReceiverBasis()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="font-size:20px;width:1em"><div id="a" style="width:inherit"></div><div id="b" style="width:inherit"></div><div id="c" style="width:inherit"></div></div>');
        $metrics = new InheritedOriginMetrics();
        $calls = 0;
        $metrics->onUnit = static function (float $number, string $unit) use ($metrics, &$calls): void {
            if ('em' === $unit) {
                $metrics->basis = 2 === ++$calls ? 2.0 : 1.0;
            }
        };
        $styles = self::resolver($metrics)->resolve($document, 400, 300);
        $this->assertSame(3, $calls);
        $this->assertSame('calc(20 * 1px)', $styles[$document->getElementById('a')]['width']);
        $this->assertSame('calc(10 * 1px)', $styles[$document->getElementById('b')]['width']);
        $this->assertSame('calc(20 * 1px)', $styles[$document->getElementById('c')]['width']);
    }

    public function testDerivedOwnerStorageEndsAfterSuccessAndFailure()
    {
        foreach ([false, true] as $fail) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="owner" style="width:1em"><div style="width:inherit"></div><div style="width:inherit"></div></div>');
            $element = $document->getElementById('owner');
            $owner = \WeakReference::create($element);
            $metrics = new InheritedOriginMetrics();
            $calls = 0;
            $metrics->onUnit = static function (float $number, string $unit) use ($fail, &$calls): void {
                if ('em' === $unit && 2 === ++$calls && $fail) {
                    throw new \RuntimeException('Stop after one owned result.');
                }
            };
            $resolver = self::resolver($metrics);
            try {
                $resolver->resolve($document, 400, 300);
                $this->assertFalse($fail);
            } catch (\RuntimeException $e) {
                $this->assertTrue($fail);
                $this->assertSame('Stop after one owned result.', $e->getMessage());
                unset($e);
            }
            $resolver->resolve(\Dom\HTMLDocument::createFromString('<!doctype html><p>Replacement</p>'), 400, 300);
            unset($document, $element);
            gc_collect_cycles();
            $this->assertNull($owner->get());
        }
    }

    public function testNestedResolutionHasItsOwnDerivedOutputs()
    {
        $inner = \Dom\HTMLDocument::createFromString('<!doctype html><div style="font-size:30px;width:1em"><div id="child" style="width:inherit"></div></div>');
        $outer = \Dom\HTMLDocument::createFromString('<!doctype html><div style="font-size:20px;width:1em"><div id="a" style="width:inherit"></div><div id="b" style="width:inherit"></div></div>');
        $metrics = new InheritedOriginMetrics();
        $calls = 0;
        $metrics->onUnit = static function (float $number, string $unit) use ($inner, &$calls): void {
            if ('em' === $unit) {
                ++$calls;
                $styles = self::resolver(new InheritedOriginMetrics())->resolve($inner, 400, 300);
                self::assertSame('calc(30 * 1px)', $styles[$inner->getElementById('child')]['width']);
            }
        };
        $styles = self::resolver($metrics)->resolve($outer, 400, 300);
        $this->assertSame(2, $calls);
        $this->assertSame('calc(20 * 1px)', $styles[$outer->getElementById('a')]['width']);
        $this->assertSame('calc(20 * 1px)', $styles[$outer->getElementById('b')]['width']);
    }

    public function testFreshCharacterMetricsAndExistingExFallback()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="font-size:20px;width:1ch;margin-left:1ex"><div id="child" style="font-size:10px;width:inherit;margin-left:inherit"></div></div>');
        $measurer = new class implements TextMeasurerInterface {
            public float $ratio = 0.5;

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return new TextMetrics(\strlen($text) * $font->size * $this->ratio, $font->size, 0);
            }
        };
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), $measurer);
        $timeline = new Timeline();
        $resolver->resolve($document, 400, 300, [], $timeline, 0, null, null, null, [], null, true);
        foreach ([[0.5, '10px'], [0.75, '15px'], [0.5, '10px']] as [$ratio, $expected]) {
            $measurer->ratio = $ratio;
            $styles = $resolver->resolvePrepared($timeline, 0);
            $this->assertSame($expected, $styles[$document->getElementById('child')]['width']);
            $this->assertSame('10px', $styles[$document->getElementById('child')]['margin-left']);
        }
    }

    public function testLargeDerivedValuesShareWithoutTruncatingTheirSource()
    {
        foreach ([60000, 65536] as $bytes) {
            $value = 'calc(1em + 1px'.str_repeat(' ', $bytes - 15).')';
            $this->assertSame($bytes, \strlen($value));
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="font-size:20px;width:'.$value.'"><div id="a" style="width:inherit"></div><div id="b" style="width:inherit"></div></div>');
            $source = $document->saveHtml();
            $styles = new StyleResolver()->resolve($document, 400, 300);
            $expected = 65536 === $bytes ? $value : str_replace('1em', '20px', $value);
            $this->assertSame($expected, $styles[$document->getElementById('a')]['width']);
            $this->assertSame($expected, $styles[$document->getElementById('b')]['width']);
            $this->assertSame($source, $document->saveHtml());
        }
    }

    private static function resolver(LayoutMetricsInterface $metrics): StyleResolver
    {
        return new StyleResolver(new ResourceLoader(), new FontStyle(), new MonospaceTextMeasurer(), [], null, [], null, null, $metrics);
    }
}

final class InheritedOriginMetrics implements LayoutMetricsInterface
{
    public float $basis = 1.0;
    public bool $safeZero = true;
    public ?\Closure $onUnit = null;

    public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
    {
        $this->onUnit?->__invoke($number, $unit);
        if ('px' === $unit && 0.0 === $number && $this->safeZero) {
            return 0.0;
        }

        return 'px' === $unit ? $number * $number * $this->basis : $resolved;
    }

    public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
    {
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
}
