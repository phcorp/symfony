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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Ansi\Bidi;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class TerminalGlyphSourceTest extends TestCase
{
    #[DataProvider('sources')]
    public function testGlyphBoundsReferToOriginalGraphemeRanges(string $source, array $expected)
    {
        $measurer = new TerminalTextMeasurer();
        $font = new FontStyle('monospace', 16, 16);
        $compact = $measurer->measure($source, $font);
        $detailed = $measurer->measureRun($source, $font);
        $clusters = \array_map(static fn (array $cluster): array => [$cluster['start'], $cluster['end'], $cluster['bounds']->x, $cluster['bounds']->width], $detailed->glyphClusters ?? []);
        $this->assertSame($expected, $clusters);
        $this->assertSame([$compact->width, $compact->ascent, $compact->descent, $compact->normalLineHeight, $compact->atomicClusterBoundaries], [$detailed->width, $detailed->ascent, $detailed->descent, $detailed->normalLineHeight, $detailed->atomicClusterBoundaries]);
    }

    public function testDetailedCaretDataKeepsTheCompactCursorContract()
    {
        $source = "a\x1b[31m\u{0301}b";
        $font = new FontStyle('monospace', 16, 16);
        $measurer = new TerminalTextMeasurer();
        $metrics = $measurer->measureRun($source, $font);
        if (null !== $metrics->caretPositions) {
            $this->assertCount(grapheme_strlen($source) + 1, $metrics->caretPositions);
        }
        $this->assertSame($measurer->measure($source, $font)->caretPositions, $metrics->caretPositions);
    }

    #[DataProvider('decoratedSources')]
    public function testEscapeAdaptationPreservesShapedGlyphsAndOriginalSource(string $source, FontStyle $font)
    {
        if ('rtl' === $font->direction && !Bidi::isEnabled()) {
            $this->markTestSkipped('Intl is needed for bidi shaping.');
        }
        $measurer = new TerminalTextMeasurer();
        $plain = AnsiUtils::stripAnsiCodes($source);
        $clean = $measurer->measureRun($plain, $font);
        $decorated = $measurer->measureRun($source, $font);
        $this->assertCount(\count($clean->glyphClusters), $decorated->glyphClusters);
        $sourceGraphemes = grapheme_str_split($source);
        $plainGraphemes = grapheme_str_split($plain);
        foreach ($decorated->glyphClusters as $index => $cluster) {
            $expected = $clean->glyphClusters[$index];
            $this->assertEquals($expected['bounds'], $cluster['bounds']);
            $actualText = implode('', \array_slice($sourceGraphemes, $cluster['start'], $cluster['end'] - $cluster['start']));
            $expectedText = implode('', \array_slice($plainGraphemes, $expected['start'], $expected['end'] - $expected['start']));
            $this->assertSame($expectedText, AnsiUtils::stripAnsiCodes($actualText));
        }
    }

    public static function decoratedSources(): iterable
    {
        $font = new FontStyle('monospace', 16, 16);
        yield 'family emoji split by color' => ["👩\x1b[31m‍👩‍👧‍👦z", $font];
        yield 'hyperlink and combining sequence' => ["\x1b]8;;https://example.org\x1b\\a\x1b[31m\u{0301}中\x1b]8;;\x1b\\", $font];
        yield 'fraction with a color boundary' => ["1\x1b[31m/2x", new FontStyle('monospace', 16, 16, 400, 'ltr', 'normal', 0, 0, 'normal', 'diagonal-fractions')];
        yield 'spacing with a combining color boundary' => ["a\x1b[31m\u{0301} b", new FontStyle('monospace', 16, 16, 400, 'ltr', 'normal', 8, 8)];
        yield 'rtl color boundary' => ["א\x1b[31mבג", new FontStyle('monospace', 16, 16, 400, 'rtl')];
    }

    public static function sources(): iterable
    {
        yield 'combining mark after color' => ["a\x1b[31m\u{0301}b", [[0, 6, 0.0, 8.0], [6, 7, 8.0, 8.0]]];
        yield 'leading color before combining cluster' => ["\x1b[31ma\u{0301}b", [[5, 6, 0.0, 8.0], [6, 7, 8.0, 8.0]]];
        yield 'reset after cluster' => ["a\u{0301}\x1b[0mb", [[0, 1, 0.0, 8.0], [5, 6, 8.0, 8.0]]];
        yield 'zero width source remains a cluster' => ["a\u{0301}中", [[0, 1, 0.0, 8.0], [1, 2, 8.0, 16.0]]];
    }
}
