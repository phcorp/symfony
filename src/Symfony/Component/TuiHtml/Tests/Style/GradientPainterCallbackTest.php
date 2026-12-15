<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Style;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\TuiHtml\Render\GradientPainter;

class GradientPainterCallbackTest extends TestCase
{
    public function testCallbackReceivesMappedSourceCoordinatesAndExtentInsteadOfClipCoordinates()
    {
        $seen = [];
        $paint = static function (int $x, int $y, int $width, int $height) use (&$seen): Color {
            $seen[] = [$x, $y, $width, $height];

            return Color::rgb($x, $y, $width + $height);
        };
        $sample = static fn (int $x, int $y): array => [$x + 7, $y + 9, 30, 40];
        $lines = GradientPainter::paint(['untouched', '  ABC'], $paint, null, 1, 2, 3, 1, $sample, true);
        $this->assertSame([[7, 9, 30, 40], [8, 9, 30, 40], [9, 9, 30, 40]], $seen);
        $this->assertSame('untouched', $lines[0]);
        $this->assertStringContainsString("\x1b[38;2;7;9;70m", $lines[1]);
        $this->assertStringContainsString("\x1b[38;2;9;9;70m", $lines[1]);
    }

    public function testExistingTwoArgumentCallbacksCanIgnoreTheSourceExtent()
    {
        $sample = static fn (int $x, int $y): array => [$x + 7, $y + 9, 30, 40];
        $short = static fn (int $x, int $y): Color => Color::rgb($x, $y, 70);
        $full = static fn (int $x, int $y, int $width, int $height): Color => Color::rgb($x, $y, $width + $height);
        $this->assertSame(GradientPainter::paint(['ABC'], $full, null, 0, 0, 3, 1, $sample, true), GradientPainter::paint(['ABC'], $short, null, 0, 0, 3, 1, $sample, true));
    }

    public function testWideGraphemesAdvanceByTheirTerminalWidth()
    {
        $seen = [];
        $paint = static function (int $x, int $y) use (&$seen): Color {
            $seen[] = $x;

            return Color::rgb($x, $y, 0);
        };
        GradientPainter::paint(["\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}ABCDEFGH"], $paint, null, 0, 0, 10, 1, null, true);
        $this->assertSame([0, 2, 3, 4, 5, 6, 7, 8, 9], $seen);
    }
}
