<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Render;

use Symfony\Component\Tui\Exception\RenderException as NativeRenderException;
use Symfony\Component\Tui\Render\FrameWriterInterface;
use Symfony\Component\Tui\Render\LineBufferDiffer;
use Symfony\Component\Tui\Render\LineBufferInterface;
use Symfony\Component\Tui\Render\ScreenWriter as NativeScreenWriter;
use Symfony\Component\Tui\Terminal\TerminalInterface;
use Symfony\Component\TuiHtml\Exception\RenderException;
use Symfony\Component\TuiHtml\Internal\TextMarkers;

/**
 * Adapts terminal text-size metadata to the native frame writer.
 *
 * @internal
 */
final class ScreenWriter implements FrameWriterInterface
{
    private readonly NativeScreenWriter $writer;
    /** @var array<int, list<array{int, string, int}>> */
    private array $scaledRows = [];

    public function __construct(TerminalInterface $terminal, ?LineBufferDiffer $lineBufferDiffer = null)
    {
        $scaledRows = &$this->scaledRows;
        $lineTransform = static function (string $line): string {
            if (!str_contains($line, TextMarkers::SCALED_PREFIX)) {
                return $line;
            }

            return (string) preg_replace('/\x1b_pi:s;[A-Za-z0-9+\/=]*\x07/', '', $line);
        };
        $this->writer = new NativeScreenWriter($terminal, $lineBufferDiffer, $lineTransform, static function (LineBufferInterface $lines, int $first, int $last) use ($terminal, &$scaledRows): array {
            // Erasing trailing rows can damage enlarged text retained above them.
            if ($first >= \count($lines)) {
                $first = 0;
                $last = \count($lines) - 1;
            }

            return self::findScaledText($lines, $first, $last, $terminal->getRows(), $scaledRows);
        });
    }

    public function setShowHardwareCursor(bool $enabled): void
    {
        $this->writer->setShowHardwareCursor($enabled);
    }

    public function setScrollOffset(int $offset): void
    {
        if ($offset !== $this->writer->getScrollOffset()) {
            $this->scaledRows = [];
        }
        $this->writer->setScrollOffset($offset);
    }

    public function getScrollOffset(): int
    {
        return $this->writer->getScrollOffset();
    }

    public function writeFrame(LineBufferInterface $lines): void
    {
        try {
            $this->writer->writeFrame($lines);
        } catch (NativeRenderException $e) {
            $this->reset();
            throw new RenderException($e->getMessage(), $e->getLineNumber(), $e->getLineWidth(), $e->getTerminalWidth());
        } catch (\Throwable $e) {
            $this->reset();
            throw $e;
        }
    }

    public function reset(): void
    {
        $this->scaledRows = [];
        $this->writer->reset();
    }

    public function onTerminalHeightChange(int $previousRows, int $rows): void
    {
        $this->writer->onTerminalHeightChange($previousRows, $rows);
        if (0 === $this->writer->getState()['line_count']) {
            $this->scaledRows = [];
        }
    }

    /** @return array{cursor_row: int, line_count: int} */
    public function getState(): array
    {
        return $this->writer->getState();
    }

    public function close(): void
    {
        $this->writer->close();
    }

    /**
     * Returns enlarged text overlapping repainted rows without rereading unchanged origins.
     *
     * @return list<array{int, int, string}>
     */
    private static function findScaledText(LineBufferInterface $lines, int $first, int $last, int $rows, array &$scaledRows): array
    {
        $visible = max(0, \count($lines) - $rows);
        $from = max($visible, $first);
        $to = min(\count($lines) - 1, $last);
        // What the rows written again hold now, past the end nothing
        foreach (array_keys($scaledRows) as $row) {
            if ($row >= $from && $row <= $to || $row >= \count($lines) || $row < $visible) {
                unset($scaledRows[$row]);
            }
        }
        for ($row = $from; $row <= $to; ++$row) {
            $line = $lines->getLine($row);
            foreach (TextMarkers::scaledPayloads($line) as $payload) {
                $scaledRows[$row][] = $payload;
            }
        }
        ksort($scaledRows);
        $found = [];
        foreach ($scaledRows as $row => $texts) {
            foreach ($texts as [$col, $payload, $scale]) {
                // Its rows meet those written again
                if ($row + $scale > $from && $row <= $to) {
                    $found[] = [$row, $col, $payload];
                }
            }
        }

        return $found;
    }
}
