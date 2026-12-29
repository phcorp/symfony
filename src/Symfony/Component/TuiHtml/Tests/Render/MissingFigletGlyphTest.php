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
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class MissingFigletGlyphTest extends TestCase
{
    #[DataProvider('graphemes')]
    public function testMissingGraphemesKeepTheirCellsAndCaretBoundaries(string $text, float $width, array $carets, array $ink, int $scale)
    {
        $metrics = new TerminalTextMeasurer(8 * $scale, 16 * $scale)->measure($text, new FontStyle('small', 16, 80));
        $this->assertSame($width * $scale, $metrics->width);
        $this->assertSame(\array_map(static fn (float $position): float => $position * $scale, $carets), $metrics->caretPositions);
        $this->assertSame(64.0 * $scale, $metrics->capHeight);
        $this->assertNotNull($metrics->inkBounds);
        $this->assertSame(\array_map(static fn (float $position): float => $position * $scale, $ink), [$metrics->inkBounds->x, $metrics->inkBounds->y, $metrics->inkBounds->width, $metrics->inkBounds->height]);
    }

    #[DataProvider('terminalProfiles')]
    public function testCombiningAccentSurvivesMeasurementAndPainting(Density $density, int $scale)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build("<span style=\"font-family:small;letter-spacing:8px;word-spacing:16px;white-space:pre\">H\u{0301} i</span>");
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $source = $view->getDocument()->saveHtml();
        $lines = $view->getRoot()->render(new RenderContext(30, 8));
        $this->assertStringContainsString("H\u{0301}", implode("\n", \array_map(AnsiUtils::stripAnsiCodes(...), $lines)));
        $text = array_values(array_filter($view->getSession()->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame("H\u{0301} i", implode('', array_column($text, 'text')));
        $this->assertSame(88.0 * $scale, $text[0]['width']);
        $this->assertSame($source, $view->getDocument()->saveHtml());
    }

    public static function terminalProfiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }

    public static function graphemes(): iterable
    {
        foreach ([1, 2] as $scale) {
            yield 'quote '.$scale => ['“R', 56.0, [0.0, 8.0, 56.0], [0.0, -64.0, 56.0, 64.0], $scale];
            yield 'combining '.$scale => ["A\u{0301}", 8.0, [0.0, 8.0], [0.0, -16.0, 8.0, 16.0], $scale];
            yield 'wide '.$scale => ['東', 16.0, [0.0, 16.0], [0.0, -16.0, 16.0, 16.0], $scale];
        }
    }
}
