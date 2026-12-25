<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\ColumnGeometry;
use Symfony\Component\HtmlRenderer\Layout\FormattingContextHostInterface;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Layout\LayoutUnits;
use Symfony\Component\HtmlRenderer\Layout\MulticolLayout;

final class MulticolGrowthTest extends TestCase
{
    /**
     * The lines of a paragraph and its forced breaks are matched in one sweep, and each column reads the boxes near it in
     * the flow: n lines, in two columns or in as many as overflow a small height, read about n boxes, not n² of them.
     */
    #[DataProvider('provideColumns')]
    public function testTheBoxesReadGrowLinearlyWithTheLinesOfAParagraph(array $style, int $columns)
    {
        $reads = [];
        foreach ([1000, 4000] as $lines) {
            [$read, $count] = $this->columns($lines, $style);
            $this->assertSame(2 === $columns ? 2 : $lines / 2, $count);
            $reads[] = $read;
        }

        // Linear would be 4 times as many, n log n 4.8
        $this->assertLessThan(5 * $reads[0], $reads[1], json_encode($reads));
    }

    /**
     * Each forced break is matched with the line box across its middle in one sweep over both sorted: n breaks, half of
     * them on lines that hold nothing else, read about n line boxes, not one scan of them per break.
     */
    public function testTheForcedBreaksOfAParagraphAreMatchedWithItsLinesInLinearTime()
    {
        $reads = [];
        foreach ([1000, 4000] as $count) {
            $lines = $breakLines = [];
            for ($line = 0; $line < $count; ++$line) {
                if (0 === $line % 2) {
                    $lines[] = [18.0 * $line, 18.0 * $line + 18.0];
                }
                $breakLines[] = [18.0 * $line + 2.0, 18.0 * $line + 16.0];
            }
            $read = 0;
            $ends = ColumnGeometry::lineEnds(array_reverse($lines), array_reverse($breakLines), $read);
            $this->assertSame(array_map(static fn (int $line): float => 18.0 * $line + (0 === $line % 2 ? 18.0 : 16.0), range(0, $count - 1)), $ends);
            $reads[] = $read;
        }

        $this->assertLessThan(5 * $reads[0], $reads[1], json_encode($reads));
    }

    /**
     * Like Chrome, a float that runs past the end of its column goes to the next one, and the flow is laid out again: a
     * bounded number of times however many floats do not fit, after which those still not fitting are kept whole.
     */
    public function testTheFlowIsLaidOutAgainABoundedNumberOfTimesForTheFloatsItPushes()
    {
        $placements = [];
        foreach ([10, 1000] as $count) {
            $document = \Dom\HTMLDocument::createEmpty();
            $children = [];
            for ($line = 0; $line < $count; ++$line) {
                $children[] = new Fragment(null, new Rect(0.0, 18.0 * $line, 8.0, 18.0), [], 'w');
                // a float avoiding breaks on every line, the one on the last line of a column running past its end, at every
                // layout as the flow is the same
                $children[] = new Fragment($document->createElement('i'), new Rect(8.0, 18.0 * $line, 20.0, 30.0), ['display' => 'block', 'float' => 'left', 'break-inside' => 'avoid']);
            }
            $flow = new Fragment(null, new Rect(0.0, 0.0, 120.0, 18.0 * $count), [], null, [new Fragment(null, new Rect(0.0, 0.0, 120.0, 18.0 * $count), ['display' => 'block'], null, $children)]);
            $placed = 0;
            $host = $this->createStub(FormattingContextHostInterface::class);
            $host->method('place')->willReturnCallback(static function () use ($flow, &$placed): Fragment {
                ++$placed;

                return $flow;
            });
            $host->method('translate')->willReturnArgument(0);
            $font = new FontStyle('monospace', 16, 18);
            $layout = new MulticolLayout(new LayoutUnits(new MonospaceTextMeasurer(), null, [], null, false), null, 'light');
            $style = ['column-count' => '3', 'column-gap' => '0', 'font' => '16px/18px monospace'];
            $layout->columns($host, [new Box(null, 'block', [], [new Box(null, 'inline', [], [], 'w')])], 0.0, 0.0, 240.0, 0.0, $style, $font, 0.0, $layout->columnSpecification($style, 240.0, $font));
            $placements[] = $placed;
        }

        $this->assertSame([5, 5], $placements);
    }

    public static function provideColumns(): iterable
    {
        yield 'balanced' => [['column-count' => '2'], 2];
        yield 'overflowing a height' => [['column-count' => '2', 'column-fill' => 'auto', 'height' => '36px'], 0];
    }

    /**
     * Lays out one paragraph of lines, each with a word and a forced break, in columns.
     *
     * @return array{int, int} How many times the layout read a box, and how many columns it made
     */
    private function columns(int $lines, array $style): array
    {
        $children = [];
        for ($line = 0; $line < $lines; ++$line) {
            $children[] = new Fragment(null, new Rect(0.0, 18.0 * $line, 8.0, 18.0), [], 'w');
            $children[] = new Fragment(null, new Rect(8.0, 18.0 * $line, 0.0, 18.0), ['display' => 'line-break']);
        }
        $paragraph = new Fragment(null, new Rect(0.0, 0.0, 120.0, 18.0 * $lines), ['display' => 'block'], null, $children);
        $flow = new Fragment(null, new Rect(0.0, 0.0, 120.0, 18.0 * $lines), [], null, [$paragraph]);

        $reads = 0;
        $host = $this->createStub(FormattingContextHostInterface::class);
        $host->method('place')->willReturn($flow);
        $host->method('translate')->willReturnArgument(0);
        $host->method('copiedBox')->willReturnArgument(1);
        $host->method('isPositioned')->willReturnCallback(static function () use (&$reads): bool {
            ++$reads;

            return false;
        });
        $font = new FontStyle('monospace', 16, 18);
        $layout = new MulticolLayout(new LayoutUnits(new MonospaceTextMeasurer(), null, [], null, false), null, 'light');
        $style += ['column-gap' => '0', 'font' => '16px/18px monospace'];
        $fragments = $layout->columns($host, [new Box(null, 'block', ['height' => '1px'], [new Box(null, 'inline', [], [], 'w')])], 0.0, 0.0, 240.0, 'auto' === ($style['height'] ?? 'auto') ? 0.0 : 36.0, $style, $font, 0.0, $layout->columnSpecification($style, 240.0, $font));

        return [$reads, \count(array_filter($fragments[0], static fn (Fragment $column): bool => [] !== $column->children))];
    }
}
