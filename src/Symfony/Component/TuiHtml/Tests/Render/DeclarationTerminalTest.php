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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class DeclarationTerminalTest extends TestCase
{
    #[DataProvider('provideTranslucentColors')]
    public function testTranslucentColorsAreBlendedOverTheActualBackdrop(string $html, ?MediaContext $media, string $expected)
    {
        $cell = self::terminalPaintCells($html, $media)[0][0];
        $this->assertSame('X', $cell['char']);
        $this->assertStringContainsString($expected, $cell['style']);
    }

    public static function provideTranslucentColors(): iterable
    {
        yield 'dark backdrop' => ['<p style="color:rgba(255, 0, 0, .5)">X</p>', null, '38;2;128;0;0'];
        yield 'light backdrop' => ['<p style="color:rgb(255 0 0 / 50%)">X</p>', new MediaContext(ColorScheme::Light), '38;2;255;128;128'];
        yield 'own blue backdrop' => ['<p style="color:#ff000080;background-color:#0000ff">X</p>', null, '38;2;128;0;128'];
        yield 'parent blue backdrop' => ['<div style="background:#0000ff"><p style="background:#ff00ff40">X</p></div>', null, '48;2;64;0;255'];
        yield 'opaque rgba shorthand' => ['<p style="color:#f00f">X</p>', null, '38;2;255;0;0'];
    }

    public function testFullyTransparentBackgroundDoesNotWriteAColor()
    {
        $cell = self::terminalPaintCells('<p style="background:hsla(0, 100%, 50%, 0)">X</p>')[0][0];
        $this->assertStringNotContainsString('48;', $cell['style']);
        $this->assertSame(0.25, \Symfony\Component\HtmlRenderer\Css\ColorValue::parse('rgba(0,0,0,25%)')[1]);
        $this->assertSame(1.0, \Symfony\Component\HtmlRenderer\Css\ColorValue::parse('red')[1]);
    }

    public function testForcedColorsPreserveTextAndBorderGeometryWithoutAuthoredColors()
    {
        $source = '<p style="color:red;background-color:blue;font-weight:bold;border:1px solid red;border-left-color:blue">X</p>';
        $normal = self::terminalPaintCells($source);
        $forced = self::terminalPaintCells($source, (new MediaContext())->withForcedColors(true));
        $this->assertSame(\array_map(static fn (array $row): array => array_column($row, 'char'), $normal), \array_map(static fn (array $row): array => array_column($row, 'char'), $forced));
        $this->assertSame('X', $forced[1][1]['char']);
        $this->assertMatchesRegularExpression('/^\x1b\[1[;m]/', $forced[1][1]['style']);
        $this->assertStringNotContainsString('38;2;255;0;0', $forced[1][1]['style']);
        $this->assertStringNotContainsString('48;2;0;0;255', $forced[1][1]['style']);
    }

    public function testDecorationStyleAndColorReachTheTerminal()
    {
        $cell = self::terminalPaintCells('<p style="text-decoration-line:underline;text-decoration-style:dotted;text-decoration-color:#ff8800">X</p>')[0][0];
        $this->assertStringContainsString('4:4', $cell['style']);
        $this->assertStringContainsString('58:2::255:136:0', $cell['style']);
        $cell = self::terminalPaintCells('<p style="text-decoration:overline">X</p>')[0][0];
        $this->assertStringContainsString('53', $cell['style']);
    }

    public function testWavyUnderlinePreservesTheActualColorAndStyle()
    {
        $cell = self::terminalPaintCells('<p style="text-decoration:underline wavy red">X</p>')[0][0];
        $this->assertSame('X', $cell['char']);
        $this->assertStringContainsString('4:3', $cell['style']);
        $this->assertStringContainsString('58:2::255:0:0', $cell['style']);
    }

    public function testAnInvalidDecorationShorthandDoesNotEnableUnderline()
    {
        $cell = self::terminalPaintCells('<p style="text-decoration:underline sparkly">X</p>')[0][0];
        $this->assertSame('X', $cell['char']);
        $this->assertDoesNotMatchRegularExpression('/^\x1b\[4[:;m]/', $cell['style']);
    }

    #[DataProvider('provideOriginalTransparentBorders')]
    public function testOriginalTransparentBordersRetainTextWithoutVisibleBorderInk(string $css, bool $visible)
    {
        $rows = self::terminalPaintCells('<div style="'.$css.'">X</div>');
        $characters = '';
        foreach ($rows as $row) {
            foreach ($row as $cell) {
                $characters .= $cell['char'];
            }
        }
        $this->assertStringContainsString('X', $characters);
        if ($visible) {
            $this->assertStringContainsString('┌', $characters);
        } else {
            $this->assertDoesNotMatchRegularExpression('/[┌┐└┘─│]/u', $characters);
        }
    }

    public static function provideOriginalTransparentBorders(): iterable
    {
        yield 'transparent' => ['border:1px solid transparent', false];
        yield 'zero alpha function' => ['border:1px solid;border-color:rgb(0 0 0 / 0)', false];
        yield 'later red' => ['border:1px solid transparent;border-color:red', true];
        yield 'inline zero alpha hex' => ['border:1px solid #fff0;display:inline-block', false];
        yield 'absolute inline zero alpha' => ['border:1px solid transparent;display:inline-block;position:absolute', false];
    }

    #[DataProvider('provideTransparentBorderProfiles')]
    public function testTransparentInlineBordersKeepCssRoomAndForcedColorInk(Density $density, bool $forced, string $color)
    {
        $html = '<div><span style="display:inline-block;border:1px solid '.$color.'">X</span>Y</div><div>Z</div>';
        $view = (new HtmlBuilder())->build($html);
        $subject = $view->querySelector('span');
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density, false, $forced));
        $lines = \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $view->getRoot()->render(new RenderContext(30, 4)));
        $this->assertSame($forced || 'red' === $color ? ['┌─┐', '│X│Y', '└─┘', 'Z'] : ['', ' X Y', '', 'Z'], $lines);
        $this->assertSame(48.0, $view->getSession()->render()->getBounds($subject)[0]->height);
        $this->assertSame($subject, $view->querySelector('span'));
    }

    public static function provideTransparentBorderProfiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([false, true] as $forced) {
                foreach (['#fff0', 'red'] as $color) {
                    yield $density->value.' '.($forced ? 'forced' : 'ordinary').' '.$color => [$density, $forced, $color];
                }
            }
        }
    }

    #[DataProvider('provideOriginalInlineBorderRoom')]
    public function testOriginalInlineBorderRoomUsesCurrentCssBoxGeometry(Density $density, string $css, float $left)
    {
        $view = (new HtmlBuilder())->build('<span id="subject" style="'.$css.'">X</span>');
        $subject = $view->querySelector('#subject');
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density));
        $view->getRoot()->render(new RenderContext(30, 4));
        $result = $view->getSession()->render();
        $bounds = $result->getBounds($subject)[0];
        $text = $result->getBounds($subject->firstChild)[0];
        $this->assertSame(48.0, $bounds->height);
        $this->assertSame(16.0, $text->y - $bounds->y);
        $this->assertSame($left, $text->x - $bounds->x);
    }

    public static function provideOriginalInlineBorderRoom(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            yield $density->value.' transparent inline' => [$density, 'border:1px solid #fff0;display:inline-block', 8.0];
            yield $density->value.' one transparent side' => [$density, 'border-bottom:1px solid transparent;border-top:1px solid;display:inline-block', 0.0];
            yield $density->value.' absolute inline' => [$density, 'border:1px solid transparent;display:inline-block;position:absolute', 8.0];
        }
    }

    public function testOriginalThickOutlineKeywordRetainsItsTerminalStrokeWeight()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach (['thick' => '━━━━━━━━━━', '5px' => '──────────'] as $width => $stroke) {
                $view = (new HtmlBuilder())->build('<div style="outline-style:solid;outline-width:'.$width.'">X</div>');
                $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density));
                $lines = $view->getRoot()->render(new RenderContext(10, 3));
                $this->assertSame($stroke, AnsiUtils::stripAnsiCodes($lines[1]));
            }
        }
    }

    public function testAutoOutlineIsAPlainOutlineWhoseOffsetOfAPixelTakesNoCell()
    {
        // Browsers draw an auto outline as a ring across the edge, a pixel in; cells draw it as any outline, around the
        // box, where an offset of a pixel, as a positive one less than three quarters of a cell, moves it by no cell
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $render = static function (string $outline) use ($density): array {
                $view = (new HtmlBuilder())->build('<p>x</p><div style="width:4ch;margin:1em 2ch;border:1px solid;'.$outline.'">X</div>');
                $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density));

                return \array_map(AnsiUtils::stripAnsiCodes(...), $view->getRoot()->render(new RenderContext(12, 8)));
            };
            $ring = $render('outline:auto');
            $this->assertSame($ring, $render('outline:auto;outline-offset:1px'), $density->value);
            $this->assertSame($ring, $render('outline:2px solid;outline-offset:1px'), $density->value);
            $this->assertNotSame($ring, $render('outline:auto;outline-offset:1ch'), $density->value);
        }
    }

    public function testOriginalOpacityValuesKeepTheActualTerminalDimCue()
    {
        foreach (['0.5' => true, '50%' => true, '1' => false, 'half' => false] as $opacity => $dim) {
            $cell = self::terminalPaintCells('<p style="opacity:'.$opacity.'">X</p>')[0][0];
            $this->assertSame('X', $cell['char']);
            $this->assertSame($dim, 1 === preg_match('/^\x1b\[2[;m]/', $cell['style']));
        }
    }

    public function testOriginalInvertFiltersKeepTheTerminalReverseVideoApproximation()
    {
        foreach (['invert(1)' => true, 'invert()' => true, 'none' => false, 'blur(2px)' => false] as $filter => $invert) {
            $cell = self::terminalPaintCells('<p style="color:red;background-color:blue;filter:'.$filter.'">X</p>')[0][0];
            $this->assertSame($invert, 1 === preg_match('/^\x1b\[7[;m]/', $cell['style']));
            $this->assertStringContainsString('38;2;255;0;0', $cell['style']);
            $this->assertStringContainsString('48;2;0;0;255', $cell['style']);
        }
    }

    #[DataProvider('provideOriginalForcedColorInputs')]
    public function testOriginalForcedColorInputsPreserveRoomAndNonColorCues(Density $density, string $css, int $x, int $y, bool $bold)
    {
        $frames = [];
        foreach ([false, true] as $forced) {
            $view = (new HtmlBuilder())->build('<div id="subject" style="'.$css.'">X</div>');
            $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density, false, $forced));
            $screen = new ScreenBuffer(80, 4);
            $screen->write(implode("\r\n", $view->getRoot()->render(new RenderContext(80, 4))));
            $frames[] = $screen->getCells();
            $this->assertSame($css, $view->querySelector('#subject')->getAttribute('style'));
        }
        $this->assertSame(\array_map(static fn (array $row): array => array_column($row, 'char'), $frames[0]), \array_map(static fn (array $row): array => array_column($row, 'char'), $frames[1]));
        $this->assertSame('X', $frames[1][$y][$x]['char']);
        $this->assertSame($bold, 1 === preg_match('/^\x1b\[1[;m]/', $frames[1][$y][$x]['style']));
        $styles = implode('', \array_map(static fn (array $row): string => implode('', array_column($row, 'style')), $frames[1]));
        $this->assertStringNotContainsString('38;2;', $styles);
        $this->assertStringNotContainsString('48;2;', $styles);
    }

    public static function provideOriginalForcedColorInputs(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            yield $density->value.' border colors' => [$density, 'border:1px solid red;border-left:1px solid blue', 1, 1, false];
            yield $density->value.' text background bold' => [$density, 'color:red;background-color:blue;font-weight:bold', 0, 0, true];
            yield $density->value.' background shorthand' => [$density, 'background:blue', 0, 0, false];
        }
    }

    #[RequiresPhpExtension('gd')]
    public function testOriginalForcedColorsSuppressBackgroundImagePixels()
    {
        $data = file_get_contents(__DIR__.'/../Fixtures/Compat/quadrants.png');
        $html = '<div style="width:16px;height:16px;background-image:url(data:image/png;base64,'.base64_encode($data).')"></div>';
        $normal = self::terminalPaintCells($html);
        $forced = self::terminalPaintCells($html, (new MediaContext())->withForcedColors(true));
        $styles = static fn (array $rows): string => implode('', \array_map(static fn (array $row): string => implode('', array_column($row, 'style')), $rows));
        $this->assertStringContainsString(';2;', $styles($normal));
        $this->assertStringNotContainsString(';2;', $styles($forced));
    }

    public function testNumericPaletteColorsRequireAnExplicitCallerAlias()
    {
        foreach ([[], [1 => 'red']] as $colors) {
            $result = (new HtmlRenderer())->render('<div style="width:8px;height:16px;background:1"></div>', new RenderingContext(80, 48, null, null, null, null, [], '', $colors));
            $screen = new ScreenBuffer(10, 3);
            $screen->write(implode("\r\n", (new DisplayListRenderer())->render($result->getDisplayList(), 10, 3)));
            $style = $screen->getCells()[0][0]['style'];
            if ($colors) {
                $this->assertSame('#ff0000', $result->getDisplayList()->getOperations()[0]['color']);
                $this->assertStringContainsString('48;2;255;0;0', $style);
            } else {
                $this->assertStringNotContainsString('48;', $style);
            }
        }
    }

    public function testStandardBorderRadiusKeepsRoundedTerminalCornersInBothDensities()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([['border:1px solid red', ['┌', '┐', '└', '┘']], ['border:double', ['╔', '╗', '╚', '╝']], ['border:double;border-radius:4px', ['╔', '╗', '╚', '╝']], ['border:1px solid;border-radius:4px', ['╭', '╮', '╰', '╯']]] as [$css, $corners]) {
                $view = (new HtmlBuilder())->build('<div style="box-sizing:border-box;width:4ch;height:3lh;'.$css.'"></div>');
                $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density));
                $screen = new ScreenBuffer(10, 4);
                $screen->write(implode("\r\n", $view->getRoot()->render(new RenderContext(10, 4))));
                $cells = $screen->getCells();
                $this->assertSame($corners, [$cells[0][0]['char'], $cells[0][3]['char'], $cells[2][0]['char'], $cells[2][3]['char']], $density->value.' '.$css);
            }
        }
    }

    public function testOriginalCombinedUnderlineAndOverlineReachPhysicalCells()
    {
        $cell = self::terminalPaintCells('<p style="text-decoration-line:underline overline">X</p>')[0][0];
        $this->assertSame('X', $cell['char']);
        $this->assertStringContainsString('53', $cell['style']);
        $this->assertMatchesRegularExpression('/(?:\[|;)4(?:;|m)/', $cell['style']);
    }

    #[DataProvider('provideCoupledMargins')]
    public function testTheMarginBoxOfAWidthIsRoundedAsAWhole(string $css, int $x, int $next, int $width, int $right)
    {
        $view = (new HtmlBuilder())->build('<div style="display:flex"><div id="subject" style="'.$css.'">X</div><span>Y</span></div>');
        $lines = $view->getRoot()->render(new RenderContext(30, 4));
        $plain = AnsiUtils::stripAnsiCodes($lines[0]);
        $this->assertSame($x, strpos($plain, 'X'));
        $this->assertSame($next, strpos($plain, 'Y'));
        $bounds = $view->getSession()->render()->getBounds($view->querySelector('#subject'))[0];
        $this->assertSame($width * 8.0, $bounds->width);
        $this->assertSame($right, $next - $x - $width);
    }

    public static function provideCoupledMargins(): iterable
    {
        yield 'breadcrumb' => ['width:1.25rem;margin-inline:.25rem', 1, 4, 3, 0];
        yield 'vote arrow' => ['width:10px;margin:3px 2px 6px', 1, 2, 1, 0];
        yield 'thumbnail' => ['width:107px;margin:1px', 1, 14, 13, 0];
        yield 'whole columns' => ['width:2ch;margin:0 1ch;margin-left:2ch', 2, 5, 2, 1];
        yield 'max width before rounding' => ['width:100px;max-width:10px;margin-inline:6px', 1, 3, 1, 1];
        yield 'min width before rounding' => ['width:2px;min-width:10px;margin-inline:6px', 1, 3, 1, 1];
        yield 'without a width' => ['margin:0 1px', 1, 3, 1, 1];
        yield 'percentage width' => ['width:50%;margin-left:1px', 1, 16, 15, 0];
    }

    #[DataProvider('providePaddingCells')]
    public function testOriginalPaddingCellsThroughCoreAndTerminalMetrics(string $css, array $expected)
    {
        $metrics = new TerminalTextMeasurer();
        $context = new RenderingContext(640, 320, $metrics, null, new TerminalLayoutMetrics($metrics), new \Symfony\Component\HtmlRenderer\Font\FontStyle('monospace', 16, 16), [], '', [], null, null, null, true);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#h{width:40ch}#p{width:10ch}#c{width:0;height:0}</style><div id="h"><div id="p" style="'.$css.'"><div id="c"></div></div></div>');
        $result = (new HtmlRenderer())->render($document, $context);
        $parent = $result->getBounds($document->getElementById('p'))[0];
        $child = $result->getBounds($document->getElementById('c'))[0];
        [$top, $right, $bottom, $left] = $expected;
        $this->assertSame($left * 8.0, $child->x);
        $this->assertSame($top * 16.0, $child->y);
        $this->assertSame((10 + $left + $right) * 8.0, $parent->width);
        $this->assertSame(($top + $bottom) * 16.0, $parent->height);
    }

    public static function providePaddingCells(): iterable
    {
        yield 'testPadding one' => ['padding:1', [1, 1, 1, 1]];
        yield 'testPadding two' => ['padding:1 2', [1, 2, 1, 2]];
        yield 'testPadding three' => ['padding:1 2 3', [1, 2, 3, 2]];
        yield 'testPadding four' => ['padding:1 2 3 4', [1, 2, 3, 4]];
        yield 'testPadding px axes' => ['padding:16px 16px', [1, 2, 1, 2]];
        yield 'testPadding negative invalid' => ['padding:-1', [0, 0, 0, 0]];
        yield 'testPadding half rem' => ['padding:.5rem 1rem', [0, 2, 0, 2]];
        yield 'testPadding fractional rem' => ['padding:.75rem', [1, 2, 1, 2]];
        yield 'testPadding mixed rem' => ['padding:2rem 0 1.5rem', [2, 0, 1, 0]];
        yield 'testPadding five invalid' => ['padding:1 2 3 4 5', [0, 0, 0, 0]];
        yield 'testPaddingSides physical' => ['padding-top:1;padding-right:2;padding-bottom:3;padding-left:4', [1, 2, 3, 4]];
        yield 'testPaddingSides inline one' => ['padding-inline:2', [0, 2, 0, 2]];
        yield 'testPaddingSides inline two' => ['padding-inline:2 3', [0, 3, 0, 2]];
        yield 'testPaddingSides block' => ['padding-block:1', [1, 0, 1, 0]];
        yield 'testPaddingSides order' => ['padding:5 0;padding-inline:1', [5, 1, 5, 1]];
        yield 'testPaddingSides invalid auto' => ['padding-top:auto', [0, 0, 0, 0]];
    }

    #[DataProvider('provideTerminalBoxSizing')]
    public function testTerminalBoxSizingRetainsTheOriginalOuterAndContentSizes(string $css, float $columns, float $rows)
    {
        $view = (new HtmlBuilder())->build('<div id="p" style="'.$css.'"></div>');
        $view->getRoot()->render(new RenderContext(80, 20));
        $result = $view->getSession()->render();
        $bounds = $result->getBounds($view->querySelector('#p'))[0];
        $this->assertSame($columns * 8.0, $bounds->width);
        $this->assertSame($rows * 16.0, $bounds->height);
    }

    public static function provideTerminalBoxSizing(): iterable
    {
        yield 'testBoxSizing terminal minimum' => ['width:0;min-width:10;height:5;padding:1 2;border:1px solid', 10.0, 5.0];
        yield 'testBoxSizing content minimum' => ['box-sizing:content-box;width:0;min-width:10;height:5;padding:1 2;border:1px solid', 16.0, 9.0];
        yield 'testBoxSizing terminal default' => ['width:20;min-width:10;height:5;padding:1 2;border:1px solid', 20.0, 5.0];
        yield 'testBoxSizing explicit content' => ['box-sizing:content-box;width:20;min-width:10;height:5;padding:1 2;border:1px solid', 26.0, 9.0];
        yield 'testBoxSizing no negative content' => ['height:2;border:1px solid;padding:1', 80.0, 4.0];
        yield 'testBoxSizing percentage content' => ['box-sizing:content-box;width:50%;border:1px solid', 42.0, 2.0];
    }

    #[DataProvider('provideOriginalHeightConstraints')]
    public function testOriginalHeightBoundsConstrainActualShortAndTallContent(string $css, float $shortRows, float $tallRows)
    {
        foreach ([1 => $shortRows, 10 => $tallRows] as $lines => $rows) {
            $view = (new HtmlBuilder())->build('<div id="subject" style="'.$css.'">'.implode('<br>', array_fill(0, $lines, 'X')).'</div>');
            $view->getRoot()->render(new RenderContext(80, 24));
            $bounds = $view->getSession()->render()->getBounds($view->querySelector('#subject'))[0];
            $this->assertSame($rows * 16.0, $bounds->height);
        }
    }

    public static function provideOriginalHeightConstraints(): iterable
    {
        yield 'fixed two' => ['height:2', 2.0, 2.0];
        yield 'independent minimum and maximum' => ['min-height:1;max-height:32px', 1.0, 2.0];
        yield 'fixed three with no maximum' => ['height:3;max-height:none', 3.0, 3.0];
        yield 'fixed two within bounds' => ['height:2;min-height:1;max-height:3', 2.0, 2.0];
    }

    #[DataProvider('provideOriginalGridTrackAllocations')]
    public function testOriginalGridTrackAllocationsRetainExactTerminalCells(string $tracks, int $room, int $gap, array $widths)
    {
        $children = '';
        foreach ($widths as $index => $width) {
            $children .= '<i id="cell'.$index.'">X</i>';
        }
        $view = (new HtmlBuilder())->build('<div style="display:grid;width:'.$room.'ch;column-gap:'.$gap.'ch;grid-template-columns:'.$tracks.'">'.$children.'</div>');
        $view->getRoot()->render(new RenderContext(80, 4));
        $result = $view->getSession()->render();
        $column = 0;
        foreach ($widths as $index => $width) {
            $bounds = $result->getBounds($view->querySelector('#cell'.$index))[0];
            $this->assertSame($column * 8.0, $bounds->x);
            $this->assertSame($width * 8.0, $bounds->width);
            $column += $width + $gap;
        }
    }

    public static function provideOriginalGridTrackAllocations(): iterable
    {
        yield 'narrow repeat' => ['repeat(auto-fill, minmax(min(12ch, 100%), 1fr))', 10, 1, [10]];
        yield 'wide repeat' => ['repeat(auto-fill, minmax(min(12ch, 100%), 1fr))', 40, 1, [13, 13, 12]];
        yield 'math tracks' => ['calc(50% - 1ch) min(10ch, 30%) 1fr', 40, 0, [19, 10, 11]];
        yield 'minimum exceeds maximum' => ['minmax(20%, 5ch) 1fr', 40, 0, [8, 32]];
    }

    #[DataProvider('provideOriginalFontScales')]
    public function testOriginalFontScalesReachOwnedMeasurementAndTerminalPayloads(Density $density, string $size, int $scale)
    {
        $view = (new HtmlBuilder())->build('<div id="subject" style="font-size:'.$size.'">X</div>');
        $subject = $view->querySelector('#subject');
        $media = new MediaContext(ColorScheme::Light, $density);
        $view->getRoot()->setMediaContext($media->withTextSizing(true)->withDensity($density));
        $lines = $view->getRoot()->render(new RenderContext(80, 24));
        $result = $view->getSession()->render();
        $this->assertSame($scale * 8.0, $result->getBounds($subject->firstChild)[0]->width);
        $scales = [];
        foreach ($lines as $line) {
            foreach (\Symfony\Component\TuiHtml\Internal\TextMarkers::scaledPayloads($line) as [, $payload, $actualScale]) {
                $this->assertStringContainsString('X', $payload);
                $scales[] = $actualScale;
            }
        }
        $this->assertSame(1 === $scale ? [] : [$scale], array_values(array_unique($scales)));
        $this->assertSame('font-size:'.$size, $subject->getAttribute('style'));
    }

    public static function provideOriginalFontScales(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach (['2em' => 2, '32px' => 2, '48px' => 3, '200%' => 2, '10rem' => 4, 'xx-large' => 2, '1em' => 1, 'medium' => 1, 'smaller' => 1, 'clamp(1rem, 2vw, 3rem)' => 1, '12' => 1] as $size => $scale) {
                yield $density->value.' '.$size => [$density, (string) $size, $scale];
            }
        }
    }

    #[DataProvider('provideOriginalGapAxes')]
    public function testOriginalGapInputsUseCssFormattingAndDeviceAxes(Density $density, string $css, float $column, float $row, string $target)
    {
        $view = (new HtmlBuilder())->build('<div id="parent" style="width:40ch;'.$css.'"><div style="width:1ch;height:1lh">X</div><div id="b" style="width:1ch;height:1lh">Y</div></div>');
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density));
        $view->getRoot()->render(new RenderContext(80, 24));
        $bounds = $view->getSession()->render()->getBounds($view->querySelector('#'.$target))[0];
        $this->assertSame($column * 8.0, $bounds->x);
        $this->assertSame($row * 16.0, $bounds->y);
    }

    public static function provideOriginalGapAxes(): iterable
    {
        $cases = [
            'block numeric' => ['gap:2', 0.0, 1.0, 'b'],
            'block pixels' => ['gap:16px', 0.0, 1.0, 'b'],
            'row pixels' => ['display:flex;gap:16px', 3.0, 0.0, 'b'],
            'block fractional rem' => ['gap:.25rem', 0.0, 1.0, 'b'],
            'row fractional rem' => ['display:flex;gap:.25rem', 2.0, 0.0, 'b'],
            'half rem insets' => ['position:absolute;top:.5rem;left:.5rem', 1.0, 1.0, 'parent'],
            'row gap pair' => ['display:flex;gap:1 3', 4.0, 0.0, 'b'],
            'block gap pair' => ['gap:1 3', 0.0, 1.0, 'b'],
            'later column gap' => ['display:flex;gap:1;column-gap:4', 5.0, 0.0, 'b'],
            'block longhands' => ['row-gap:5;column-gap:4', 0.0, 1.0, 'b'],
            'normal' => ['gap:normal', 0.0, 1.0, 'b'],
            'invalid' => ['gap:wide', 0.0, 1.0, 'b'],
            'explicit column numeric' => ['display:flex;flex-direction:column;gap:2', 0.0, 3.0, 'b'],
            'explicit column pixels' => ['display:flex;flex-direction:column;gap:16px', 0.0, 2.0, 'b'],
            'explicit column longhands' => ['display:flex;flex-direction:column;row-gap:5;column-gap:4', 0.0, 6.0, 'b'],
        ];
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ($cases as $name => $arguments) {
                yield $density->value.' '.$name => [$density, ...$arguments];
            }
        }
    }

    public function testOriginalMixedPercentagePaddingUsesThePhysicalDeviceAxes()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([[10, 0, 2, 2], [60, 3, 3, 5]] as [$columns, $row, $column, $after]) {
                $view = (new HtmlBuilder())->build('<div style="width:'.$columns.'ch"><div style="box-sizing:border-box;width:100%;padding:max(1ch, 10%) clamp(2ch, 20%, 6ch) calc(min(30%, 3ch)) min(max(5%, 2ch), 50%)">X</div><div>Y</div></div>');
                $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density));
                $lines = \array_map(AnsiUtils::stripAnsiCodes(...), $view->getRoot()->render(new RenderContext(80, 20)));
                $this->assertSame($column, strpos($lines[$row], 'X'));
                $this->assertSame(0, strpos($lines[$after], 'Y'));
                $context = $view->getSession()->getContext();
                $this->assertSame([640.0, 320.0, 8.0, 16.0], [$context->width, $context->height, $context->textMeasurer->cellWidth, $context->textMeasurer->cellHeight]);
            }
        }
    }

    public function testOriginalPercentageMarginsUseThePhysicalDeviceAxes()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([['calc(10% + 1ch)', 5], ['10%', 4]] as [$left, $column]) {
                $view = (new HtmlBuilder())->build('<div style="width:40ch"><div style="width:10ch;height:1lh;margin:5% auto;margin-left:'.$left.'">X</div><div>Y</div></div>');
                $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density));
                $lines = \array_map(AnsiUtils::stripAnsiCodes(...), $view->getRoot()->render(new RenderContext(80, 20)));
                $this->assertSame($column, strpos($lines[1], 'X'));
                $this->assertSame(0, strpos($lines[3], 'Y'));
                $context = $view->getSession()->getContext();
                $this->assertSame([640.0, 320.0, 8.0, 16.0], [$context->width, $context->height, $context->textMeasurer->cellWidth, $context->textMeasurer->cellHeight]);
            }
        }
    }

    public function testOriginalVerticalAutoRepeatRetainsItsTerminalUnitDomain()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $children = '';
            foreach (range(0, 5) as $index) {
                $children .= '<i id="c'.$index.'" style="height:1lh"></i>';
            }
            $view = (new HtmlBuilder())->build('<div style="display:grid;writing-mode:vertical-lr;direction:rtl;grid-auto-flow:column dense;width:20;height:2lh;grid-template-rows:repeat(auto-fill, 4)">'.$children.'</div>');
            $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density));
            $view->getRoot()->render(new RenderContext(80, 20));
            $result = $view->getSession()->render();
            foreach (range(0, 5) as $index) {
                $bounds = $result->getBounds($view->querySelector('#c'.$index))[0];
                $this->assertSame([32.0 * ($index % 5), $index < 5 ? 16.0 : 0.0, 32.0, 16.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
            }
        }
    }

    public function testPercentagePaddingResetKeepsItsLengthSideAndPhysicalRows()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([['padding:1 10%', 1, 4, 3], ['padding:10%;padding-left:2', 2, 2, 5]] as [$css, $row, $column, $after]) {
                $view = (new HtmlBuilder())->build('<div style="width:40ch"><div style="box-sizing:border-box;width:100%;'.$css.'">X</div><div>Y</div></div>');
                $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density));
                $lines = \array_map(AnsiUtils::stripAnsiCodes(...), $view->getRoot()->render(new RenderContext(80, 20)));
                $this->assertSame($column, strpos($lines[$row], 'X'));
                $this->assertSame(0, strpos($lines[$after], 'Y'));
            }
        }
    }

    public function testOriginalMathInsetsUseTheRecordedTerminalContainingDimensions()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([30 => 48.0, 4 => 16.0] as $rows => $top) {
                $view = (new HtmlBuilder())->build('<div id="p" style="position:absolute;inset:max(1, 10%) 5% auto;left:calc(50% - 2ch)">X</div>');
                $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density));
                $view->getRoot()->render(new RenderContext(40, $rows));
                $bounds = $view->getSession()->render()->getBounds($view->querySelector('#p'))[0];
                $this->assertSame([144.0, $top, 160.0], [$bounds->x, $bounds->y, $bounds->width]);
            }
        }
    }

    public function testOriginalMixedMathKeepsTheTerminalUnitlessLengthDomain()
    {
        $view = (new HtmlBuilder())->build('<div id="subject" style="padding:calc(16px * 2) max(1ch, 3);max-width:min(40ch, 100)">X</div>');
        $lines = $view->getRoot()->render(new RenderContext(80, 24));
        $bounds = $view->getSession()->render()->getBounds($view->querySelector('#subject'))[0];
        $this->assertSame(320.0, $bounds->width);
        $this->assertSame(3, strpos(AnsiUtils::stripAnsiCodes($lines[2]), 'X'));
        $this->assertSame(80.0, $bounds->height);
    }

    public function testOriginalFontListsChooseTheFirstRegisteredFontBeforeAGenericFamily()
    {
        $registry = new \Symfony\Component\Tui\Widget\Figlet\FontRegistry();
        $metrics = new TerminalTextMeasurer(8, 16, false, $registry);
        $this->assertSame($registry->get('big'), $metrics->getFigletFont('"big", monospace'));
        $this->assertNull($metrics->getFigletFont('monospace'));
        $this->assertNull($metrics->getFigletFont('""'));
        $this->assertNull($metrics->getFigletFont('ui-sans-serif, system-ui, Inter'));
        $this->assertSame($registry->get('slant'), $metrics->getFigletFont('Inter, "slant", sans-serif'));
        $this->assertNull($metrics->getFigletFont('Inter'));
        $registry->register('Inter', \dirname((new \ReflectionClass(\Symfony\Component\Tui\Widget\Figlet\FontRegistry::class))->getFileName()).'/fonts/small.flf');
        $changed = $metrics->prepareFontRegistry($registry);
        $this->assertSame($registry->get('Inter'), $changed->getFigletFont('Inter, "slant", sans-serif'));
        $this->assertNull($changed->getFigletFont('ui-sans-serif, system-ui, Inter'));
    }

    #[DataProvider('provideCaretShorthands')]
    public function testCaretShorthandMatchesItsLonghandCaretAndTerminalOutput(string $shorthand, string $longhands)
    {
        $this->assertSame(self::caretRegressionRender($longhands), self::caretRegressionRender($shorthand));
    }

    public static function provideCaretShorthands(): iterable
    {
        yield 'testCaretShape red manual bar' => ['caret:red manual bar', 'caret-color:red;caret-animation:manual;caret-shape:bar'];
        yield 'testCaretShape later animation' => ['caret:manual bar;caret-animation:auto', 'caret-color:auto;caret-shape:bar;caret-animation:auto'];
        yield 'testCaretShape block' => ['caret:block', 'caret-color:auto;caret-animation:auto;caret-shape:block'];
        yield 'testCaretColor lime' => ['caret:lime manual bar', 'caret-color:lime;caret-animation:manual;caret-shape:bar'];
        yield 'testCaretColor auto reset' => ['caret-color:red;caret-animation:manual;caret-shape:block;caret:auto', 'caret-color:auto;caret-animation:auto;caret-shape:auto'];
    }

    #[DataProvider('provideOriginalCaretStyles')]
    public function testOriginalCaretStylesReachFocusedMetadataAndTerminalMarkers(Density $density, string $css, ?string $shape, bool $blink, string $color, ?string $payload)
    {
        foreach ([[], ['canvastext' => '#000000']] as $colors) {
            $expectedColor = !$colors && '#000000' === $color ? '#e5e5e5' : $color;
            $expectedPayload = !$colors && null !== $payload ? str_replace('#000000', '#e5e5e5', $payload) : $payload;
            [$carets, $lines] = self::caretRegressionRenderDocumentCaret($css, $density, $colors);
            $this->assertSame($shape, $carets[0]['shape'] ?? null);
            $this->assertSame($blink, $carets[0]['blink'] ?? true);
            $this->assertSame(\Symfony\Component\HtmlRenderer\Css\ColorValue::parse($expectedColor), \Symfony\Component\HtmlRenderer\Css\ColorValue::parse($carets[0]['color']));
            if (null === $payload) {
                $this->assertStringNotContainsString(AnsiUtils::CURSOR_MARKER_PREFIX, implode("\n", $lines));
            } else {
                $this->assertStringContainsString(AnsiUtils::CURSOR_MARKER_PREFIX.$expectedPayload."\x07", implode("\n", $lines));
            }
        }
    }

    public static function provideOriginalCaretStyles(): iterable
    {
        $styles = [
            'shape auto' => ['caret-shape:auto', null, true, '#000000', '1;#000000'],
            'shape block' => ['caret-shape:block', 'block', true, '#000000', '1;#000000'],
            'shape underscore' => ['caret-shape:underscore', 'underline', true, '#000000', '3;#000000'],
            'invalid shape' => ['caret-shape:heart', null, true, '#000000', '1;#000000'],
            'manual underscore' => [
                'caret-shape:underscore;caret-animation:manual',
                'underline',
                false,
                '#000000',
                '4;#000000',
            ],
            'manual default' => ['caret-animation:manual', null, false, '#000000', '2;#000000'],
            'red manual bar' => ['caret:red manual bar', 'bar', false, 'red', '6;#ff0000'],
            'later animation' => ['caret:manual bar;caret-animation:auto', 'bar', true, '#000000', '5;#000000'],
            'block shorthand' => ['caret:block', 'block', true, '#000000', '1;#000000'],
            'red color' => ['caret-color:red', null, true, 'red', '1;#ff0000'],
            'hex color' => ['caret-color:#102030', null, true, '#102030', '1;#102030'],
            'auto color' => ['caret-color:auto', null, true, '#000000', '1;#000000'],
            'transparent color' => ['caret-color:transparent', null, true, 'transparent', null],
            'invalid color' => ['caret-color:nope', null, true, '#000000', '1;#000000'],
            'lime manual bar' => ['caret:lime manual bar', 'bar', false, 'lime', '6;#00ff00'],
            'auto shorthand' => ['caret:auto', null, true, '#000000', '1;#000000'],
        ];
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ($styles as $name => $arguments) {
                yield $density->value.' '.$name => [$density, ...$arguments];
            }
        }
    }

    private static function terminalPaintCells(string $html, ?MediaContext $media = null): array
    {
        $metrics = new TerminalTextMeasurer();
        $context = new RenderingContext(80, 48, $metrics, null, new TerminalLayoutMetrics($metrics), null, [], '', [], null, null, null, true);
        $result = (new HtmlRenderer())->render('<!doctype html><style>html,body,p{margin:0}</style>'.$html, $context);
        $screen = new ScreenBuffer(10, 3);
        $screen->write(implode("\r\n", (new DisplayListRenderer($metrics, $media ?? new MediaContext()))->render($result->getDisplayList(), 10, 3)));

        return $screen->getCells();
    }

    private static function caretRegressionRenderDocumentCaret(string $css, Density $density, array $colors = []): array
    {
        $view = (new HtmlBuilder())->build('<input id="p" value="X" style="'.htmlspecialchars($css, \ENT_QUOTES | \ENT_SUBSTITUTE).'">');
        if ($colors) {
            $context = $view->getSession()->getContext();
            $view->getSession()->setContext(
                new RenderingContext(
                    $context->width,
                    $context->height,
                    $context->textMeasurer,
                    $context->resourceLoader,
                    $context->layoutMetrics,
                    $context->defaultFont,
                    $context->mediaFeatures,
                    $context->userAgentStylesheet,
                    $colors,
                    $context->hyphenator,
                    $context->replacedContentResolver,
                    $context->colorLookup,
                    $context->allowUnitlessLengths,
                    $context->stableMeasurements,
                ),
            );
        }
        $owner = $view->querySelector('#p');
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Light, $density));
        $session = $view->getSession();
        $session->focus($owner);
        $lines = $view->getRoot()->render(new RenderContext(20, 4));
        $carets = array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'caret' === $operation['type']));
        self::assertCount(1, $carets);
        self::assertSame($owner, $session->getFocusedElement());
        self::assertSame($owner, $view->querySelector('#p'));
        self::assertSame($css, $owner->getAttribute('style'));

        return [$carets, $lines];
    }

    private static function caretRegressionRender(string $css): array
    {
        $metrics = new TerminalTextMeasurer();
        $context = new RenderingContext(160, 64, $metrics, null, new TerminalLayoutMetrics($metrics), null, [], null, [], null, null, null, true);
        $session = (new HtmlRenderer())->createSession('<!doctype html><input id="p" value="X" style="'.$css.'">', $context);
        $session->focus($session->getDocument()->getElementById('p'));
        $result = $session->render();
        $carets = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'caret' === $operation['type']));
        self::assertCount(1, $carets);

        return [$carets, (new DisplayListRenderer($metrics, new MediaContext(ColorScheme::Light)))->render($result->getDisplayList(), 20, 4)];
    }
}
