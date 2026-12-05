<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Render;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\ArrayLineBuffer;
use Symfony\Component\Tui\Render\ScreenWriter;
use Symfony\Component\Tui\Terminal\VirtualTerminal;

final class ScreenWriterCaretColorTest extends TestCase
{
    public function testCursorColorChangesAreBoundedAndRestored()
    {
        $terminal = new VirtualTerminal(20, 4);
        $writer = new ScreenWriter($terminal);
        $frame = new ArrayLineBuffer([AnsiUtils::CURSOR_MARKER_PREFIX."4;#123456\x07X"]);
        $writer->writeFrame($frame);
        self::assertStringContainsString("\x1b]12;#123456\x07", $terminal->consumeOutput());
        $writer->writeFrame($frame);
        self::assertStringNotContainsString("\x1b]12;", $terminal->consumeOutput());
        $writer->close();
        self::assertSame("\x1b]112\x07", $terminal->consumeOutput());
        $writer->close();
        self::assertSame('', $terminal->consumeOutput());
        $writer->reset();
        $writer->writeFrame($frame);
        self::assertStringContainsString("\x1b]12;#123456\x07", $terminal->consumeOutput());
        $writer->writeFrame(new ArrayLineBuffer([AnsiUtils::cursorMarker().'X']));
        self::assertStringContainsString("\x1b]112\x07", $terminal->consumeOutput());
        $writer->close();
        self::assertSame('', $terminal->consumeOutput());
    }

    public function testMalformedCursorColorsCannotEscapeTheMarker()
    {
        foreach (['#12345', '#1234567', 'red', '#123456;bad', "#123456\x1b[2J"] as $color) {
            $terminal = new VirtualTerminal(20, 4);
            $writer = new ScreenWriter($terminal);
            $writer->writeFrame(new ArrayLineBuffer([AnsiUtils::CURSOR_MARKER_PREFIX.'4;'.$color."\x07X"]));
            $output = $terminal->consumeOutput();
            self::assertStringNotContainsString("\x1b]12;", $output);
            self::assertStringNotContainsString("\x1b[2J", $output);
        }
    }

    public function testCursorColorIsRestoredWhenTheLastCaretDisappears()
    {
        $terminal = new VirtualTerminal(20, 4);
        $writer = new ScreenWriter($terminal);
        $writer->writeFrame(new ArrayLineBuffer([AnsiUtils::CURSOR_MARKER_PREFIX."4;#123456\x07X"]));
        $terminal->consumeOutput();
        $writer->writeFrame(new ArrayLineBuffer(['X']));
        self::assertStringContainsString("\x1b]112\x07", $terminal->consumeOutput());
        $writer->close();
        self::assertSame('', $terminal->consumeOutput());
    }
}
