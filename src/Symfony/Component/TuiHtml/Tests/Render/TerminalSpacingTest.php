<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Ansi\Bidi;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Internal\TerminalSpacing;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class TerminalSpacingTest extends TestCase
{
    public function testLegacySpacingThresholdAndExpansion()
    {
        $this->assertSame(0, TerminalSpacing::cells(5.99, 8));
        $this->assertSame(1, TerminalSpacing::cells(6, 8));
        $this->assertSame(0, TerminalSpacing::cells(-8, 8));
        $this->assertSame(10000, TerminalSpacing::cells(1e9, 8));
        $this->assertSame(['text' => 'A  B', 'boundaries' => [0, 3, 4]], TerminalSpacing::expand('AB', 2, 3));
        // Word spacing widens the spaces, not the gaps between letters
        $this->assertSame(['text' => 'A  B        C', 'boundaries' => [0, 3, 6, 12, 13]], TerminalSpacing::expand('AB C', 2, 3));
        $this->assertSame(['text' => '  A B', 'boundaries' => [2, 4, 5]], TerminalSpacing::expand('AB', 1, 1, true));
        $this->assertSame(['text' => 'A', 'boundaries' => [0, 1]], TerminalSpacing::expand('A', 10000, 10000));
        $this->assertSame("\u{100000}\u{100001}  A", TerminalSpacing::expand("\u{100000}\u{100001}A", 2, 0)['text']);
        $metrics = new TerminalLayoutMetrics(new TerminalTextMeasurer());
        $this->assertSame(2.0, $metrics->constrainLength(2.0, 'letter-spacing', false));
        $this->assertSame(-2.0, $metrics->constrainLength(-2.0, 'word-spacing', false));
    }

    public function testTheLetterSpacingOfARunGoesOnBetweenThePartsItIsBrokenInto()
    {
        $rows = static function (string $html, int $count = 1): array {
            $lines = (new HtmlBuilder())->build('<style>body,p{margin:0}</style>'.$html)->getRoot()->render(new RenderContext(40, 4));

            return \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), \array_slice($lines, 0, $count));
        };

        $this->assertSame(['a b   c d'], $rows('<p style="letter-spacing:1ch">ab cd</p>'));
        // An inline element breaks its text at its words
        $this->assertSame(['a b   c d', 'e f   g h'], $rows('<p style="letter-spacing:1ch;width:12ch">ab cd ef gh</p>', 2));
        $this->assertSame(['x a b   c d', 'e f   g h'], $rows('<p style="letter-spacing:1ch;width:12ch">x<span>ab cd ef gh</span></p>', 2));
        // A word broken anywhere is broken between its letters
        $this->assertSame(['a b c', 'd e f', 'g h'], $rows('<p style="letter-spacing:1ch;overflow-wrap:anywhere;width:6ch">abcdefgh</p>', 3));
        $this->assertSame(['a b c', 'd e f', 'g h'], $rows('<p style="letter-spacing:1ch;word-break:break-all;width:6ch">abcdefgh</p>', 3));
    }

    public function testTheLetterSpacingGoesOnFromTheTextOfOneElementToTheNext()
    {
        $rows = static function (string $html, int $count = 1): array {
            $lines = (new HtmlBuilder())->build('<style>body,p{margin:0}</style>'.$html)->getRoot()->render(new RenderContext(40, 4));

            return \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), \array_slice($lines, 0, $count));
        };

        $this->assertSame(['a b   c d   e f'], $rows('<p style="letter-spacing:1ch">ab <b>cd</b> ef</p>'));
        $this->assertSame(['a b c d e f'], $rows('<p style="letter-spacing:1ch">ab<i><b>cd</b></i>ef</p>'));
        // A word made of the text of two elements wraps whole, spaced
        $this->assertSame(['a b', 'c d e f'], $rows('<p style="letter-spacing:1ch;width:10ch"><span>ab cd</span>ef</p>', 2));
        // The spacing of a letter is the spacing of its own element
        $this->assertSame(['abc d'], $rows('<p>ab<span style="letter-spacing:1ch">c</span>d</p>'));
        // No gap before an element that is not text, nor at the end of the line
        $this->assertSame(['a b'], $rows('<p style="letter-spacing:1ch">ab<span style="display:none">cd</span></p>'));
        $this->assertSame(['x   0 y'], $rows('<p style="letter-spacing:1ch">x <b>0</b>y</p>'));
        // Formatting whitespace and boxes out of the flow do not go on the line
        $this->assertSame(['                 a b'], $rows("<p style=\"letter-spacing:1ch;text-align:right;width:20ch\"><b>ab</b>\n</p>"));
        $this->assertSame(['                 a b'], $rows('<p style="letter-spacing:1ch;text-align:right;width:20ch;position:relative">ab<span style="position:absolute;top:1em;left:0">z</span></p>'));
        $this->assertSame(['                 a b'], $rows('<p style="letter-spacing:1ch;text-align:right;width:20ch">ab<span style="float:left;height:0;overflow:hidden">z</span></p>'));
    }

    public function testMeasuredGraphemePositionsUseTheSameExpandedDeviceText()
    {
        $measurer = new TerminalTextMeasurer();
        $metrics = $measurer->measure('A中é', new FontStyle('monospace', 16, 16, 400, 'ltr', 'normal', 8));
        $this->assertSame(48.0, $metrics->width);
        $this->assertSame([0.0, 16.0, 40.0, 48.0], $metrics->caretPositions);
        $this->assertSame(32.0, $measurer->measure('A中é', new FontStyle('monospace', 16, 16, 400, 'ltr', 'normal', -8))->width);
    }

    public function testExpandedTextIsClampedToItsByteBudget()
    {
        $text = str_repeat('A ', 500);
        $expanded = TerminalSpacing::expand($text, 10000, 10000);
        // Both spacings are clamped to 5595 columns
        $this->assertSame(8387905, \strlen($expanded['text']));
        $this->assertSame(str_repeat('A', 500), str_replace(' ', '', $expanded['text']));
        $this->assertSame([0, 5596, 16787], \array_slice($expanded['boundaries'], 0, 3));
        $this->assertSame(['length' => 8387905, 'boundaries' => $expanded['boundaries']], TerminalSpacing::advances($text, 10000, 10000));
    }

    public function testHostileSpacingIsMeasuredWithoutExpandingTheText()
    {
        $measurer = new TerminalTextMeasurer();
        $text = str_repeat('a', 2000);
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();
        $metrics = $measurer->measure($text, new FontStyle('monospace', 16, 16, 400, 'ltr', 'normal', 32000));
        $this->assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $before);
        $this->assertSame(7998000 * 8.0, $metrics->width);
        $this->assertSame([0.0, 4001 * 8.0, 8002 * 8.0], \array_slice($metrics->caretPositions, 0, 3));
        $clamped = $measurer->measure($text, new FontStyle('monospace', 16, 16, 400, 'ltr', 'normal', 80000));
        $this->assertLessThanOrEqual(8 * 1024 * 1024 * 8.0, $clamped->width);
    }

    public function testHostileSpacingPaintsInsteadOfFailingTheFrame()
    {
        $operation = ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'width' => 80.0, 'height' => 16.0, 'text' => str_repeat('a', 2000), 'color' => '#ff0000', 'letter-spacing' => 80000.0];
        $lines = (new DisplayListRenderer())->render(new DisplayList([$operation]), 10, 1);
        $this->assertSame('a', rtrim(AnsiUtils::stripAnsiCodes($lines[0])));
    }

    public function testSpacedTextMeasuresTheSameWithoutExpandingIt()
    {
        $measurer = new TerminalTextMeasurer();
        foreach (['ab c', 'a', 'x y  z!'] as $text) {
            foreach ([[8, 0], [16, 8], [0, 24]] as [$letters, $words]) {
                $font = new FontStyle('monospace', 16, 16, 400, 'ltr', 'normal', $letters, $words);
                $expanded = TerminalSpacing::expand($text, (int) ($letters / 8), (int) ($words / 8));
                $positions = [0.0];
                foreach (str_split($expanded['text']) as $index => $character) {
                    $positions[] = ($index + 1) * 8.0;
                }
                $metrics = $measurer->measure($text, $font);
                $this->assertSame(\strlen($expanded['text']) * 8.0, $metrics->width);
                $this->assertSame(\array_map(static fn (int $boundary): float => $positions[$boundary], $expanded['boundaries']), $metrics->caretPositions);
            }
        }
    }

    public function testBackendPaintsTheSameWideAndCombiningGlyphAdvances()
    {
        $operation = ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'width' => 48.0, 'height' => 16.0, 'text' => 'A中é', 'color' => '#ff0000', 'letter-spacing' => 8.0];
        $lines = (new DisplayListRenderer())->render(new DisplayList([$operation]), 10, 1);
        $this->assertSame('A 中 é', rtrim(AnsiUtils::stripAnsiCodes($lines[0])));
        $operation['letter-spacing'] = 5.99;
        $lines = (new DisplayListRenderer())->render(new DisplayList([$operation]), 10, 1);
        $this->assertSame('A中é', rtrim(AnsiUtils::stripAnsiCodes($lines[0])));
    }

    public function testSpacingCaretMapPreservesVisualBidiOrder()
    {
        if (!Bidi::isEnabled()) {
            $this->markTestSkipped('The Intl extension is needed for terminal bidi.');
        }
        foreach (['אבג', 'Aאב 中B', 'مرحبا', "A\u{202e}BC\u{202c}D"] as $text) {
            $expanded = TerminalSpacing::expand($text, 1, 2);
            $characters = grapheme_str_split($expanded['text']);
            $expected = [];
            foreach ($expanded['boundaries'] as $boundary) {
                $marked = implode('', \array_slice($characters, 0, $boundary)).AnsiUtils::cursorMarker().implode('', \array_slice($characters, $boundary));
                $visual = Bidi::reorderLine($marked, 1);
                $expected[] = AnsiUtils::visibleWidth(substr($visual, 0, strpos($visual, AnsiUtils::cursorMarker()))) * 8.0;
            }
            $this->assertSame($expected, (new TerminalTextMeasurer())->measure($text, new FontStyle('monospace', 16, 16, 400, 'rtl', 'normal', 8, 16))->caretPositions);
        }
    }
}
