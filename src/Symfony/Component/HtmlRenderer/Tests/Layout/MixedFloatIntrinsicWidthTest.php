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
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class MixedFloatIntrinsicWidthTest extends TestCase
{
    #[DataProvider('provideBands')]
    public function testMixedBandsIncludeOnlyTheirFloatExclusions(string $html, float $natural, int $gaps)
    {
        foreach ([0.0, 2.25, 4.0, 8.0] as $gap) {
            $document = \Dom\HTMLDocument::createFromString($html);
            $source = $document->saveHtml();
            $owner = $document->getElementById('owner');
            $result = new HtmlRenderer()->render($document, new RenderingContext(320, 160, null, null, self::metrics($gap)));
            $this->assertSame($natural + $gaps * $gap, $result->getBounds($owner)[0]->width);
            $this->assertSame($owner, $document->getElementById('owner'));
            $this->assertSame($source, $document->saveHtml());
        }
    }

    public static function provideBands(): iterable
    {
        foreach (json_decode(file_get_contents(__DIR__.'/../Fixtures/mixed-float-intrinsic.json'), true, flags: \JSON_THROW_ON_ERROR) as [$name, $html, $natural, $gaps]) {
            yield $name => [$html, (float) $natural, $gaps];
        }
    }

    public function testMutableGapIsReadAgainOnlyAfterInvalidation()
    {
        $gap = 8.0;
        $queries = 0;
        $metrics = self::metrics(0, static function (float $length, string $property) use (&$gap, &$queries): ?float {
            ++$queries;

            return 'float-exclusion-gap' === $property ? $gap : null;
        });
        $session = new HtmlRenderer()->createSession(self::html('<span style="float:left">[i]</span>Some text'), new RenderingContext(320, 160, null, null, $metrics));
        foreach ([8.0, 0.0, 8.0] as $value) {
            $gap = $value;
            $session->invalidate();
            $result = $session->render();
            $this->assertSame(96.0 + $value, $result->getBounds($session->getDocument()->getElementById('owner'))[0]->width);
            $before = $queries;
            $this->assertSame($result, $session->render());
            $this->assertSame($before, $queries);
        }
    }

    public function testSourceAndLateUsedNegativeDeclinesAddNoGapQueries()
    {
        foreach (['width:50%', 'width:calc(12px + 12px)', 'width:24px;margin-right:-1px', 'width:24px;margin-right:60px'] as $style) {
            $gaps = 0;
            $metrics = self::metrics(8, static function (float $length, string $property) use (&$gaps): ?float {
                if ('float-exclusion-gap' === $property) {
                    ++$gaps;
                }

                return 'margin-right' === $property && 60.0 === $length ? -100.0 : null;
            });
            new HtmlRenderer()->render(self::html('Some text<span style="float:left;'.$style.'">[i]</span>tail'), new RenderingContext(320, 160, null, null, $metrics));
            $this->assertSame(1, $gaps, $style);
        }
    }

    public function testSeparateBlockBandsKeepTheirCanonicalContract()
    {
        foreach ([
            ['<span style="float:left">[i]</span><p>Some text</p>', 72.0, 1],
            ['<span style="float:left">[i]</span><br>Some text', 72.0, 1],
            ['<span style="float:left">[i]</span><span></span>', 24.0, 1],
        ] as [$content, $width, $expectedGaps]) {
            $gaps = 0;
            $metrics = self::metrics(8, static function (float $length, string $property) use (&$gaps): ?float {
                if ('float-exclusion-gap' === $property) {
                    ++$gaps;
                }

                return null;
            });
            $result = new HtmlRenderer()->render(self::html($content), new RenderingContext(320, 160, null, null, $metrics));
            $this->assertSame($width, $result->getBounds($result->getDocument()->getElementById('owner'))[0]->width);
            $this->assertSame($expectedGaps, $gaps);
        }
    }

    public function testUnsupportedClearanceAddsNoIntrinsicGapQueries()
    {
        foreach ([
            ['<span style="float:left">[i]</span><span style="float:right">[i]</span><span style="float:left;clear:left">[i]</span>Some text', 3],
            ['<span style="float:left">[i]</span>Some text<span style="float:left;clear:both">[i]</span>other text', 2],
        ] as [$content, $expectedGaps]) {
            $gaps = 0;
            $metrics = self::metrics(8, static function (float $length, string $property) use (&$gaps): ?float {
                if ('float-exclusion-gap' === $property) {
                    ++$gaps;
                }

                return null;
            });
            new HtmlRenderer()->render(self::html($content), new RenderingContext(320, 160, null, null, $metrics));
            $this->assertSame($expectedGaps, $gaps);
        }
    }

    public function testGapCallbackCanRenderAnIndependentSession()
    {
        $nested = false;
        $metrics = self::metrics(8, static function (float $length, string $property) use (&$nested): ?float {
            if ('float-exclusion-gap' === $property && !$nested) {
                $nested = true;
                self::assertSame('nested', new HtmlRenderer()->render('<p>nested</p>', new RenderingContext(80, 40))->getDocument()->querySelector('p')->textContent);
            }

            return null;
        });
        $result = new HtmlRenderer()->render(self::html('<span style="float:left">[i]</span>Some text'), new RenderingContext(320, 160, null, null, $metrics));
        $this->assertTrue($nested);
        $this->assertSame(104.0, $result->getBounds($result->getDocument()->getElementById('owner'))[0]->width);
    }

    #[DataProvider('provideSourceGraphs')]
    public function testGapFailureComesAfterTheLastContributionAndReleasesTheWorklist(bool $distinct)
    {
        $measurer = new class implements TextMeasurerInterface {
            public ?string $last = null;

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $this->last = $text;

                return new MonospaceTextMeasurer()->measure($text, $font);
            }
        };
        $stop = new \RuntimeException('All mixed contributions have been observed.');
        $metrics = self::metrics(8, static function (float $length, string $property) use ($measurer, $stop): ?float {
            if ('float-exclusion-gap' === $property) {
                self::assertSame('END', $measurer->last);
                throw $stop;
            }

            return null;
        });
        $float = new Box(null, 'block', ['float' => 'left', 'width' => '1px', 'height' => '1px']);
        $weak = \WeakReference::create($float);
        $children = [$float];
        if ($distinct) {
            for ($i = 1; $i < 16000; ++$i) {
                $children[] = new Box(null, 'block', ['float' => 'left', 'width' => '1px', 'height' => '1px']);
            }
        } else {
            $children = array_fill(0, 100000, $float);
        }
        $children[] = new Box(null, 'inline', [], [], 'END');
        $owner = new Box(null, 'block', ['width' => 'max-content'], $children);
        $engine = new LayoutEngine($measurer, $metrics);
        try {
            $engine->layout($owner, 1000000, 100);
            $this->fail('The validated worklist must reach the gap policy.');
        } catch (\RuntimeException $e) {
            $this->assertSame($stop, $e);
        }
        unset($owner, $children, $float);
        $engine->layout(new Box(null, 'block'), 100, 100);
        $this->assertNull($weak->get());
    }

    public static function provideSourceGraphs(): iterable
    {
        yield 'shared float entries' => [false];
        yield 'distinct float owners' => [true];
    }

    public function testReferencedRoleDeclinesBeforeAnyNewGapQueries()
    {
        $side = 'left';
        $float = new Box(null, 'block', ['float' => &$side, 'width' => '24px', 'height' => '16px']);
        $owner = new Box(null, 'block', ['width' => 'max-content'], [$float, new Box(null, 'inline', [], [], 'Some text')]);
        $gaps = 0;
        $metrics = self::metrics(8, static function (float $length, string $property) use (&$gaps): ?float {
            if ('float-exclusion-gap' === $property) {
                ++$gaps;
            }

            return null;
        });
        $engine = new LayoutEngine(new MonospaceTextMeasurer(), $metrics);
        $engine->layout($owner, 320, 160);
        $this->assertSame(1, $gaps);
        $side = 'right';
        $gaps = 0;
        $engine->layout($owner, 320, 160);
        $this->assertSame(1, $gaps);
        $this->assertSame('right', $side);
    }

    private static function html(string $content): string
    {
        return '<!doctype html><style>html,body,p{margin:0}body{font:16px/16px monospace}#host{position:relative;width:320px;height:160px}#owner{position:absolute;top:0;left:0}</style><div id="host"><div id="owner">'.$content.'</div></div>';
    }

    private static function metrics(float $gap, ?\Closure $observer = null): LayoutMetricsInterface
    {
        return new class($gap, $observer) implements LayoutMetricsInterface {
            public function __construct(private readonly float $gap, private readonly ?\Closure $observer)
            {
            }

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                return ($this->observer) ? ($this->observer)($length, $property) ?? ('float-exclusion-gap' === $property ? $this->gap : $length) : ('float-exclusion-gap' === $property ? $this->gap : $length);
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
    }
}
