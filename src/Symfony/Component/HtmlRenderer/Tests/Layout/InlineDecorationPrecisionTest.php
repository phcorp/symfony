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
use Symfony\Component\HtmlRenderer\Font\TextRunMeasurerInterface;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\InlineVisualOrder;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class InlineDecorationPrecisionTest extends TestCase
{
    public function testFragmentedDecorationGeometryDoesNotDependOnPhpFloatPrintingPrecision()
    {
        $html = '<!doctype html><style>html,body{margin:0;padding:0;font:16px/16px monospace}p{margin:0;width:21ch}span{border:1.234567891px solid;padding:2.345678912px;box-decoration-break:clone;background:blue}</style><p>Say <span id="span">one two three four five six seven</span> now.</p>';
        $precision = \ini_get('precision');
        $frames = [];
        try {
            foreach ([17, 3] as $digits) {
                ini_set('precision', (string) $digits);
                $session = new HtmlRenderer()->createSession($html, new RenderingContext(300, 100));
                $result = $session->render();
                $frames[] = [$result->getBounds($session->getDocument()->getElementById('span')), $result->getDisplayList()->getOperations()];
            }
        } finally {
            ini_set('precision', $precision);
        }
        self::assertEquals($frames[0], $frames[1]);
    }

    public function testFailedInlinePreparationRestoresItsScopedStateBeforeReuseAndCloning()
    {
        $collecting = static fn (LayoutEngine $engine): bool => (new \ReflectionProperty($engine, 'lineAlignment'))->getValue($engine)->collectsLines();
        $metrics = new class($collecting) implements LayoutMetricsInterface {
            public ?LayoutEngine $engine = null;
            public bool $fail = true;

            public function __construct(private readonly \Closure $collecting)
            {
            }

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                $this->check();

                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                $this->check();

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

            private function check(): void
            {
                if ($this->fail && null !== $this->engine && ($this->collecting)($this->engine)) {
                    throw new \RuntimeException('Interrupted inline preparation.');
                }
            }
        };
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p><span>one two three four five six seven</span></p>');
        $span = $document->querySelector('span');
        $style = ['font-size' => '16px', 'line-height' => '0px'];
        $text = new Box($span->firstChild, 'inline', $style, [], $span->textContent);
        $decorated = new Box($span, 'inline', $style + ['box-decoration-break' => 'clone', 'padding-left' => '8px', 'padding-right' => '8px', 'border-left-width' => '1px', 'border-right-width' => '1px', 'border-left-style' => 'solid', 'border-right-style' => 'solid'], [$text]);
        $box = new Box($span->parentNode, 'block', ['font-size' => '16px', 'line-height' => '0px'], [$decorated]);
        $engine = $metrics->engine = new LayoutEngine(new MonospaceTextMeasurer(), $metrics);
        $caught = null;
        try {
            $engine->layout($box, 168, 100);
        } catch (\RuntimeException $exception) {
            $caught = $exception;
        }
        self::assertInstanceOf(\RuntimeException::class, $caught);
        self::assertSame('Interrupted inline preparation.', $caught->getMessage());
        self::assertFalse($collecting($engine));
        $metrics->fail = false;
        $expected = new LayoutEngine(new MonospaceTextMeasurer(), $metrics)->layout($box, 168, 100);
        self::assertEquals($expected, $engine->layout($box, 168, 100));
        self::assertEquals($expected, (clone $engine)->layout($box, 168, 100));
    }

    public function testParagraphShapingIsAdmittedBeforeCallingTheMeasurementProvider()
    {
        $measurer = new class implements TextRunMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                throw new \LogicException('No measurement is allowed before admission.');
            }

            public function measureRun(string $text, FontStyle $font): TextMetrics
            {
                throw new \LogicException('No shaping is allowed before admission.');
            }
        };
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>xx</p>');
        $fragment = new Fragment($document->querySelector('p')->firstChild, new Rect(0, 0, 8, 16), [], 'x');
        $font = new FontStyle('monospace', 16, 16);
        $remaining = 1;
        $context = ['characters' => 2, 'text' => 'xx', 'sources' => [spl_object_id($fragment->node) => [$fragment->node, 0, 'xx', 0, 0]]];
        $this->expectException(\LengthException::class);
        $this->expectExceptionMessageMatches('/^Paragraph shaping exceeds the inline fragment limit\\.$/D');
        InlineVisualOrder::apply([$fragment], $font, $measurer, static fn (): FontStyle => $font, static fn (Fragment $part): Fragment => $part, $remaining, $context);
    }

    #[DataProvider('exactAscentRatios')]
    public function testLogicalLinesRemainDistinctWithExactlyOverlappingGeometry(float $ascentRatio)
    {
        $html = '<!doctype html><style>html,body{margin:0;padding:0;font:16px/0px monospace}p{margin:0;width:21ch}span{border:1px solid;padding:0 1ch;box-decoration-break:clone}</style><p id="p">Say <span id="span">one two three four five six seven</span> now.</p>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(200, 100, new MonospaceTextMeasurer(0.5, $ascentRatio)));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $owner = $document->getElementById('span');
        $result = $session->render();
        $fragments = $result->getBounds($owner);
        self::assertCount(3, $fragments);
        self::assertSame(0.0, $result->getBounds($document->getElementById('p'))[0]->height);
        foreach ($fragments as $bounds) {
            self::assertSame($fragments[0]->y, $bounds->y);
            self::assertSame(18.0, $bounds->height);
        }
        self::assertSame($owner, $document->getElementById('span'));
        self::assertSame($source, $document->saveHtml());
    }

    public static function exactAscentRatios(): iterable
    {
        foreach ([0.5, 0.75, 1.0] as $ratio) {
            yield (string) $ratio => [$ratio];
        }
    }

    public function testFractionalLinePositionsRemainDistinctWithoutDecimalRounding()
    {
        $html = '<style>html,body{margin:0;padding:0;font:0.000000000001px/0.000000000001px monospace}p{margin:0;width:21ch}span{border:0.0000000000001px solid;padding:0 1ch;box-decoration-break:clone}</style><p>Say <span id="span">one two three four five six seven</span> now.</p>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(100, 100));
        $span = $session->getDocument()->getElementById('span');
        $bounds = $session->render()->getBounds($span);
        self::assertCount(3, $bounds);
        self::assertEqualsWithDelta(0.000000000001, $bounds[1]->y - $bounds[0]->y, 0.000000000000000000000001);
        self::assertEqualsWithDelta(0.000000000001, $bounds[2]->y - $bounds[1]->y, 0.000000000000000000000001);
    }

    public function testAnonymousClosingEdgesRequireNoSyntheticGlyphMeasurements()
    {
        $measurements = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                if (str_contains($text, "\u{2060}")) {
                    throw new \LogicException('Anonymous edges must not request synthetic glyphs.');
                }

                return new MonospaceTextMeasurer()->measure($text, $font);
            }
        };
        $session = new HtmlRenderer()->createSession('<style>html,body{margin:0;padding:0;font:16px/16px monospace}p{margin:0;width:21ch}span{border:1px solid;padding:0 1ch;box-decoration-break:slice;padding-right:4ch}</style><p>Say <span id="span">one two three four five six seven</span> now.</p>', new RenderingContext(300, 100, $measurements));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $result = $session->render();
        self::assertCount(3, $result->getBounds($document->getElementById('span')));
        foreach ($result->getDisplayList() as $operation) {
            if ('text' === $operation['type']) {
                self::assertStringNotContainsString("\u{2060}", $operation['text']);
            }
        }
        self::assertSame($source, $document->saveHtml());
    }

    public function testProportionalRunsAndDifferentFontSizesKeepTheOwnersDecorationMetrics()
    {
        $measurements = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $width = 0.0;
                foreach (str_split($text) as $character) {
                    $width += match ($character) {
                        'W' => 12, 'i' => 3, ' ' => 2, default => 7,
                    };
                }
                $width *= $font->size / 16 * ($font->weight >= 700 ? 1.5 : 1);

                return new TextMetrics($width, $font->size * 0.75, $font->size * 0.25, null, null, $font->size * 1.25);
            }
        };
        $session = new HtmlRenderer()->createSession('<style>html,body{margin:0;padding:0;font:16px/20px sans-serif}p{margin:0;width:70px}span{border:1px solid;padding:0 1px;box-decoration-break:clone}b{font-size:20px}</style><p id="p">Go <span id="span">WWW <b>iii</b> WWW iii</span></p>', new RenderingContext(300, 100, $measurements));
        $document = $session->getDocument();
        $result = $session->render();
        $bounds = $result->getBounds($document->getElementById('span'));
        self::assertCount(2, $bounds);
        foreach ([[16.0, -1.0, 40.0, 18.0], [0.0, 19.5, 69.875, 18.0]] as $index => $expected) {
            foreach ([$bounds[$index]->x, $bounds[$index]->y, $bounds[$index]->width, $bounds[$index]->height] as $axis => $value) {
                self::assertEqualsWithDelta($expected[$axis], $value, 0.000001);
            }
        }
        self::assertSame(40.5, $result->getBounds($document->getElementById('p'))[0]->height);
    }
}
