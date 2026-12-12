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
use Symfony\Component\TuiHtml\Render\CellBuffer;

final class BorderCrossingTest extends TestCase
{
    public function testOverlappingOwnedBordersJoinTheirArms()
    {
        $buffer = new CellBuffer(6, 1);
        $buffer->writeAnsiLines(['──────'], 0, 0, true, null, [0, 1, 0, 6]);
        $buffer->writeAnsiLines(['└─┘'], 0, 0, true, null, [0, 1, 0, 3]);
        self::assertSame('└─┴───', AnsiUtils::stripAnsiCodes($buffer->toLines()[0]));
    }

    public function testLiteralBoxGlyphsRemainTextWhenTheyCrossABorder()
    {
        $buffer = new CellBuffer(6, 2);
        $buffer->writeAnsiLines(['──────', '──────'], 0, 0, true, null, [0, 2, 0, 6]);
        $buffer->writeAnsiLines(['└─┘'], 0, 0, true);
        self::assertSame(['└─┘───', '──────'], array_map(AnsiUtils::stripAnsiCodes(...), $buffer->toLines()));
    }

    public function testOpaqueCellsCoverBorderGlyphs()
    {
        $buffer = new CellBuffer(6, 1);
        $buffer->writeAnsiLines(['──────'], 0, 0, true, null, [0, 1, 0, 6]);
        $buffer->writeAnsiLines(["\e[48;2;0;0;255m      "]);
        self::assertSame('      ', AnsiUtils::stripAnsiCodes($buffer->toLines()[0]));
    }

    public function testTextCrossingABottomBorderPreservesOnlyVisibleSideArms()
    {
        $buffer = new CellBuffer(5, 2);
        $buffer->writeAnsiLines(["\e[38;2;255;0;0;48;2;255;255;255m│   │", "\e[38;2;255;255;255;48;2;255;255;255m└───┘"], 0, 0, true, null, [0, 2, 0, 5]);
        $buffer->writeAnsiLines(['blk'], 1, 1, true);
        self::assertSame('│blk│', AnsiUtils::stripAnsiCodes($buffer->toLines()[1]));
        self::assertStringContainsString('38;2;255;0;0', $buffer->toLines()[1]);
    }

    public function testCrossingOneBoxDoesNotRecolorAnotherBoxOnTheSameRow()
    {
        $buffer = new CellBuffer(13, 2);
        $lines = ["\e[38;2;255;0;0;48;2;255;255;255m│   │", "\e[38;2;255;255;255;48;2;255;255;255m└───┘"];
        $buffer->writeAnsiLines($lines, 0, 0, true, null, [0, 2, 0, 5]);
        $buffer->writeAnsiLines($lines, 0, 8, true, null, [0, 2, 8, 13]);
        $capture = static function (CellBuffer $cells): array {
            $screen = new \Symfony\Component\Tui\Terminal\ScreenBuffer(13, 2);
            $screen->write(implode("\r\n", $cells->toLines()));

            return \array_slice($screen->getCells()[1], 8, 5);
        };
        $before = $capture($buffer);
        $buffer->writeAnsiLines(['blk'], 1, 1, true);
        self::assertSame($before, $capture($buffer));
    }

    public function testNegativeColumnDoesNotBorrowThePreviousRowsBorder()
    {
        $buffer = new CellBuffer(6, 2);
        $buffer->writeAnsiLines(['──────'], 0, 0, true, null, [0, 1, 0, 6]);
        $buffer->writeAnsiLines(['└─┘'], 1, -2, true, null, [1, 2, 0, 3]);
        $lines = array_map(AnsiUtils::stripAnsiCodes(...), $buffer->toLines());
        self::assertSame('──────', $lines[0]);
        self::assertSame('└─┘', rtrim($lines[1]));
    }
}
