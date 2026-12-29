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
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\TuiHtml\Internal\TextMarkers;
use Symfony\Component\TuiHtml\Render\CellBuffer;
use Symfony\Component\TuiHtml\Render\ColorRewriter;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class TranslucentRectangleOverlayTest extends TestCase
{
    public function testSourceOverKeepsGraphemesStylesLinksAndUnderlineColors()
    {
        $operations = [self::rectangle(0, 0, 64, 32, '#0000ff'), ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => "Ae\u{301}界", 'color' => '#ffffff', 'font-weight' => 700, 'font-style' => 'italic', 'text-decoration-line' => 'underline', 'text-decoration-color' => '#00ff00', 'href' => 'https://example.com', 'link-id' => 'overlay'], self::rectangle(0, 0, 64, 16, 'rgba(255, 0, 0, 0.5)')];
        $lines = new DisplayListRenderer()->render(new DisplayList($operations), 8, 2);
        $screen = new ScreenBuffer(8, 2);
        $screen->write(implode("\r\n", $lines));
        $cells = $screen->getCells();
        $this->assertSame('A', $cells[0][0]['char']);
        $this->assertSame("e\u{301}", $cells[0][1]['char']);
        $this->assertSame('界', $cells[0][2]['char']);
        foreach ([0, 1, 2] as $column) {
            $this->assertStringContainsString('38;2;255;128;128', $cells[0][$column]['style']);
            $this->assertStringContainsString('48;2;128;0;128', $cells[0][$column]['style']);
            $this->assertStringContainsString('58:2::128:128:0', $cells[0][$column]['style']);
            $this->assertStringContainsString(';3;', $cells[0][$column]['style']);
            $this->assertStringContainsString(';4;', $cells[0][$column]['style']);
        }
        $this->assertStringContainsString('https://example.com', $lines[0]);
    }

    public function testLaterOwnForegroundIsNotTintedByAnEarlierRectangle()
    {
        $screen = new ScreenBuffer(8, 2);
        $screen->write(implode("\r\n", new DisplayListRenderer()->render(new DisplayList([self::rectangle(0, 0, 64, 32, '#0000ff'), ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'AA', 'color' => '#ffffff'], self::rectangle(0, 0, 64, 16, 'rgba(255, 0, 0, 0.5)'), ['type' => 'text', 'x' => 8, 'y' => 0, 'text' => 'B', 'color' => '#00ff00']]), 8, 2)));
        $this->assertStringContainsString('38;2;255;128;128', $screen->getCells()[0][0]['style']);
        $this->assertStringContainsString('38;2;0;255;0', $screen->getCells()[0][1]['style']);
    }

    public function testWideGlyphCenterChoosesItsWholeInkWithoutDoubleTinting()
    {
        foreach ([[0, 8, '38;2;255;255;255'], [8, 8, '38;2;255;128;128'], [0, 16, '38;2;255;128;128']] as [$x, $width, $expected]) {
            $screen = new ScreenBuffer(8, 2);
            $screen->write(implode("\r\n", new DisplayListRenderer()->render(new DisplayList([['type' => 'text', 'x' => 0, 'y' => 0, 'text' => '界', 'color' => '#ffffff'], self::rectangle($x, 0, $width, 16, 'rgba(255, 0, 0, 0.5)')]), 8, 2)));
            $this->assertSame('界', $screen->getCells()[0][0]['char']);
            $this->assertStringContainsString($expected, $screen->getCells()[0][0]['style']);
        }
    }

    public function testClipOnlyRecolorsCoveredGlyphOwners()
    {
        $operations = [['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'ABCD', 'color' => '#ffffff'], ['type' => 'push-clip', 'x' => 8, 'y' => 0, 'width' => 16, 'height' => 16], self::rectangle(0, 0, 64, 16, 'rgba(255, 0, 0, 0.5)'), ['type' => 'pop-clip']];
        $screen = new ScreenBuffer(8, 2);
        $screen->write(implode("\r\n", new DisplayListRenderer()->render(new DisplayList($operations), 8, 2)));
        foreach ([0 => '38;2;255;255;255', 1 => '38;2;255;128;128', 2 => '38;2;255;128;128', 3 => '38;2;255;255;255'] as $column => $expected) {
            $this->assertStringContainsString($expected, $screen->getCells()[0][$column]['style']);
        }
    }

    public function testScaledPayloadCenterPreservesItsOwnershipAndOneColorRewrite()
    {
        $media = new MediaContext(ColorScheme::Dark, Density::Regular, false, false, false, null, false, 16777216, true);
        foreach ([[0, 16, '38;2;255;255;255'], [16, 16, '38;2;128;128;128'], [0, 32, '38;2;128;128;128']] as [$y, $height, $expected]) {
            $lines = new DisplayListRenderer(new TerminalTextMeasurer(), $media)->render(new DisplayList([['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'S', 'color' => '#ffffff', 'font-size' => 32], self::rectangle(0, $y, 16, $height, 'rgba(0, 0, 0, 0.5)')]), 8, 4);
            $payloads = iterator_to_array(TextMarkers::scaledPayloads($lines[0]));
            $this->assertCount(1, $payloads);
            $this->assertSame(2, $payloads[0][2]);
            $this->assertSame('S', AnsiUtils::stripAnsiCodes(TextMarkers::unscaledPayload($payloads[0][1])));
            $this->assertStringContainsString($expected, $payloads[0][1]);
        }
    }

    public function testCellTintPreservesCoverageAndNonColorMetadata()
    {
        $buffer = new CellBuffer(4, 1, true);
        $buffer->setDrawAlpha(.4);
        $buffer->writeAnsiLines(["\x1b]8;;https://example.com\x07\x1b[1;3;38;2;255;255;255m界e\u{301}"]);
        $before = iterator_to_array($buffer->getCoveredCells());
        $rewriter = new ColorRewriter(static fn (array $rgb, array $background): array => array_values(Color::rgb(...$rgb)->mix('#ff0000', 50)->toRgb()), ColorScheme::Dark);
        $buffer->setDrawAlpha(.5);
        $buffer->tint(0, 0, 3, '48;2;128;0;0', $rewriter->line(...));
        $after = iterator_to_array($buffer->getCoveredCells());
        foreach ($before as $index => $cell) {
            $this->assertSame(array_intersect_key($cell, array_flip(['text', 'width', 'attributes', 'link', 'scaled'])), array_intersect_key($after[$index], array_flip(['text', 'width', 'attributes', 'link', 'scaled'])));
            $this->assertEqualsWithDelta(.7, $after[$index]['alpha'], 1e-9);
            $this->assertSame('38;2;255;128;128', $after[$index]['foreground']);
        }
    }

    public function testTintRetainsBorderOwnershipForLaterContinuity()
    {
        $top = ['type' => 'border', 'x' => 0, 'y' => 0, 'width' => 24, 'height' => 16, 'color' => '#ffffff', 'sides' => []];
        $lower = $top;
        $lower['y'] = 16;
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            $top['sides'][$side] = ['thickness' => 'top' === $side ? 8. : 0., 'style' => 'solid', 'color' => '#ffffff'];
            $lower['sides'][$side] = ['thickness' => \in_array($side, ['left', 'right'], true) ? 8. : 0., 'style' => 'solid', 'color' => '#ffffff'];
        }
        $overlay = self::rectangle(0, 0, 24, 16, 'rgba(255, 0, 0, 0.5)');
        $lines = new DisplayListRenderer()->render(new DisplayList([$top, $overlay, $lower]), 3, 2);
        $this->assertSame(['┌─┐', '│ │'], \array_map(AnsiUtils::stripAnsiCodes(...), $lines));
        $text = ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => '───', 'color' => '#ffffff'];
        $lines = new DisplayListRenderer()->render(new DisplayList([$text, $overlay, $lower]), 3, 2);
        $this->assertSame(['───', '│ │'], \array_map(AnsiUtils::stripAnsiCodes(...), $lines));
    }

    public function testTransparentAndForcedColorRectanglesKeepTheirExistingCapabilityPolicy()
    {
        $text = ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'Text', 'color' => '#ffffff'];
        $renderer = new DisplayListRenderer();
        $this->assertSame($renderer->render(new DisplayList([$text]), 8, 2), $renderer->render(new DisplayList([$text, self::rectangle(0, 0, 64, 16, 'rgba(255, 0, 0, 0)')]), 8, 2));
        foreach ([0, 16, MediaContext::TRUE_COLORS] as $colors) {
            $media = new MediaContext(ColorScheme::Dark, Density::Regular, false, true, false, null, false, $colors);
            $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), $media);
            $this->assertSame($renderer->render(new DisplayList([$text, self::rectangle(0, 0, 64, 16, 'rgba(255, 0, 0, 0.5)')]), 8, 2), $renderer->render(new DisplayList([$text, self::rectangle(0, 0, 64, 16, 'rgba(0, 255, 0, 0.5)')]), 8, 2));
        }
    }

    private static function rectangle(int $x, int $y, int $width, int $height, string $color): array
    {
        return ['type' => 'rectangle', 'x' => $x, 'y' => $y, 'width' => $width, 'height' => $height, 'color' => $color];
    }
}
