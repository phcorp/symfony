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
use PHPUnit\Framework\Attributes\TestWith;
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
     * the flow: n lines, in two columns or in as many as overflow a small height, read about n boxes, not n² of them, also
     * in a float that the columns break apart from the flow.
     */
    #[DataProvider('provideColumns')]
    public function testTheBoxesReadGrowLinearlyWithTheLinesOfAParagraph(array $style, int $columns, bool $float = false)
    {
        $reads = [];
        foreach ([1000, 4000] as $lines) {
            [$read, $count] = $this->columns($lines, $style, $float);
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
            $this->assertSame(\array_map(static fn (int $line): float => 18.0 * $line + (0 === $line % 2 ? 18.0 : 16.0), range(0, $count - 1)), $ends);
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
            $layout->columns($host, [new Box(null, 'block', [], [new Box(null, 'inline', [], [], 'w')])], 0.0, 0.0, 240.0, 0.0, 0.0, true, $style, $font, 0.0, $layout->columnSpecification($style, 240.0, $font));
            $placements[] = $placed;
        }

        $this->assertSame([5, 5], $placements);
    }

    /**
     * Like Chrome, which first balances the columns from the strips that forced breaks cut the content into, the flow is
     * laid out once more beside a float that its own forced breaks cut, however many it holds, and its pieces are read in
     * linear time.
     */
    public function testTheForcedBreaksOfAFloatLayTheFlowOutOnceMore()
    {
        $placements = $reads = [];
        foreach ([200, 800] as $count) {
            $pieces = [];
            for ($piece = 0; $piece < $count; ++$piece) {
                $pieces[] = new Fragment(null, new Rect(0.0, 18.0 * $piece, 40.0, 18.0), ['display' => 'block', 'break-before' => 'column'], null, [new Fragment(null, new Rect(0.0, 18.0 * $piece, 8.0, 18.0), [], 'w')]);
            }
            $float = new Fragment(\Dom\HTMLDocument::createEmpty()->createElement('div'), new Rect(0.0, 0.0, 40.0, 18.0 * $count), ['display' => 'block', 'float' => 'left'], null, $pieces);
            $flow = new Fragment(null, new Rect(0.0, 0.0, 120.0, 18.0 * $count), [], null, [new Fragment(null, new Rect(0.0, 0.0, 120.0, 18.0), ['display' => 'block'], null, [$float, new Fragment(null, new Rect(40.0, 0.0, 8.0, 18.0), [], 'w')])]);
            $placed = $read = 0;
            $host = $this->createStub(FormattingContextHostInterface::class);
            $host->method('place')->willReturnCallback(static function () use ($flow, &$placed): Fragment {
                ++$placed;

                return $flow;
            });
            $host->method('translate')->willReturnArgument(0);
            $host->method('isPositioned')->willReturnCallback(static function () use (&$read): bool {
                ++$read;

                return false;
            });
            $font = new FontStyle('monospace', 16, 18);
            $layout = new MulticolLayout(new LayoutUnits(new MonospaceTextMeasurer(), null, [], null, false), null, 'light');
            $style = ['column-count' => '2', 'column-gap' => '0', 'font' => '16px/18px monospace'];
            $layout->columns($host, [new Box(null, 'block', [], [new Box(null, 'inline', [], [], 'w')])], 0.0, 0.0, 240.0, 0.0, 0.0, true, $style, $font, 0.0, $layout->columnSpecification($style, 240.0, $font));
            $placements[] = $placed;
            $reads[] = $read;
        }

        $this->assertSame($placements[0], $placements[1]);
        $this->assertLessThan(5 * $reads[0], $reads[1], json_encode($reads));
    }

    /**
     * Like Chrome, what overflows a box of a fixed height in a float that the columns break goes on at its own breaks: the
     * columns cut each such box once for each height tried, whose number does not grow with the boxes, and each cut reads
     * the lines near it, so n such boxes, cut in every column, lay the flow out a bounded number of times and read about as
     * many boxes at each layout as n boxes that do not overflow, not n² of them.
     */
    #[DataProvider('provideOverflowColumns')]
    public function testWhatOverflowsBoxesOfAFixedHeightInAFloatIsCutInLinearTime(array $style)
    {
        $placements = $reads = [];
        foreach ([16, 64] as $count) {
            [$placed, $read] = $this->overflowingBoxes($count, $style, true);
            $this->assertLessThan(2 * $this->overflowingBoxes($count, $style, false)[1], $read / $placed);
            $placements[] = $placed;
            $reads[] = $read / $placed;
        }

        $this->assertLessThanOrEqual(5, max($placements));
        // Linear would be 4 times as many, n log n 4.8
        $this->assertLessThan(5 * $reads[0], $reads[1], json_encode($reads));
    }

    /**
     * Like ColumnGeometry::partition(), each column that what overflows such boxes goes on in past those of a fixed height
     * holds at least one of its breaks, however small that height: as many columns as their lines at most, and no more
     * however many times the cuts of those columns push it further.
     */
    #[TestWith(['0'])]
    #[TestWith(['0.0001px'])]
    public function testTheColumnsThatWhatOverflowsBoxesOfAFixedHeightGoesOnInAreAsManyAsItsBreaksAtMost(string $height)
    {
        $this->assertLessThanOrEqual(4 * 50, $this->overflowingBoxes(50, ['column-count' => '2', 'column-fill' => 'auto', 'height' => $height], true)[2]);
    }

    public static function provideOverflowColumns(): iterable
    {
        yield 'balanced, in a column for every two boxes' => [[]];
        yield 'overflowing a height' => [['column-count' => '2', 'column-fill' => 'auto', 'height' => '36px']];
    }

    public static function provideColumns(): iterable
    {
        yield 'balanced' => [['column-count' => '2'], 2];
        yield 'overflowing a height' => [['column-count' => '2', 'column-fill' => 'auto', 'height' => '36px'], 0];
        yield 'in a float overflowing a height' => [['column-count' => '2', 'column-fill' => 'auto', 'height' => '36px'], 0, true];
    }

    /**
     * Lays out one paragraph of lines, each with a word and a forced break, in columns.
     *
     * @return array{int, int} How many times the layout read a box, and how many columns it made
     */
    private function columns(int $lines, array $style, bool $float = false): array
    {
        $children = [];
        for ($line = 0; $line < $lines; ++$line) {
            $children[] = new Fragment(null, new Rect(0.0, 18.0 * $line, 8.0, 18.0), [], 'w');
            $children[] = new Fragment(null, new Rect(8.0, 18.0 * $line, 0.0, 18.0), ['display' => 'line-break']);
        }
        $paragraph = new Fragment(null, new Rect(0.0, 0.0, 120.0, 18.0 * $lines), ['display' => 'block'], null, $children);
        if ($float) {
            $paragraph = new Fragment(\Dom\HTMLDocument::createEmpty()->createElement('div'), new Rect(0.0, 0.0, 120.0, 18.0 * $lines), ['display' => 'block', 'float' => 'left'], null, [$paragraph]);
        }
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
        $height = 'auto' === ($style['height'] ?? 'auto') ? null : 36.0;
        $fragments = $layout->columns($host, [new Box(null, 'block', ['height' => '1px'], [new Box(null, 'inline', [], [], 'w')])], 0.0, 0.0, 240.0, $height ?? 0.0, $height ?? 0.0, null === $height, $style, $font, 0.0, $layout->columnSpecification($style, 240.0, $font));

        return [$reads, \count(array_filter($fragments[0], static fn (Fragment $column): bool => [] !== $column->children))];
    }

    /**
     * Lays out a float of boxes one line tall, each holding four lines, in columns: with a fixed height, what overflows them
     * goes on at its own breaks.
     *
     * @return array{int, int} How many times the flow was laid out, and how many times the layout read a box
     */
    private function overflowingBoxes(int $count, array $style, bool $fixed): array
    {
        $document = \Dom\HTMLDocument::createEmpty();
        $boxes = [];
        for ($box = 0; $box < $count; ++$box) {
            $lines = [];
            foreach ([0, 1, 2, 3] as $line) {
                $lines[] = new Fragment(null, new Rect(0.0, 36.0 * $box + 18.0 * $line, 8.0, 18.0), [], 'w');
                $lines[] = new Fragment(null, new Rect(8.0, 36.0 * $box + 18.0 * $line, 0.0, 18.0), ['display' => 'line-break']);
            }
            $paragraph = new Fragment(null, new Rect(0.0, 36.0 * $box, 40.0, 72.0), ['display' => 'block'], null, $lines);
            $boxes[] = new Fragment($document->createElement('div'), new Rect(0.0, 36.0 * $box, 40.0, 18.0), ['display' => 'block', 'margin-bottom' => '18px'] + ($fixed ? ['height' => '18px'] : []), null, [$paragraph]);
        }
        $float = new Fragment($document->createElement('div'), new Rect(0.0, 0.0, 40.0, 36.0 * $count), ['display' => 'block', 'float' => 'left'], null, $boxes);
        $flow = new Fragment(null, new Rect(0.0, 0.0, 120.0, 36.0 * $count), [], null, [new Fragment(null, new Rect(0.0, 0.0, 120.0, 18.0), ['display' => 'block'], null, [$float, new Fragment(null, new Rect(40.0, 0.0, 8.0, 18.0), [], 'w')])]);
        $placed = $read = 0;
        $host = $this->createStub(FormattingContextHostInterface::class);
        $host->method('place')->willReturnCallback(static function () use ($flow, &$placed): Fragment {
            ++$placed;

            return $flow;
        });
        $host->method('translate')->willReturnArgument(0);
        $host->method('copiedBox')->willReturnArgument(1);
        $host->method('isPositioned')->willReturnCallback(static function () use (&$read): bool {
            ++$read;

            return false;
        });
        $font = new FontStyle('monospace', 16, 18);
        $layout = new MulticolLayout(new LayoutUnits(new MonospaceTextMeasurer(), null, [], null, false), null, 'light');
        $style = ['column-count' => (string) ($count / 2), 'column-gap' => '0', 'font' => '16px/18px monospace'] + $style;
        $height = 'auto' === ($style['height'] ?? 'auto') ? null : (float) $style['height'];
        $fragments = $layout->columns($host, [new Box(null, 'block', [], [new Box(null, 'inline', [], [], 'w')])], 0.0, 0.0, 240.0, $height ?? 0.0, $height ?? 0.0, null === $height, $style, $font, 0.0, $layout->columnSpecification($style, 240.0, $font));

        return [$placed, $read, \count($fragments[0])];
    }
}
