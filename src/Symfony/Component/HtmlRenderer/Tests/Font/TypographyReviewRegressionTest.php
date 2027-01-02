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
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\Text\LineBreaks;
use Symfony\Component\HtmlRenderer\Text\TextSelection;

final class TypographyReviewRegressionTest extends TestCase
{
    #[DataProvider('provideNested')]
    public function testInterCharacterJustificationKeepsAtomicGlyph(bool $nested)
    {
        $provider = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return '1/2' === $text ? new TextMetrics(8, 8, 2, [0.0, 0.0, 0.0, 8.0], [0, 3]) : new TextMetrics(LineBreaks::graphemeCount($text) * 8, 8, 2);
            }
        };
        $style = ['width' => '40px', 'text-align-last' => 'justify', 'text-justify' => 'inter-character', 'font-variant-numeric' => 'diagonal-fractions'];
        $box = new Box(null, 'block', $style, $nested ? [new Box(null, 'inline', [], [], '1/2'), new Box(null, 'inline', [], [], 'b')] : [], $nested ? null : '1/2');
        $fragment = new LayoutEngine($provider)->layout($box, 40, 100);
        $text = array_values(array_filter(new Painter($provider)->paint($fragment)->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame($nested ? ['1/2', 'b'] : ['1/2'], array_column($text, 'text'));
        if (!$nested) {
            $this->assertSame([8.0], array_column($text, 'width'));
        }
    }

    public static function provideNested(): iterable
    {
        yield 'direct text' => [false];
        yield 'nested inline' => [true];
    }

    public function testFullSelectionDoesNotClipOverflowVisibleInk()
    {
        $provider = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $count = LineBreaks::graphemeCount($text);

                return new TextMetrics($count * 8, 16, 4, \array_map(static fn (int $at): float => $at * 8.0, range(0, $count)));
            }
        };
        $box = new Box(null, 'inline-block', ['font-size' => '20px', 'line-height' => '8px', 'color' => 'red', 'overflow' => 'visible'], [], 'fi', null, new TextSelection(0, 2, false, 'red', 'transparent'));
        $ops = new Painter($provider)->paint(new LayoutEngine($provider)->layout($box, 100, 100))->getOperations();
        $this->assertSame([], array_values(array_filter($ops, static fn (array $op): bool => 'push-clip' === $op['type'])));
        $this->assertCount(1, array_filter($ops, static fn (array $op): bool => 'text' === $op['type']));
    }

    #[DataProvider('provideVisualPositions')]
    public function testPartialSelectionPreservesVisualOuterInkAndAlphaOnce(array $positions, bool $rtl)
    {
        $provider = new class($positions) implements TextMeasurerInterface {
            public function __construct(private array $positions)
            {
            }

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return 'jj' === $text ? new TextMetrics(16, 16, 4, $this->positions) : new TextMetrics(LineBreaks::graphemeCount($text) * 8, 16, 4);
            }
        };
        $box = new Box(null, 'inline-block', ['font-size' => '20px', 'line-height' => '8px', 'color' => 'rgba(255,0,0,.5)', 'overflow' => 'visible', 'direction' => $rtl ? 'rtl' : 'ltr'], [], 'jj', null, new TextSelection(0, 1, false, 'rgba(0,0,255,.5)', 'transparent'));
        $ops = new Painter($provider)->paint(new LayoutEngine($provider)->layout($box, 100, 100))->getOperations();
        foreach ([-2.0, 4.0, 12.0, 18.0] as $x) {
            foreach ([-6.0, 14.0] as $y) {
                $clips = [];
                $alpha = 0.0;
                $colors = [];
                foreach ($ops as $op) {
                    if ('push-clip' === $op['type']) {
                        $clips[] = $op;
                    } elseif ('pop-clip' === $op['type']) {
                        array_pop($clips);
                    } elseif ('text' === $op['type']) {
                        $this->assertSame('jj', $op['text']);
                        $inside = array_all($clips, static fn (array $c): bool => !(($c['clip-left'] ?? $c['clip-x'] ?? true) && $x < $c['x']) && !(($c['clip-right'] ?? $c['clip-x'] ?? true) && $x >= $c['x'] + $c['width']) && !(($c['clip-y'] ?? true) && ($y < $c['y'] || $y >= $c['y'] + $c['height'])));
                        if ($inside) {
                            $color = \Symfony\Component\HtmlRenderer\Css\ColorValue::parse($op['color']);
                            $alpha = $color[1] + (1 - $color[1]) * $alpha;
                            $colors[] = $color[0];
                        }
                    }
                }
                $this->assertSame(.5, $alpha, 'Each overflow-visible ink sample is painted exactly once.');
                $selected = $rtl ? $x >= 8 : $x < 8;
                $this->assertSame([$selected ? [0.0, 0.0, 1.0] : [1.0, 0.0, 0.0]], $colors);
                $this->assertSame([], $clips);
            }
        }
    }

    public static function provideVisualPositions(): iterable
    {
        yield 'ltr' => [[0.0, 8.0, 16.0], false];
        yield 'rtl' => [[16.0, 8.0, 0.0], true];
    }

    public function testNestedJustificationKeepsRepeatedSourceCaretBoundaries()
    {
        $provider = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return '1/2' === $text ? new TextMetrics(8, 8, 2, [0.0, 0.0, 0.0, 8.0], [0, 3]) : new TextMetrics(LineBreaks::graphemeCount($text) * 8, 8, 2);
            }
        };
        $fraction = new Box(null, 'inline', [], [], '1/2', null, new TextSelection(1, 2, true));
        $box = new Box(null, 'block', ['width' => '40px', 'text-align-last' => 'justify', 'text-justify' => 'inter-character'], [$fraction, new Box(null, 'inline', [], [], 'b')]);
        $fragment = new LayoutEngine($provider)->layout($box, 40, 100);
        $find = static function ($fragment) use (&$find): ?array {
            if ('1/2' === $fragment->text) {
                return $fragment->run?->caretPositions;
            }
            foreach ($fragment->children as $child) {
                if (null !== $found = $find($child)) {
                    return $found;
                }
            }

            return null;
        };
        $this->assertSame([0.0, 0.0, 0.0, 32.0], $find($fragment));
    }

    #[DataProvider('provideNested')]
    public function testInterWordJustificationDoesNotSplitWhitespaceInsideAtomicGlyph(bool $nested)
    {
        $provider = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return match ($text) {
                    'a b' => new TextMetrics(8, 8, 2, [0.0, 0.0, 0.0, 8.0], [0, 3]),
                    'a b Z' => new TextMetrics(24, 8, 2, [0.0, 0.0, 0.0, 8.0, 16.0, 24.0], [0, 3, 4, 5]),
                    default => new TextMetrics(LineBreaks::graphemeCount($text) * 8, 8, 2),
                };
            }
        };
        $children = $nested ? [new Box(null, 'inline', [], [], 'a b'), new Box(null, 'inline', [], [], ' Z')] : [];
        $box = new Box(null, 'block', ['width' => '40px', 'text-align-last' => 'justify', 'text-justify' => 'inter-word'], $children, $nested ? null : 'a b Z');
        $ops = new Painter($provider)->paint(new LayoutEngine($provider)->layout($box, 40, 100))->getOperations();
        $text = array_column(array_values(array_filter($ops, static fn (array $op): bool => 'text' === $op['type'])), 'text');
        $this->assertContains('a b', $text);
        $this->assertNotContains('a', $text);
        $this->assertNotContains('b', $text);
    }
}
