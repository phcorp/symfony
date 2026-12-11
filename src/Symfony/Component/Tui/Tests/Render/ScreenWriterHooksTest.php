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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\ArrayLineBuffer;
use Symfony\Component\Tui\Render\LineBufferInterface;
use Symfony\Component\Tui\Render\ScreenWriter;
use Symfony\Component\Tui\Terminal\TerminalInterface;
use Symfony\Component\Tui\Terminal\VirtualTerminal;

final class ScreenWriterHooksTest extends TestCase
{
    public function testOverlaysArePreparedBeforeOutputAndDrawnBeforeTheFinalCursorAndPublication()
    {
        $terminal = new VirtualTerminal(20, 5);
        $calls = [];
        $writer = new ScreenWriter($terminal, null, static fn (string $line): string => str_replace('<private>', '', $line), static function (LineBufferInterface $lines, int $first, int $last) use ($terminal, &$calls): array {
            self::assertSame('', $terminal->getOutput());
            $calls[] = [$first, $last];

            return [[1, 2, "\x1b]66;s=2;Big\x07"]];
        });
        $frame = new ArrayLineBuffer(['Before<private>', '      ', 'After'.AnsiUtils::cursorMarker()]);
        $writer->writeFrame($frame);
        $output = $terminal->consumeOutput();
        self::assertSame([[0, 2]], $calls);
        self::assertStringNotContainsString('<private>', $output);
        self::assertGreaterThan(strpos($output, 'After'), strpos($output, "\x1b]66;"));
        self::assertGreaterThan(strpos($output, "\x1b]66;"), strpos($output, "\x1b[?2026l"));
        self::assertStringEndsWith("\x1b[?25h\x1b[?2026l", $output);
        self::assertSame(['line_count' => 3, 'cursor_row' => 2], $writer->getState());
        $writer->writeFrame($frame);
        self::assertCount(1, $calls);
        self::assertStringNotContainsString("\x1b]66;", $terminal->consumeOutput());
    }

    public function testEachPathReportsTheRowsItActuallyRepaints()
    {
        $output = '';
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(20);
        $terminal->method('getRows')->willReturn(4);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback(static function (string $value) use (&$output): void { $output .= $value; });
        $ranges = [];
        $writer = new ScreenWriter($terminal, null, null, static function (LineBufferInterface $lines, int $first, int $last) use (&$ranges): array {
            $ranges[] = [$first, $last];

            return [];
        });
        $writer->writeFrame(new ArrayLineBuffer(['a', 'b', 'c']));
        $writer->writeFrame(new ArrayLineBuffer(['a', 'B', 'c']));
        $writer->writeFrame(new ArrayLineBuffer(['a']));
        $writer->writeFrame(new ArrayLineBuffer(['a', 'b', 'c', 'd', 'e', 'f', 'g']));
        $writer->writeFrame(new ArrayLineBuffer(['a', 'b', 'c', 'd', 'e', 'f']));
        self::assertSame([[0, 2], [1, 1], [1, 2], [1, 6], [2, 5]], $ranges);
    }

    public function testAnOverlayInTheScrollbackIsNotDrawn()
    {
        $output = '';
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(20);
        $terminal->method('getRows')->willReturn(4);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback(static function (string $value) use (&$output): void { $output .= $value; });
        $writer = new ScreenWriter($terminal, null, null, static fn (): array => [[0, 0, '<scrolled away>'], [5, 1, '<visible>']]);
        $writer->writeFrame(new ArrayLineBuffer(['a', 'b', 'c', 'd', 'e', 'f', 'g']));
        self::assertStringNotContainsString('<scrolled away>', $output, 'The cursor cannot go up into the scrollback.');
        self::assertStringContainsString("\x1b[1A\x1b[2G<visible>", $output);
        self::assertSame(['line_count' => 7, 'cursor_row' => 5], $writer->getState(), 'Where the last overlay left it.');
    }

    #[DataProvider('provideThrowingHooks')]
    public function testHookFailureWritesNothingAndTheNextFrameIsFresh(bool $prepare)
    {
        $terminal = new VirtualTerminal(20, 5);
        $failure = new \RuntimeException('hook failure');
        /** @var \SplQueue<\RuntimeException> $failures */
        $failures = new \SplQueue();
        $failures->enqueue($failure);
        $transform = static function (string $line) use ($failures): string {
            if (!$failures->isEmpty()) {
                throw $failures->dequeue();
            }

            return $line;
        };
        $overlay = static function () use ($failures): array {
            if (!$failures->isEmpty()) {
                throw $failures->dequeue();
            }

            return [];
        };
        $writer = new ScreenWriter($terminal, null, $prepare ? $transform : null, $prepare ? null : $overlay);
        try {
            $writer->writeFrame(new ArrayLineBuffer(['First']));
            self::fail('The callback must throw.');
        } catch (\RuntimeException $e) {
            self::assertSame($failure, $e);
        }
        self::assertSame('', $terminal->consumeOutput());
        $writer->writeFrame(new ArrayLineBuffer(['First']));
        self::assertStringContainsString('First', $terminal->consumeOutput());
    }

    public static function provideThrowingHooks(): iterable
    {
        yield 'line preparation' => [true];
        yield 'overlays' => [false];
    }

    public function testOverlayCoordinatesUseTheScrollOffsetAdjustedFrame()
    {
        $terminal = new VirtualTerminal(20, 3);
        $seen = null;
        $writer = new ScreenWriter($terminal, null, null, static function (LineBufferInterface $lines, int $first, int $last) use (&$seen): array {
            $seen = [$lines->toArray(), $first, $last];

            return [];
        });
        $writer->setScrollOffset(1);
        $writer->writeFrame(new ArrayLineBuffer(['a', 'b', 'c', 'd', 'e', 'f']));
        self::assertSame([['c', 'd', 'e'], 0, 2], $seen);
    }

    public function testWidthAndUncertainHeightChangesReprepareAllRows()
    {
        $terminal = new VirtualTerminal(20, 5);
        $ranges = [];
        $writer = new ScreenWriter($terminal, null, null, static function (LineBufferInterface $lines, int $first, int $last) use (&$ranges): array {
            $ranges[] = [$first, $last];

            return [];
        });
        $frame = new ArrayLineBuffer(['a', 'b', 'c']);
        $writer->writeFrame($frame);
        $terminal->simulateResize(20, 6);
        $writer->onTerminalHeightChange(5, 6);
        $writer->writeFrame($frame);
        $terminal->simulateResize(30, 6);
        $writer->writeFrame($frame);
        self::assertSame([[0, 2], [0, 2], [0, 2]], $ranges);
    }
}
