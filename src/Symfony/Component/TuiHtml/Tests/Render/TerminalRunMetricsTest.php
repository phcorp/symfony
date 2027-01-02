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
use Symfony\Component\Tui\Ansi\Bidi;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class TerminalRunMetricsTest extends TestCase
{
    #[DataProvider('texts')]
    public function testDetailedBoundsPreserveCompactMeasurementAndUnicodeCells(string $text, array $bounds)
    {
        $measurer = new TerminalTextMeasurer();
        $font = new FontStyle('monospace', 16, 16);
        $ordinary = $measurer->measure($text, $font);
        $this->assertNull($ordinary->caretPositions);
        $run = $measurer->measureRun($text, $font);
        $this->assertSame($bounds, self::bounds($run));
        $this->assertSame($ordinary->caretPositions, $run->caretPositions);
        $this->assertSame([$ordinary->width, $ordinary->ascent, $ordinary->descent, $ordinary->normalLineHeight, $ordinary->atomicClusterBoundaries], [$run->width, $run->ascent, $run->descent, $run->normalLineHeight, $run->atomicClusterBoundaries]);
        $this->assertNull($measurer->measure($text, $font)->caretPositions);
        $scaled = $measurer->withTextSizing()->measureRun($text, new FontStyle('monospace', 32, 32));
        $this->assertSame(\array_map(static fn (array $cluster): array => [$cluster[0], $cluster[1], $cluster[2] * 2, $cluster[3] * 2], $bounds), self::bounds($scaled));
    }

    #[DataProvider('shapedTexts')]
    public function testDetailedRequestsKeepExistingShapedBoundaryAndAtomicData(string $text, FontStyle $font)
    {
        if ('rtl' === $font->direction && !Bidi::isEnabled()) {
            $this->markTestSkipped('The Intl extension is needed for existing shaped bidi metrics.');
        }
        $measurer = new TerminalTextMeasurer();
        $this->assertNotNull($measurer->measure($text, $font)->caretPositions);
        $ordinary = get_object_vars($measurer->measure($text, $font));
        $run = $measurer->measureRun($text, $font);
        $detailed = get_object_vars($run);
        unset($ordinary['glyphClusters'], $detailed['glyphClusters']);
        $this->assertEquals($ordinary, $detailed);
        $this->assertNotEmpty($run->glyphClusters);
        foreach ($run->glyphClusters as $cluster) {
            $this->assertGreaterThan($cluster['start'], $cluster['end']);
            $this->assertGreaterThan(0, $cluster['bounds']->width);
            $this->assertLessThanOrEqual($run->width, $cluster['bounds']->x + $cluster['bounds']->width);
        }
    }

    public function testGlyphDirectionUsesParagraphResolutionAndSurvivesEscapedSourceMapping()
    {
        if (!Bidi::isEnabled()) {
            $this->markTestSkipped('The Intl extension is needed for resolved glyph directions.');
        }
        $measurer = new TerminalTextMeasurer();
        $font = new FontStyle('monospace', 16, 16, 400, 'rtl');
        $standalone = $measurer->measureRun(')', $font);
        $this->assertArrayHasKey('direction', $standalone->glyphClusters[0]);
        $this->assertSame('rtl', $standalone->glyphClusters[0]['direction']);
        $text = 'Say (one two three four five six seven now).';
        $run = $measurer->measureRun($text, $font);
        $close = array_values(array_filter($run->glyphClusters, static fn (array $cluster): bool => 42 === $cluster['start']));
        $this->assertCount(1, $close);
        $this->assertSame('ltr', $close[0]['direction']);
        $escaped = $measurer->measureRun("\x1b[31m".$text."\x1b[0m", $font);
        $this->assertSame(array_column($run->glyphClusters, 'direction'), array_column($escaped->glyphClusters, 'direction'));
        $this->assertSame(\array_map(static fn (array $cluster): int => $cluster['start'] + 5, $run->glyphClusters), array_column($escaped->glyphClusters, 'start'));
    }

    public static function texts(): iterable
    {
        yield 'empty' => ['', []];
        yield 'ascii' => ['ab', [[0, 1, 0.0, 8.0], [1, 2, 8.0, 8.0]]];
        yield 'wide and combining' => ["A中e\u{0301}", [[0, 1, 0.0, 8.0], [1, 2, 8.0, 16.0], [2, 3, 24.0, 8.0]]];
        yield 'escape is zero width' => ["a\x1b[31mb", [[0, 1, 0.0, 8.0], [6, 7, 8.0, 8.0]]];
    }

    public static function shapedTexts(): iterable
    {
        yield 'spacing' => ['ab cd', new FontStyle('monospace', 16, 16, 400, 'ltr', 'normal', 8, 8)];
        yield 'transformed typography' => ['1/2', new FontStyle('monospace', 16, 16, 400, 'ltr', 'normal', 0, 0, 'normal', 'diagonal-fractions')];
        yield 'rtl' => ['אבג', new FontStyle('monospace', 16, 16, 400, 'rtl')];
    }

    private static function bounds(\Symfony\Component\HtmlRenderer\Font\TextMetrics $metrics): array
    {
        return \array_map(static fn (array $cluster): array => [$cluster['start'], $cluster['end'], $cluster['bounds']->x, $cluster['bounds']->width], $metrics->glyphClusters ?? []);
    }
}
