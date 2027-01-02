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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\Text\LineBreaks;
use Symfony\Component\HtmlRenderer\Text\TextSelection;

final class ContextualSelectionTest extends TestCase
{
    #[DataProvider('provideContexts')]
    public function testSelectionKeepsWholeRunContextAndPaintsAlphaOnce(string $text, array $positions, int $from, int $to, float $selectedX, float $selectedWidth)
    {
        $measurer = new class($text, $positions) implements TextMeasurerInterface {
            public function __construct(private readonly string $run, private readonly array $positions)
            {
            }

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return $text === $this->run ? new TextMetrics(8, 8, 2, $this->positions) : new TextMetrics(LineBreaks::graphemeCount($text) * 8, 8, 2);
            }
        };
        $box = new Box(null, 'inline-block', ['font-size' => '16px', 'line-height' => '16px', 'color' => 'rgba(255,0,0,.5)'], [], $text, null, new TextSelection($from, $to, false, 'rgba(0,0,255,.5)', 'transparent'));
        $fragment = new LayoutEngine($measurer)->layout($box, 100, 100);
        $ops = new Painter($measurer)->paint($fragment)->getOperations();
        $background = array_values(array_filter($ops, static fn (array $op): bool => 'rectangle' === $op['type']))[0];
        $this->assertSame($selectedX, $background['x']);
        $this->assertSame($selectedWidth, $background['width']);
        $glyphs = array_values(array_filter($ops, static fn (array $op): bool => 'text' === $op['type']));
        $this->assertNotEmpty($glyphs);
        foreach ($glyphs as $glyph) {
            $this->assertSame($text, $glyph['text'], 'Selection must not reshape a substring of the measured contextual run.');
        }
        // Disjoint clips paint each half-alpha glyph region once, not base text plus a selected overlay.
        foreach ([1.0, 5.0] as $x) {
            $clips = [];
            $coverage = 0;
            $alpha = 0.0;
            foreach ($ops as $op) {
                if ('push-clip' === $op['type']) {
                    $clips[] = $op;
                } elseif ('pop-clip' === $op['type']) {
                    array_pop($clips);
                } elseif ('text' === $op['type'] && array_all($clips, static fn (array $clip): bool => $x >= $clip['x'] && $x < $clip['x'] + $clip['width'])) {
                    ++$coverage;
                    $paint = ColorValue::parse($op['color'])[1];
                    $alpha = $paint + (1 - $paint) * $alpha;
                }
            }
            $this->assertSame(1, $coverage);
            $this->assertSame(0.5, $alpha);
            $this->assertSame([], $clips);
        }
    }

    public function testTextMaskIsIndependentOfSelectionClips()
    {
        $provider = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return 'fi' === $text ? new TextMetrics(8, 8, 2, [0.0, 4.0, 8.0]) : new TextMetrics(LineBreaks::graphemeCount($text) * 8, 8, 2);
            }
        };
        $box = new Box(null, 'inline-block', ['background-color' => 'red', 'background-clip' => 'text'], [], 'fi', null, new TextSelection(0, 1));
        $fragment = new LayoutEngine($provider)->layout($box, 100, 100);
        $ops = new Painter($provider)->paint($fragment)->getOperations();
        $masked = array_values(array_filter($ops, static fn (array $op): bool => isset($op['text-mask'])))[0];
        $this->assertSame(['fi'], array_column($masked['text-mask'], 'text'));
    }

    public static function provideContexts(): iterable
    {
        yield 'contracted numeric run' => ['1/2', [0.0, 0.0, 0.0, 8.0], 2, 3, 0.0, 8.0];
        yield 'unique caret positions still depend on full shaping context' => ['fi', [0.0, 4.0, 8.0], 0, 1, 0.0, 4.0];
    }
}
