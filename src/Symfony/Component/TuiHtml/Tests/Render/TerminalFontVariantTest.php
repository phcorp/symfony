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
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class TerminalFontVariantTest extends TestCase
{
    public function testFractionMeasurementPreservesLogicalCaretBoundaries()
    {
        $font = new FontStyle('monospace', 16, 16, 400, 'ltr', 'normal', 0, 0, 'normal', 'diagonal-fractions');
        $metrics = new TerminalTextMeasurer()->measure('1/2', $font);
        $this->assertSame(8.0, $metrics->width);
        $this->assertSame([0.0, 0.0, 0.0, 8.0], $metrics->caretPositions);
    }

    public function testBackendConsumesSemanticFontVariants()
    {
        $op = ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'width' => 40.0, 'height' => 16.0, 'text' => '1/2 2', 'color' => '#ffffff', 'font-variant-numeric' => 'diagonal-fractions', 'font-variant-position' => 'super'];
        $line = new DisplayListRenderer()->render(new DisplayList([$op]), 10, 1)[0];
        // The whole-run script fallback preserves the vulgar fraction, which has no superscript mapping.
        $this->assertSame('½ 2', rtrim(AnsiUtils::stripAnsiCodes($line)));
        $op['text'] = 'SS';
        $op['font-variant-caps'] = 'all-small-caps';
        $op['font-variant-position'] = 'normal';
        $line = new DisplayListRenderer()->render(new DisplayList([$op]), 10, 1)[0];
        $this->assertSame('ꜱꜱ', rtrim(AnsiUtils::stripAnsiCodes($line)));
    }

    public function testFractionAndSpacingUseOneComposedBoundaryMap()
    {
        $font = new FontStyle('monospace', 16, 16, 400, 'ltr', 'normal', 8, 8, 'normal', 'diagonal-fractions');
        $metrics = new TerminalTextMeasurer()->measure('1/2 A', $font);
        $this->assertSame(48.0, $metrics->width);
        $this->assertSame([0.0, 0.0, 0.0, 16.0, 40.0, 48.0], $metrics->caretPositions);
    }

    public function testTerminalFractionIsAtomicDuringActualLayout()
    {
        $measurer = new TerminalTextMeasurer();
        $box = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', ['font-size' => '16px', 'line-height' => '16px', 'width' => '16px', 'font-variant-numeric' => 'diagonal-fractions', 'overflow-wrap' => 'anywhere'], [], 'a1/2b');
        $fragment = new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine($measurer)->layout($box, 16, 100);
        $list = new \Symfony\Component\HtmlRenderer\Paint\Painter($measurer)->paint($fragment);
        $text = array_values(array_filter($list->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(['a1/2', 'b'], array_column($text, 'text'));
        $lines = new DisplayListRenderer()->render($list, 2, 2);
        $this->assertSame(['a½', 'b'], \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $lines));
    }

    public function testFractionCombiningMarkKeepsSourceGraphemeMap()
    {
        $metrics = new TerminalTextMeasurer()->measure("1/2\u{0301}", new FontStyle('monospace', 16, 16, 400, 'ltr', 'normal', 0, 0, 'normal', 'diagonal-fractions'));
        $this->assertSame(8.0, $metrics->width);
        $this->assertSame([0.0, 0.0, 0.0, 8.0], $metrics->caretPositions);
        $this->assertSame([0, 3], $metrics->atomicClusterBoundaries);
    }

    public function testRtlFractionSpacingUsesVisualMarkerBoundariesWithoutSorting()
    {
        if (!\Symfony\Component\Tui\Ansi\Bidi::isEnabled()) {
            $this->markTestSkipped('The Intl extension is needed for terminal bidi.');
        }
        $expanded = \Symfony\Component\TuiHtml\Internal\TerminalSpacing::expand('½ אב', 1, 1);
        $characters = grapheme_str_split($expanded['text']);
        $expected = [];
        foreach ([0, 0, 0, 1, 2, 3, 4] as $sourceBoundary) {
            $boundary = $expanded['boundaries'][$sourceBoundary];
            $marked = implode('', \array_slice($characters, 0, $boundary)).AnsiUtils::cursorMarker().implode('', \array_slice($characters, $boundary));
            $visual = \Symfony\Component\Tui\Ansi\Bidi::reorderLine($marked, 1);
            $expected[] = AnsiUtils::visibleWidth(substr($visual, 0, strpos($visual, AnsiUtils::cursorMarker()))) * 8.0;
        }
        $font = new FontStyle('monospace', 16, 16, 400, 'rtl', 'normal', 8, 8, 'normal', 'diagonal-fractions');
        $this->assertSame($expected, new TerminalTextMeasurer()->measure('1/2 אב', $font)->caretPositions);
    }

    public function testActualFractionSelectionAndCaretKeepWholeGlyph()
    {
        $measurer = new TerminalTextMeasurer();
        $selection = new \Symfony\Component\HtmlRenderer\Text\TextSelection(2, 3, true, '#ff0000', '#0000ff');
        $box = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'inline-block', ['font-size' => '16px', 'line-height' => '16px', 'font-variant-numeric' => 'diagonal-fractions'], [], '1/2', null, $selection);
        $fragment = new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine($measurer)->layout($box, 100, 100);
        $list = new \Symfony\Component\HtmlRenderer\Paint\Painter($measurer)->paint($fragment);
        $text = array_values(array_filter($list->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(['1/2'], array_column($text, 'text'));
        $carets = array_values(array_filter($list->getOperations(), static fn (array $op): bool => 'caret' === $op['type']));
        $this->assertSame(8.0, $carets[0]['x']);
        $line = new DisplayListRenderer()->render($list, 3, 1)[0];
        $this->assertStringStartsWith('½', AnsiUtils::stripAnsiCodes($line));
    }

    public function testExplicitPositionWinsOverTerminalVerticalAlignFallback()
    {
        $op = ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0, 'text' => '2', 'color' => '#ffffff', 'vertical-align' => 'sub', 'font-variant-position' => 'super'];
        $line = new DisplayListRenderer()->render(new DisplayList([$op]), 1, 1)[0];
        $this->assertSame('²', AnsiUtils::stripAnsiCodes($line));
        $this->assertSame(8.0, new TerminalTextMeasurer()->measure('2', new FontStyle('monospace', 16, 16, 400, 'ltr', 'normal', 0, 0, 'normal', 'normal', 'super'))->width);
    }

    public function testCoreUppercaseRemainsSemanticBeforeTerminalSmallCaps()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p style="text-transform:uppercase;font-variant-caps:all-small-caps;margin:0">ß</p>');
        $result = new \Symfony\Component\HtmlRenderer\HtmlRenderer()->render($document, new \Symfony\Component\HtmlRenderer\RenderingContext(100, 100, new TerminalTextMeasurer()));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame('SS', $text[0]['text']);
        $lines = new DisplayListRenderer()->render($result->getDisplayList(), 10, 8);
        $this->assertStringContainsString('ꜱꜱ', implode('', \array_map(AnsiUtils::stripAnsiCodes(...), $lines)));
    }
}
