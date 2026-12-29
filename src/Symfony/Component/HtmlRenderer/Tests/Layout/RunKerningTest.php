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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\RunContextTextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

/**
 * Texts that continue one shaped run across inline element boundaries, and the x-height of vertical-align: middle.
 */
final class RunKerningTest extends TestCase
{
    public function testAdjacentTextsOfOneFontTakeTheirAdvancesInTheRun()
    {
        $bounds = $this->bounds('<p>xA<span id=v>V</span>x</p>');
        // "A" gives 2 of the AV kerning, "V" 1
        $this->assertSame([26.0, 9.0], [$bounds['v'][0], $bounds['v'][2]]);
        $this->assertSame([8.0, 18.0], [$bounds['#0'][0], $bounds['#0'][2]]);
        $this->assertSame(35.0, $bounds['#2'][0]);
    }

    public function testTheKerningMovesWhatFollowsAndShrinksTheBoxesAround()
    {
        $bounds = $this->bounds('<p><b id=o style="font-weight:normal">xA<span id=v>V</span></b>Ax</p>');
        $this->assertSame([8.0, 27.0], [$bounds['o'][0], $bounds['o'][2]]);
        $this->assertSame([26.0, 9.0], [$bounds['v'][0], $bounds['v'][2]]);
    }

    public function testAForcedBreakFollowsTheKernedEndOfItsLine()
    {
        $bounds = $this->bounds('<p>xA<span id=v>V</span><br id=b>x</p>');
        // "xA" takes 18 and "V" 9: the break is where they end
        $this->assertSame(35.0, $bounds['b'][0]);
    }

    public function testRunsEndAtEdgesFontsAndBaselines()
    {
        foreach (['padding-left:1px' => 28.0, 'margin-left:2px' => 30.0, 'border-left:1px solid' => 28.0, 'font-weight:bold' => 28.0, 'vertical-align:super' => 28.0, 'letter-spacing:1px' => 28.0, 'font-size:11px' => 28.0] as $style => $x) {
            $bounds = $this->bounds('<p>xA<span id=v style="'.$style.'">V</span>x</p>');
            $this->assertSame($x, $bounds['v'][0], $style);
        }
    }

    public function testMeasurersWithoutRunsKeepMeasuredWidths()
    {
        $bounds = $this->bounds('<p>xA<span id=v>V</span>x</p>', self::withoutRuns());
        $this->assertSame([28.0, 10.0], [$bounds['v'][0], $bounds['v'][2]]);
    }

    public function testJustifiedLinesAndRightToLeftLettersAreNotKerned()
    {
        foreach (['<p style="width:200px;text-align:justify">xA<span id=v>V</span>x x x x x x x x x x x x x x x x x x x</p>', '<p dir=rtl>אA<span id=v>V</span>x</p>'] as $html) {
            $this->assertSame($this->bounds($html, self::withoutRuns()), $this->bounds($html), $html);
        }
    }

    public function testLatinTextOfRightToLeftLinesIsKernedInALeftToRightRun()
    {
        $html = '<p dir=rtl>xA<span id=v>V</span>x</p>';
        $this->assertSame(10.0, $this->bounds($html, self::withoutRuns())['v'][2]);
        $this->assertSame(9.0, $this->bounds($html)['v'][2]);
    }

    public function testATextCutByALineBreakKeepsItsKerningWhereItsGlyphsDoNotKernAcrossTheBreak()
    {
        // "xA" starts the second line after a space that does not kern with "x": Chrome keeps its shaping
        $bounds = $this->bounds('<p style="width:45px">xx xA<span id=v>V</span></p>');
        $this->assertSame([26.0, 20.0, 9.0], [$bounds['v'][0], $bounds['v'][1], $bounds['v'][2]]);
    }

    public function testTheFirstTextOfALineIsShapedApartWhenAllItsGlyphsKernFromTheBreak()
    {
        // " A" kerns too: "A" is shaped again from the start of the line to its end, without the "V" after it, which keeps its share
        $bounds = $this->bounds('<p style="width:35px">xx A<span id=v>V</span></p>', new KerningTextMeasurer('AV', ' A'));
        $this->assertSame([18.0, 20.0, 9.0], [$bounds['v'][0], $bounds['v'][1], $bounds['v'][2]]);
        // A grapheme that does not kern with the next one ends what is shaped again
        $bounds = $this->bounds('<p style="width:45px">xx AxA<span id=v>V</span></p>', new KerningTextMeasurer('AV', ' A'));
        $this->assertSame([36.0, 20.0, 9.0], [$bounds['v'][0], $bounds['v'][1], $bounds['v'][2]]);
    }

