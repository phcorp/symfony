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
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\TuiHtml\Content\CellDisplayList;
use Symfony\Component\TuiHtml\Internal\TerminalColor;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class NativePaintTypesTest extends TestCase
{
    public function testSharedColorsWorkDirectlyWithNativeStylesAndCellConversion()
    {
        $color = TerminalColor::color('#ff0000', new MediaContext());
        $style = new Style()->withColor($color);
        self::assertSame($color, $style->getColor());
        self::assertSame('#ff0000', $style->getColor()->toHex());
        $list = new CellDisplayList()->convert(['X'], 1, 1, $color, Color::hex('#ffffff'));
        $text = array_values(array_filter($list->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        self::assertSame('X', $text[0]['text']);
        self::assertSame('#ff0000', $text[0]['color']);
    }

    public function testUnderlineCodesUseNativeColorEncodingAndResetDefaultColor()
    {
        foreach ([
            [Color::named('red'), "\x1b[58;5;1m"],
            [Color::named('bright_cyan'), "\x1b[58;5;14m"],
            [Color::palette(255), "\x1b[58;5;255m"],
            [Color::rgb(1, 2, 3), "\x1b[58;2;1;2;3m"],
            [Color::named('default'), "\x1b[59m"],
        ] as [$color, $expected]) {
            self::assertSame($expected, TerminalColor::underlineCode($color));
        }
    }

    public function testDecorationsKeepWideCombiningClipsAndDoNotLeakToTheNextRun()
    {
        foreach ([\Symfony\Component\TuiHtml\Style\Density::Regular, \Symfony\Component\TuiHtml\Style\Density::Condensed] as $density) {
            foreach (['solid' => '4', 'double' => '4:2', 'wavy' => '4:3', 'dotted' => '4:4', 'dashed' => '4:5'] as $shape => $code) {
                foreach ([[0.0, 32.0, 'Á界!'], [8.0, 16.0, ' 界!']] as [$clipX, $clipWidth, $expectedText]) {
                    $list = new \Symfony\Component\HtmlRenderer\Paint\DisplayList([
                        ['type' => 'push-clip', 'x' => $clipX, 'y' => 0.0, 'width' => $clipWidth, 'height' => 16.0],
                        ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'text' => 'Á界Z', 'color' => '#00ff00', 'text-decoration-line' => 'underline overline line-through', 'text-decoration-style' => $shape, 'text-decoration-color' => '#ff0000'],
                        ['type' => 'pop-clip'],
                        ['type' => 'text', 'x' => 24.0, 'y' => 0.0, 'text' => '!', 'color' => '#00ff00'],
                    ]);
                    $renderer = new \Symfony\Component\TuiHtml\Render\DisplayListRenderer(new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer(), new MediaContext(80, 24, \Symfony\Component\TuiHtml\Style\ColorScheme::Dark, $density));
                    $lines = $renderer->render($list, 4, 1);
                    self::assertSame($expectedText, \Symfony\Component\Tui\Ansi\AnsiUtils::stripAnsiCodes($lines[0]));
                    $screen = new \Symfony\Component\Tui\Terminal\ScreenBuffer(4, 1);
                    $screen->write($lines[0]);
                    $cells = $screen->getCells();
                    self::assertStringContainsString($code, $cells[0][1]['style']);
                    self::assertStringContainsString('53', $cells[0][1]['style']);
                    self::assertStringContainsString('58;2;255;0;0', $cells[0][1]['style']);
                    self::assertStringNotContainsString('53', $cells[0][3]['style']);
                    self::assertStringNotContainsString('58;', $cells[0][3]['style']);
                }
            }
        }
    }

    public function testCoreGradientSamplersPreserveVerticalAndDiagonalPaintFixtures()
    {
        foreach (['linear-gradient(180deg,black,white)' => true, 'linear-gradient(0deg,black,white)' => true, 'linear-gradient(90deg,black,white)' => false, 'linear-gradient(135deg,black,white)' => false, 'radial-gradient(black,white)' => false] as $css => $vertical) {
            $sample = $this->gradientSampler($css, 5, 3);
            $row = [];
            foreach (range(0, 4) as $column) {
                $row[] = $sample($column, 1, 5, 3)->toHex();
            }
            self::assertSame($vertical, 1 === \count(array_unique($row)), $css);
        }
        $lines = \Symfony\Component\TuiHtml\Render\GradientPainter::paint(array_fill(0, 3, str_repeat(' ', 4)), $this->gradientSampler('linear-gradient(180deg,black,white)', 4, 3), null, 0, 0, 4, 3);
        self::assertCount(1, array_unique(preg_split('/(?=\e\[48)/', $lines[1], -1, \PREG_SPLIT_NO_EMPTY)), 'The same color across the row.');
        self::assertNotSame($lines[0], $lines[2]);
        $diagonal = \Symfony\Component\TuiHtml\Render\GradientPainter::paint(array_fill(0, 3, str_repeat(' ', 4)), $this->gradientSampler('linear-gradient(135deg,black,white)', 4, 3), null, 0, 0, 4, 3);
        self::assertNotSame($diagonal[1], $lines[1]);
    }

    public function testCoreGradientSamplerKeepsCellsWithTheirOwnBackground()
    {
        [$line] = \Symfony\Component\TuiHtml\Render\GradientPainter::paint(["\x1b[48;2;0;0;0mab\x1b[41mc\x1b[48;2;0;0;0md\x1b[0m"], $this->gradientSampler('linear-gradient(90deg,black,white)', 4, 1), Color::hex('#000000'), 0, 0, 4, 1);
        self::assertSame('abcd', preg_replace('/\e\[[0-9;]*m/', '', $line));
        self::assertStringContainsString("\x1b[41mc", $line, 'The red cell stays red.');
        self::assertSame(3, preg_match_all('/\e\[48;2;(\d+);\1;\1m[abd]/', $line), 'The others take the gradient.'); // codespell:ignore abd
    }

    private function gradientSampler(string $css, int $columns, int $rows): \Closure
    {
        $gradient = \Symfony\Component\HtmlRenderer\Css\GradientParser::parse($css, static fn (string $length): ?float => null);
        self::assertNotNull($gradient);
        $model = \Symfony\Component\HtmlRenderer\Paint\GradientGeometry::resolveModel($gradient, $columns * 8, $rows * 16);
        self::assertNotNull($model);

        return static function (int $x, int $y, int $width, int $height) use ($model): Color {
            [$rgb] = \Symfony\Component\HtmlRenderer\Paint\GradientGeometry::sample($model, ($x + .5) * 8, ($y + .5) * 16);

            return TerminalColor::fromSrgb($rgb);
        };
    }
}
