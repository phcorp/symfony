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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\Figlet\FigletRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedInitialLetterTest extends TestCase
{
    #[DataProvider('fontProfiles')]
    public function testTerminalFontsAreMeasuredBeforeCssExclusion(Density $density, int $cellWidth, int $cellHeight, string $value, string $family)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>p{margin:0}p::first-letter{initial-letter:'.$value.'}</style><p>Ruby letters begin this paragraph beside its initial.</p>');
        $view->getRoot()->setMediaContext(new MediaContext(30, 12)->withDensity($density)->withCellSize(new CellSize($cellWidth, $cellHeight)));
        $source = $view->getDocument()->saveHtml();
        $lines = $view->getRoot()->render(new RenderContext(30, 12));
        $result = $view->getSession()->render();
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        self::assertSame('R', $text[0]['text']);
        self::assertSame($family, $text[0]['font-family']);
        self::assertSame('monospace', $text[1]['font-family']);
        $screen = array_map(AnsiUtils::stripAnsiCodes(...), $lines);
        if ('monospace' === $family) {
            self::assertStringStartsWith('R', $screen[0]);
        } else {
            $measurer = $view->getSession()->getContext()->textMeasurer;
            self::assertInstanceOf(TerminalTextMeasurer::class, $measurer);
            $font = $measurer->getFigletFont($family);
            $glyph = new FigletRenderer($font)->render('R');
            $left = (int) floor($text[0]['x'] / $cellWidth);
            $top = (int) floor($text[0]['baseline'] / $cellHeight) - $font->getBaseline();
            foreach ($glyph as $row => $line) {
                for ($column = 0; $column < \strlen($line); ++$column) {
                    if (' ' !== $line[$column]) {
                        self::assertGreaterThanOrEqual(0, $top + $row);
                        self::assertGreaterThanOrEqual(0, $left + $column);
                        self::assertSame($line[$column], $screen[$top + $row][$left + $column]);
                    }
                }
            }
        }
        foreach ($text as $operation) {
            self::assertStringNotContainsString("\x1b", $operation['text']);
        }
        self::assertNotEmpty(array_filter(array_map(AnsiUtils::stripAnsiCodes(...), $lines), static fn (string $line): bool => '' !== trim($line)));
        self::assertSame($source, $view->getDocument()->saveHtml());
    }

    #[DataProvider('densities')]
    public function testRubyAnnotationsAndInitialShareTheDocumentPipeline(Density $density)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>p { margin: 0 } p::first-letter { initial-letter: 4 }</style><p>Ruby: <ruby>東<rt>tō</rt></ruby> beside <ruby>京<rt>kyō</rt></ruby> a drop cap.</p>');
        $view->getRoot()->setMediaContext(new MediaContext(24, 10)->withDensity($density));
        $source = $view->getDocument()->saveHtml();
        $lines = array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $view->getRoot()->render(new RenderContext(24, 10)));
        $text = array_values(array_filter($view->getSession()->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        self::assertSame('small', $text[0]['font-family']);
        self::assertSame(['           tō        kyō', ' ___  uby: 東 beside 京', '| _ \\ a drop cap.', '|   /', '|_|_\\'], $lines);
        self::assertStringContainsString('tō', implode('\n', $lines));
        self::assertStringContainsString('kyō', implode('\n', $lines));
        self::assertStringContainsString('東', implode('\n', $lines));
        self::assertStringContainsString('京', implode('\n', $lines));
        self::assertSame($source, $view->getDocument()->saveHtml());
    }

    #[DataProvider('densities')]
    public function testUnsupportedOpeningQuoteSurvivesTheFittedFont(Density $density)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>p{margin:0}p::first-letter{initial-letter:4}</style><p>“Ruby letters begin this paragraph.</p>');
        $view->getRoot()->setMediaContext(new MediaContext(24, 8)->withDensity($density));
        $source = $view->getDocument()->saveHtml();
        $lines = $view->getRoot()->render(new RenderContext(24, 8));
        $text = array_values(array_filter($view->getSession()->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        self::assertSame('“R', $text[0]['text']);
        self::assertSame(56.0, $text[0]['width']);
        self::assertStringStartsWith('“', AnsiUtils::stripAnsiCodes($lines[0]));
        self::assertSame(64.0, $text[1]['x']);
        self::assertSame($source, $view->getDocument()->saveHtml());
    }

    #[DataProvider('hitProfiles')]
    public function testShortParagraphKeepsItsOverflowingInitialInANativeApplication(Density $density, int $width, int $height)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>p{margin:0}p::first-letter{initial-letter:4}</style><p>R</p>');
        $terminal = new VirtualTerminal(30, 8);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $tui->start();
        try {
            $view->getRoot()->setMediaContext(new MediaContext(30, 8)->withDensity($density)->withCellSize(new CellSize($width, $height)));
            $tui->processRender();
            $result = $view->getSession()->render();
            self::assertSame((float) $height, $result->getLayout()->bounds->height);
            self::assertGreaterThanOrEqual(4, $tui->getRenderer()->getWidgetRect($view->getRoot())->rows);
            self::assertStringContainsString('|_|_\\', AnsiUtils::stripAnsiCodes($terminal->consumeOutput()));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('hitProfiles')]
    public function testCellHitsFollowThePaintedGlyphRowWithExtraLineHeight(Density $density, int $width, int $height)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<style>p{margin:0;line-height:3}</style><p><a id="link" href="#target">Go</a></p>');
        $view->getRoot()->setMediaContext(new MediaContext(20, 6)->withDensity($density)->withCellSize(new CellSize($width, $height)));
        $lines = $view->getRoot()->render(new RenderContext(20, 6));
        self::assertStringStartsWith('Go', AnsiUtils::stripAnsiCodes($lines[0]));
        $result = $view->getSession()->render();
        $link = $view->getById('link');
        self::assertSame($link, $result->hitTest($width / 2, $height / 2));
        self::assertNotSame($link, $result->hitTest($width / 2, $height * 1.5));
    }

    public static function hitProfiles(): iterable
    {
        foreach (self::densities() as $label => [$density]) {
            foreach ([[8, 16], [16, 32]] as [$width, $height]) {
                yield $label.' '.$width.'x'.$height => [$density, $width, $height];
            }
        }
    }

    #[DataProvider('invalidCapHeights')]
    public function testFittingRejectsANonfiniteOrNegativeRequestedHeight(float $height)
    {
        $this->expectException(\InvalidArgumentException::class);
        new TerminalTextMeasurer()->fitInitialLetter(new FontStyle(), $height);
    }

    public static function invalidCapHeights(): iterable
    {
        yield [-1.0];
        yield [\INF];
        yield [-\INF];
        yield [\NAN];
    }

    public static function fontProfiles(): iterable
    {
        foreach (self::densities() as $label => [$density]) {
            foreach ([[8, 16], [16, 32]] as [$width, $height]) {
                foreach (['1' => 'monospace', '2' => 'monospace', '3' => 'mini', '4' => 'small', '5' => 'standard', '6' => 'big', '8' => 'big', '1.5' => 'monospace', '2 1' => 'monospace', '5 raise' => 'standard', '3 5' => 'mini'] as $value => $family) {
                    yield $label.' '.$width.'x'.$height.' '.$value => [$density, $width, $height, (string) $value, $family];
                }
            }
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