    public function testThePartsOfOneTextOnALineKernUnderDeviceMetrics()
    {
        // The last line holds the parts "xA " and "Vx" of the text of the cut box, which device metrics measure apart: " V"
        // kerns by -3, after the 8px margin of the body
        $html = '<p style="width:100px">q <span style="border-left:1px solid">xA Vx xA Vx xA Vx xA Vx</span><i id=e>e</i></p>';
        $measurer = new KerningTextMeasurer(' V');
        $this->assertSame(55.0, $this->bounds($html, $measurer)['e'][0]);
        $this->assertSame(55.0, $this->bounds($html, $measurer, self::deviceMetrics())['e'][0]);
    }

    public function testMiddleUsesTheParentXHeight()
    {
        $bounds = $this->bounds('<p style="font-size:16px;line-height:20px">x<i id=m style="display:inline-block;vertical-align:middle;width:4px;height:4px"></i></p>');
        // Baseline at 15, the box midpoint 3.5 above it: half the 7px x-height
        $this->assertSame(9.5, $bounds['m'][1]);
    }

    public function testXHeightIsValidated()
    {
        $this->expectException(InvalidArgumentException::class);
        new TextMetrics(1.0, 1.0, 1.0, xHeight: -1.0);
    }

    private static function withoutRuns(): TextMeasurerInterface
    {
        return new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return (new KerningTextMeasurer())->measure($text, $font);
            }
        };
    }

    private static function deviceMetrics(): LayoutMetricsInterface
    {
        return new class implements LayoutMetricsInterface {
            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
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
        };
    }

    /**
     * @return array<string, array{float, float, float, float}> The first rect of every element with an id, and of each text child of the paragraph by index
     */
    private function bounds(string $html, ?TextMeasurerInterface $measurer = null, ?LayoutMetricsInterface $metrics = null): array
    {
        $context = new RenderingContext(400, 300, $measurer ?? new KerningTextMeasurer(), null, $metrics, new FontStyle('serif', 16, 20));
        $result = (new HtmlRenderer())->render('<!doctype html><style>body{margin:8px}p{margin:0}</style>'.$html, $context);
        $bounds = [];
        $document = $result->getDocument();
        // The box around the boxes of each element: a culled inline element has one per item in it
        foreach ($document->querySelectorAll('[id]') as $element) {
            $rects = $result->getBounds($element);
            $left = min(\array_map(static fn ($rect): float => $rect->x, $rects));
            $bounds[$element->id] = [$left, $rects[0]->y - 8.0, max(\array_map(static fn ($rect): float => $rect->x + $rect->width, $rects)) - $left, $rects[0]->height];
        }
        foreach ($document->querySelector('p')->childNodes as $index => $node) {
            if ($node instanceof \Dom\Text && $rects = $result->getBounds($node)) {
                $bounds['#'.$index] = [$rects[0]->x, $rects[0]->y - 8.0, $rects[0]->width, $rects[0]->height];
            }
        }

        return $bounds;
    }
}

/**
 * Every grapheme is 10px wide; each pair of graphemes, "AV" by default, kerns by -3, the first glyph taking -2 and the second -1.
 */
final class KerningTextMeasurer implements RunContextTextMeasurerInterface
{
    /** @var list<string> */
    private readonly array $pairs;

    public function __construct(string ...$pairs)
    {
        $this->pairs = $pairs ? array_values($pairs) : ['AV'];
    }

    public function measure(string $text, FontStyle $font): TextMetrics
    {
        $width = 10.0 * mb_strlen($text) + $font->letterSpacing * mb_strlen($text);
        foreach ($this->pairs as $pair) {
            $width -= 3.0 * substr_count($text, $pair);
        }

        return new TextMetrics($width, 15.0, 5.0, xHeight: 7.0);
    }

    public function measureInRun(string $previous, string $text, string $next, FontStyle $font): float
    {
        $width = $this->measure($text, $font)->width;
        foreach ($this->pairs as $pair) {
            if (str_ends_with($text, $pair[0]) && str_starts_with($next, $pair[1])) {
                $width -= 2.0;
            }
            if (str_ends_with($previous, $pair[0]) && str_starts_with($text, $pair[1])) {
                $width -= 1.0;
            }
        }

        return $width;
    }
}
