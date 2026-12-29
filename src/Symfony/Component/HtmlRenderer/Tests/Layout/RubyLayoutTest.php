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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Font\EmBoxTextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Html\BoxBuilder;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Layout\LayoutUnits;
use Symfony\Component\HtmlRenderer\Layout\PlacementMemo;
use Symfony\Component\HtmlRenderer\Layout\RubyColumn;
use Symfony\Component\HtmlRenderer\Layout\RubyGeometry;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class RubyLayoutTest extends TestCase
{
    public function testNarrowerRunSpreadsLikeChrome()
    {
        // Measured in Chrome 159: 東京 under とうきょうと gets 4, 8 and 4 of the 16 pixels; "x y" keeps 8 at each edge
        $this->assertSame([4.0, 8.0, 4.0], RubyGeometry::spread(16.0, '東京', 'space-around'));
        $this->assertSame([8.0, 16.0, 8.0], RubyGeometry::spread(32.0, 'x y', 'space-around', 8.0));
        $this->assertSame([3.5, 0.0, 3.5], RubyGeometry::spread(7.0, 'x', 'space-around'));
        $this->assertSame([0.0, 0.0, 7.0], RubyGeometry::spread(7.0, 'xy', 'start'));
        $this->assertSame([0.0, 7.0, 0.0], RubyGeometry::spread(7.0, '東京', 'space-between'));
    }

    public function testBaseOverhangIsCappedByHalfTheAnnotationFontSize()
    {
        $this->assertSame([4.0, 4.0], RubyGeometry::overhang(16.0, '東京', 'space-around', 8.0));
        $this->assertSame([0.0, 4.0], RubyGeometry::overhang(16.0, '東京', 'start', 8.0));
        $this->assertSame([0.0, 0.0], RubyGeometry::overhang(16.0, '', 'space-around', 8.0));
    }

    public function testEmBoxTakesTheWholePixelsTheFontPassesItBy()
    {
        // Chrome 159 on macOS: Times 16 (ascent 14, descent 4) has an em box of 12 and 4, Hiragino Sans 16 (14 and 2) one
        // of 14.078125 and 1.921875
        $this->assertSame([12.0, 4.0], RubyGeometry::emBox(new TextMetrics(28.4375, 14, 4), 12, 4));
        $this->assertSame([14.0, 2.0], RubyGeometry::emBox(new TextMetrics(16, 14, 2), 14.078125, 1.921875));
        $this->assertSame([14.0, 3.0], RubyGeometry::emBox(new TextMetrics(16, 14, 4), 13.765625, 2.234375));
    }

    public function testEmBoxOfAMeasurerIsIgnoredUnlessFiniteAndNonNegative()
    {
        $measurer = new class implements EmBoxTextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return new TextMetrics(8.0 * mb_strlen($text), 14, 4);
            }

            public function measureEmBox(string $text, FontStyle $font): ?array
            {
                return ['a' => [12.0, 4.0], 'b' => [\INF, 4.0], 'c' => [12.0, -1.0]][$text] ?? null;
            }
        };
        $units = new LayoutUnits($measurer, null, [], null, false);
        $font = new FontStyle('serif', 16, 18);
        $this->assertSame([12.0, 4.0], $units->emBox('a', $font));
        $this->assertNull($units->emBox('b', $font));
        $this->assertNull($units->emBox('c', $font));
        $this->assertNull($units->emBox('d', $font));
        $this->assertNull((new LayoutUnits(new MonospaceTextMeasurer(), null, [], null, false))->emBox('a', $font));
    }

    public function testPairIntrinsicWidthIsMaximumRatherThanSumOfRuns()
    {
        $pair = static fn () => new Box(null, 'ruby-pair', [], [new Box(null, 'ruby-base', [], [], 'AB'), new Box(null, 'ruby-text', ['font-size' => '5px', 'line-height' => '5px'], [], 'x')]);
        $root = new Box(null, 'block', ['width' => '22px', 'font-size' => '10px', 'line-height' => '10px'], [new Box(null, 'ruby', [], [$pair(), $pair()])]);
        $layout = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($root, 100, 100);
        // The annotation rises 6 above the line: its em box stands on the ideographic em box of the base, 9 over its baseline
        $this->assertSame(16.0, $layout->bounds->height);
    }

    public function testRubyPairsWrapBetweenBasesWithAnnotationsOnTheirOwnLine()
    {
        // Like Chrome, the line breaks between pairs where it may break between the texts of their bases, as between ideographs
        $pair = static fn () => new Box(null, 'ruby-pair', [], [new Box(null, 'ruby-base', [], [], '漢字'), new Box(null, 'ruby-text', ['font-size' => '5px', 'line-height' => '5px'], [], 'x')]);
        $root = new Box(null, 'block', ['width' => '15px', 'font-size' => '10px', 'line-height' => '10px'], [new Box(null, 'ruby', [], [$pair(), $pair()])]);
        $layout = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($root, 100, 100);
        $text = array_values(array_filter((new Painter())->paint($layout)->getOperations(), static fn (array $op) => 'text' === $op['type']));
        $this->assertSame(['漢字', 'x', '漢字', 'x'], array_column($text, 'text'));
        $this->assertSame([6.0, 0.0, 22.0, 16.0], array_column($text, 'y'));
        $this->assertSame([0.0, 3.75, 0.0, 3.75], array_column($text, 'x'));
        $this->assertSame(32.0, $layout->bounds->height);
    }

    public function testPairBrokenOverManyLinesMeasuresItsWordsInLinearTime()
    {
        // Like Chrome, a pair too wide for its line breaks inside its base and annotation, line after line: each line takes
        // the words that fit it from where the line before stopped, so that twice as many words measure about twice as much
        $counts = $lines = [];
        foreach ([200, 400] as $words) {
            $count = 0;
            $measurer = new class($count) implements TextMeasurerInterface {
                public function __construct(private int &$count)
                {
                }

                public function measure(string $text, FontStyle $font): TextMetrics
                {
                    $this->count += \strlen($text);

                    return new TextMetrics($font->size / 2 * mb_strlen($text), $font->size * .75, $font->size / 4);
                }
            };
            $html = '<!doctype html><style>body{margin:0;font:16px/32px serif}p{margin:0;width:200px}</style><p><ruby id="r">'.str_repeat('base ', $words).'<rt>'.str_repeat('note ', $words).'</rt></ruby></p>';
            $session = new HtmlRenderer()->createSession($html, new RenderingContext(300, 200, $measurer));
            $lines[] = \count($session->render()->getBounds($session->getDocument()->getElementById('r')));
            $counts[] = $count;
        }

        // 40 pixels a word, five a line
        $this->assertSame([40, 80], $lines);
        $this->assertLessThan(2.5 * $counts[0], $counts[1], json_encode($counts));
    }

    public function testPairBrokenOverManyLinesBesideTextsMeasuresItsWordsInLinearTime()
    {
        // A ruby box beside texts is measured for how far its annotations overhang them, but not one wider than its line,
        // whose pairs break: its words are still measured about twice as much for twice as many
        $counts = $lines = [];
        foreach ([200, 400] as $words) {
            $count = 0;
            $measurer = new class($count) implements TextMeasurerInterface {
                public function __construct(private int &$count)
                {
                }

                public function measure(string $text, FontStyle $font): TextMetrics
                {
                    $this->count += \strlen($text);

                    return new TextMetrics($font->size / 2 * mb_strlen($text), $font->size * .75, $font->size / 4);
                }
            };
            $html = '<!doctype html><style>body{margin:0;font:16px/32px serif}p{margin:0;width:200px}</style><p>a<ruby id="r">'.str_repeat('base ', $words).'<rt>'.str_repeat('note ', $words).'</rt></ruby>b</p>';
            $session = new HtmlRenderer()->createSession($html, new RenderingContext(300, 200, $measurer));
            $lines[] = \count($session->render()->getBounds($session->getDocument()->getElementById('r')));
            $counts[] = $count;
        }

        $this->assertSame([40, 80], $lines);
        $this->assertLessThan(2.5 * $counts[0], $counts[1], json_encode($counts));
    }

    public function testPairBrokenOverManyLinesCopiesTheWordsOfEachLineOnly()
    {
        // The rest of a broken pair is where it starts in its words, and only the part on each line, and the last rest, are
        // built: twice as many lines copy twice as much text, not four times as much
        $bytes = static function (Box $box) use (&$bytes): int {
            return \strlen($box->text ?? '') + array_sum(\array_map($bytes, $box->children));
        };
        $copied = [];
        foreach ([200, 400] as $count) {
            $words = static fn (string $word): array => \array_map(static fn (): Box => new Box(null, 'inline', [], [], $word.' '), range(1, $count));
            $pair = new Box(null, 'ruby-pair', [], [new Box(null, 'ruby-base', [], $words('base')), new Box(null, 'ruby-text', [], [new Box(null, 'ruby-text', [], $words('note'))])]);
            $trim = static fn (Box $word): Box => new Box(null, 'inline', [], [], rtrim($word->text));
            $column = RubyColumn::cut($pair, static fn (Box $word): array => [$word], static fn (Box $word): float => 8.0 * \strlen($word->text), $trim, $trim);
            [$base, $annotation, $lines, $total] = [0, 0, 1, 0];
            while (null !== $broken = $column->break($base, $annotation, 200.0)) {
                $total += $bytes($broken[0]);
                [$base, $annotation] = [$broken[1], $broken[2]];
                ++$lines;
            }
            $copied[] = [$lines, $total + $bytes($column->rest($base, $annotation))];
        }

        // Five words of 40 pixels a line, each copied once
        $this->assertSame([[40, 1922], [80, 3842]], $copied);
    }

    public function testForcedBreakInAnInlineBoxOfADocumentWithRuby()
    {
        // The line of a forced break lifted out of its inline box finds the em boxes of its texts with the style of its block
        $session = new HtmlRenderer()->createSession('<!doctype html><p><ruby>a<rt>b</rt></ruby></p><p><span id="a">a<br>b</span></p>', new RenderingContext(300, 200));
        $bounds = $session->render()->getBounds($session->getDocument()->getElementById('a'));
        $this->assertGreaterThan($bounds[0]->y, end($bounds)->y);
    }

    public function testTextWithoutEmBoxStandsForItWithItsAscentAndDescent()
    {
        // The space under the line before the ruby is the same whether the measurer tells the em box of the larger text as
        // its ascent and descent or does not tell it, while it tells that of the other text
        $render = static function (bool $tellsLarger): array {
            $measurer = new class($tellsLarger) implements EmBoxTextMeasurerInterface {
                public function __construct(private bool $tellsLarger)
                {
                }

                public function measure(string $text, FontStyle $font): TextMetrics
                {
                    return new TextMetrics($font->size / 2 * mb_strlen($text), $font->size * .875, $font->size / 4);
                }

                public function measureEmBox(string $text, FontStyle $font): ?array
                {
                    return match (true) {
                        'a' === $text => [$font->size * .75, $font->size / 4],
                        'b' === $text && $this->tellsLarger => [$font->size * .875, $font->size / 4],
                        default => null,
                    };
                }
            };
            $session = new HtmlRenderer()->createSession('<!doctype html><style>body{margin:0;font:16px/16px serif}p{margin:0}</style><p style="line-height:80px">a<span style="font-size:48px">b</span></p><p><ruby id="r">x<rt id="t" style="font-size:48px;line-height:48px">y</rt></ruby></p>', new RenderingContext(300, 200, $measurer));
            $result = $session->render();

            return [$result->getBounds($session->getDocument()->getElementById('r'))[0]->y, $result->getBounds($session->getDocument()->getElementById('t'))[0]->y];
        };
        $this->assertSame($render(true), $render(false));
    }

    public function testTheLineBreaksAsTheAnnotationsOverhangTheTextsBesideThemWhichMovesTheLineBackOnce()
    {
        // Half the font size a letter: "zz ab" takes 40 pixels, "xy" 16 under "annotation" 40, which overhangs the texts beside
        // the ruby box by 4 on each side, and "cd" 16, so that the line takes 88 pixels. It breaks as if the annotation
        // overhung them already, and its alignment moves "cd" back by these 8 pixels once, wherever it breaks
        $place = static function (int $width): array {
            $measurer = new class implements TextMeasurerInterface {
                public function measure(string $text, FontStyle $font): TextMetrics
                {
                    return new TextMetrics($font->size / 2 * mb_strlen($text), $font->size * .75, $font->size / 4);
                }
            };
            $session = new HtmlRenderer()->createSession('<!doctype html><style>body{margin:0;font:16px/32px serif}p{margin:0}</style><p id="p" style="width:'.$width.'px">zz ab<ruby>xy<rt>annotation</rt></ruby><span id="c">cd</span></p>', new RenderingContext(500, 200, $measurer));
            $result = $session->render();

            return [$result->getBounds($session->getDocument()->getElementById('p'))[0]->height > 40 ? 2 : 1, $result->getBounds($session->getDocument()->getElementById('c'))[0]->x];
        };

        $this->assertSame([1, 72.0], $place(400));
        $this->assertSame([1, 72.0], $place(88));
        $this->assertSame(2, $place(87)[0]);
    }

    public function testEachRubyBoxIsMeasuredForHowFarItsAnnotationsOverhangOncePerPass()
    {
        $measured = [];
        foreach ([8, 16] as $count) {
            $html = '<!doctype html><style>body{margin:0;font:16px/32px monospace}p{margin:0;width:200px}</style><p>'.str_repeat('a b<ruby>xy<rt>annotation</rt></ruby>c d ', $count).'</p>';
            $document = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
            $resources = new ResourceCollection(new ResourceLoader());
            $resolver = new StyleResolver($resources);
            $box = new BoxBuilder($resolver->resolve($document, 400, 200), $resolver, $resources, new \SplObjectStorage(), null, new \SplObjectStorage())->build($document->documentElement);
            $engine = new LayoutEngine(new MonospaceTextMeasurer());
            $engine->layout($box, 400, 200);
            $memo = new \ReflectionProperty(LayoutEngine::class, 'placementMemo')->getValue($engine);
            $measured[] = \count(new \ReflectionProperty(PlacementMemo::class, 'boxFacts')->getValue($memo)['ruby overhangs'] ?? []);
        }

        // One measure a ruby box, whatever the lines the paragraph is broken on and the room the line checks for
        $this->assertSame([8, 16], $measured);
    }
}
