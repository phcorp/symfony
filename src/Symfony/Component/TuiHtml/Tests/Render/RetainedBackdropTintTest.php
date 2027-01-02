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
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\TuiHtml\Render\ColorRewriter;
use Symfony\Component\TuiHtml\Style\ColorScheme;

final class RetainedBackdropTintTest extends TestCase
{
    public function testColorsAreBlendedTowardTheTint()
    {
        $color = Color::hex('#0000ff');
        $tint = new ColorRewriter(static fn (array $rgb): array => array_values(Color::rgb(...$rgb)->mix($color, 50)->toRgb()), ColorScheme::Dark);
        $line = $tint->line("a\x1b[1;38;2;255;0;0;48;2;0;255;0mb\x1b[0mc");
        $this->assertSame('abc', AnsiUtils::stripAnsiCodes($line));
        $this->assertStringStartsWith("\x1b[38;2;115;115;242;49ma", $line, 'The default foreground, on the terminal background.');
        $this->assertStringContainsString("\x1b[1m\x1b[38;2;128;0;128;48;2;0;128;128mb", $line, 'Other attributes stay.');
        $this->assertStringContainsString("\x1b[0m\x1b[38;2;115;115;242;49mc", $line, 'A reset goes back to the defaults, tinted.');
    }

    public function testPaletteColorsAndTheLightScheme()
    {
        $color = Color::hex('#ffffff');
        $tint = new ColorRewriter(static fn (array $rgb): array => array_values(Color::rgb(...$rgb)->mix($color, 50)->toRgb()), ColorScheme::Light);
        $line = $tint->line("\x1b[31;44mx");
        $red = Color::palette(1)->toRgb();
        $this->assertStringContainsString(\sprintf('38;2;%d;%d;%d', round($red['r'] + (255 - $red['r']) / 2), round($red['g'] + (255 - $red['g']) / 2), round($red['b'] + (255 - $red['b']) / 2)), $line);
        $this->assertStringStartsWith("\x1b[38;2;128;128;128;49m", $line, 'Black text, the default of a light scheme, toward white.');
    }
}
