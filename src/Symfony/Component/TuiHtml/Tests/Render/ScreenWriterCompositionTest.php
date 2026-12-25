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
use Symfony\Component\Tui\Render\ArrayLineBuffer;
use Symfony\Component\Tui\Terminal\TerminalInterface;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\TuiHtml\Exception\RenderException;
use Symfony\Component\TuiHtml\Internal\TextMarkers;
use Symfony\Component\TuiHtml\Render\ScreenWriter;

final class ScreenWriterCompositionTest extends TestCase
{
    public function testScaledOverlayAndRealCaretArePublishedTogether()
    {
        $terminal = new VirtualTerminal(20, 5);
        $writer = new ScreenWriter($terminal);
        $writer->writeFrame(new ArrayLineBuffer([TextMarkers::scaled('Big', 2).'   ', '   ', 'End'.AnsiUtils::cursorMarker()]));
        $output = $terminal->consumeOutput();
        $this->assertGreaterThan(strpos($output, 'End'), strpos($output, "\x1b]66;s=2;Big\x07"));
        $this->assertStringEndsWith("\x1b[2B\x1b[4G\x1b[1 q\x1b[?25h\x1b[?2026l", $output);
        $this->assertSame(['line_count' => 3, 'cursor_row' => 2], $writer->getState());
    }

    public function testAThrownWriteReleasesFailedFrameOverlayPayloads()
    {
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(20);
        $terminal->method('getRows')->willReturn(5);
        $terminal->method('isVirtual')->willReturn(true);
        $failure = new \RuntimeException('write failed');
        /** @var \SplQueue<\RuntimeException> $failures */
        $failures = new \SplQueue();
        $failures->enqueue($failure);
        $output = '';
        $terminal->method('write')->willReturnCallback(static function (string $bytes) use (&$output, $failures): void {
            if (!$failures->isEmpty()) {
                throw $failures->dequeue();
            }
            $output .= $bytes;
        });
        $writer = new ScreenWriter($terminal);
        $before = memory_get_usage();
        $payload = str_repeat('B', 1024 * 1024);
        $marker = TextMarkers::scaled($payload, 2);
        $frame = new ArrayLineBuffer([$marker.'   ', '   ']);
        try {
            $writer->writeFrame($frame);
            $this->fail('The terminal must throw.');
        } catch (\RuntimeException $e) {
            $this->assertSame($failure, $e);
        }
        unset($frame, $marker, $payload);
        $this->assertLessThan(256 * 1024, memory_get_usage() - $before);
        $writer->writeFrame(new ArrayLineBuffer(['Plain']));
        $this->assertStringContainsString('Plain', $output);
        $this->assertStringNotContainsString("\x1b]66;", $output);
    }

    public function testTheAdapterDoesNotKeepItselfAliveThroughItsCallbacks()
    {
        $terminal = new VirtualTerminal(20, 5);
        $writer = new ScreenWriter($terminal);
        $weak = \WeakReference::create($writer);
        $writer->writeFrame(new ArrayLineBuffer([TextMarkers::scaled('Big', 2), '   ']));
        unset($writer);
        $this->assertNull($weak->get());
    }

    public function testNativeWidthFailuresKeepTheTerminalAdapterExceptionMetadata()
    {
        $terminal = new VirtualTerminal(10, 5);
        $writer = new ScreenWriter($terminal);
        $writer->writeFrame(new ArrayLineBuffer(['ok']));
        $terminal->consumeOutput();
        try {
            $writer->writeFrame(new ArrayLineBuffer(['xxxxxxxxxxx']));
            $this->fail('The changed line exceeds the terminal width.');
        } catch (RenderException $e) {
            $this->assertSame([0, 11, 10], [$e->getLineNumber(), $e->getLineWidth(), $e->getTerminalWidth()]);
        }
        $terminal->consumeOutput();
        $writer->writeFrame(new ArrayLineBuffer(['ok']));
        $this->assertStringContainsString('ok', $terminal->consumeOutput());
    }

    public function testScaledRowsArePreparedAfterHeightAndScrollOffsetChanges()
    {
        $terminal = new VirtualTerminal(20, 5);
        $writer = new ScreenWriter($terminal);
        $marker = TextMarkers::scaled('Big', 2);
        $writer->writeFrame(new ArrayLineBuffer([$marker.'   ', '   ', 'End']));
        $terminal->consumeOutput();
        $terminal->simulateResize(20, 6);
        $writer->onTerminalHeightChange(5, 6);
        $writer->writeFrame(new ArrayLineBuffer([$marker.'   ', '   ', 'End']));
        $this->assertSame(1, substr_count($terminal->consumeOutput(), "\x1b]66;s=2;Big\x07"));
        $writer->setScrollOffset(1);
        $writer->writeFrame(new ArrayLineBuffer(['a', 'b', $marker.'   ', '   ', 'c', 'd', 'e', 'f']));
        $output = $terminal->consumeOutput();
        $this->assertSame(1, substr_count($output, "\x1b]66;s=2;Big\x07"));
        $this->assertStringContainsString("\x1b[4A\x1b[1G\x1b]66;s=2;Big\x07", $output);
    }
}
