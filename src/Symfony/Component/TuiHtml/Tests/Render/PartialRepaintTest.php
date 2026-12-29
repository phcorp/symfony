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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;

final class PartialRepaintTest extends TestCase
{
    public function testOnlyTheRowsOfTheChangedOperationsArePaintedAgain()
    {
        $renderer = new DisplayListRenderer();
        $before = self::rows(\array_map(static fn (int $row): string => 'Row '.$row, range(0, 19)));
        $after = self::rows(\array_map(static fn (int $row): string => 3 === $row ? 'Changed' : 'Row '.$row, range(0, 19)));
        $previous = $renderer->render($before, 20, 24);
        $painted = $renderer->getPaintedRows();
        // A row far from the change keeps whatever it had
        $previous[15] = 'kept';

        $lines = $renderer->renderChanged($before, $previous, $painted, $after, 20, 24);

        $this->assertSame('kept', $lines[15]);
        $this->assertSame($painted, $renderer->getPaintedRows());
        $fresh = (new DisplayListRenderer())->render($after, 20, 24);
        unset($lines[15], $fresh[15]);
        $this->assertSame($fresh, $lines);
    }

    public function testBordersAroundTheChangedRowsJoinLikeInAWholePaint()
    {
        $boxes = static fn (string $text): DisplayList => new DisplayList([
            ['type' => 'border', 'x' => 0.0, 'y' => 0.0, 'width' => 160.0, 'height' => 112.0, 'color' => '#ff0000', 'thickness' => [1.0, 1.0, 1.0, 1.0], 'style' => ['solid', 'solid', 'solid', 'solid']],
            ['type' => 'border', 'x' => 0.0, 'y' => 96.0, 'width' => 80.0, 'height' => 96.0, 'color' => '#0000ff', 'thickness' => [1.0, 1.0, 1.0, 1.0], 'style' => ['solid', 'solid', 'solid', 'solid']],
            ['type' => 'text', 'x' => 16.0, 'y' => 112.0, 'width' => 48.0, 'height' => 16.0, 'text' => $text, 'color' => '#ffffff'],
            ...\array_map(static fn (int $row): array => ['type' => 'text', 'x' => 96.0, 'y' => 16.0 * $row, 'width' => 32.0, 'height' => 16.0, 'text' => 'r'.$row, 'color' => '#ffffff'], range(12, 22)),
        ]);
        $renderer = new DisplayListRenderer();
        $previous = $renderer->render($boxes('old'), 20, 30);

        $this->assertSame((new DisplayListRenderer())->render($boxes('new'), 20, 30), $renderer->renderChanged($boxes('old'), $previous, $renderer->getPaintedRows(), $boxes('new'), 20, 30));
    }

    #[DataProvider('provideScrollbars')]
    public function testAScrollbarKeepsTheRepaintToTheChangedRows(float $thumbBefore, float $thumbAfter, string $textAfter)
    {
        $list = static fn (float $thumb, string $text): DisplayList => new DisplayList([
            ...self::rows(\array_map(static fn (int $row): string => 3 === $row ? $text : 'Row '.$row, range(0, 19)))->getOperations(),
            ['type' => 'scrollbar', 'axis' => 'y', 'track' => ['x' => 152.0, 'y' => 32.0, 'width' => 8.0, 'height' => 96.0], 'thumb' => ['x' => 152.0, 'y' => $thumb, 'width' => 8.0, 'height' => 32.0], 'thin' => false, 'thumb-color' => null, 'track-color' => null],
        ]);
        $renderer = new DisplayListRenderer();
        $previous = $renderer->render($list($thumbBefore, 'Row 3'), 20, 24);
        $previous[15] = 'kept';

        $lines = $renderer->renderChanged($list($thumbBefore, 'Row 3'), $previous, $renderer->getPaintedRows(), $list($thumbAfter, $textAfter), 20, 24);

        $this->assertIsArray($lines);
        $this->assertSame('kept', $lines[15]);
        $fresh = (new DisplayListRenderer())->render($list($thumbAfter, $textAfter), 20, 24);
        unset($lines[15], $fresh[15]);
        $this->assertSame($fresh, $lines);
    }

    public static function provideScrollbars(): iterable
    {
        yield 'an unchanged scrollbar beside changed text' => [32.0, 32.0, 'Changed'];
        yield 'a moved thumb' => [32.0, 80.0, 'Row 3'];
    }

    #[DataProvider('provideStackedBoxes')]
    public function testABorderJoinedFromBelowIsPaintedAgain(bool $before, bool $after)
    {
        $boxes = static fn (bool $below): DisplayList => new DisplayList([
            ['type' => 'border', 'x' => 0.0, 'y' => 0.0, 'width' => 160.0, 'height' => 80.0, 'color' => '#ff0000', 'thickness' => [1.0, 1.0, 1.0, 1.0], 'style' => ['solid', 'solid', 'solid', 'solid']],
            ...($below ? [['type' => 'border', 'x' => 0.0, 'y' => 80.0, 'width' => 160.0, 'height' => 48.0, 'color' => '#ff0000', 'thickness' => 1.0, 'style' => 'solid', 'sides' => ['top' => ['thickness' => 0.0, 'color' => '#ff0000', 'style' => 'none'], 'right' => $side = ['thickness' => 1.0, 'color' => '#ff0000', 'style' => 'solid'], 'bottom' => $side, 'left' => $side]]] : []),
            ...\array_map(static fn (int $row): array => ['type' => 'text', 'x' => 200.0, 'y' => 16.0 * $row, 'width' => 32.0, 'height' => 16.0, 'text' => 'r'.$row, 'color' => '#ffffff'], range(0, 19)),
        ]);
        $renderer = new DisplayListRenderer();
        $previous = $renderer->render($boxes($before), 30, 24);

        $this->assertSame((new DisplayListRenderer())->render($boxes($after), 30, 24), $renderer->renderChanged($boxes($before), $previous, $renderer->getPaintedRows(), $boxes($after), 30, 24));
    }

    public static function provideStackedBoxes(): iterable
    {
        yield 'a box appears below' => [false, true];
        yield 'a box disappears from below' => [true, false];
    }

    #[DataProvider('provideListsPaintedWhole')]
    public function testListsWhoseChangesCannotBeKeptToSomeRowsArePaintedWhole(array $extra, array $changedRows, int $rows)
    {
        $list = static fn (string $text): DisplayList => new DisplayList([...self::rows(\array_map(static fn (int $row): string => \in_array($row, $changedRows, true) ? $text : 'Row '.$row, range(0, 19)))->getOperations(), ...$extra]);
        $renderer = new DisplayListRenderer();
        $previous = $renderer->render($list('old'), 20, $rows);

        $this->assertNull($renderer->renderChanged($list('old'), $previous, $renderer->getPaintedRows(), $list('new'), 20, $rows));
    }

    public static function provideListsPaintedWhole(): iterable
    {
        yield 'a shadow paints around its box' => [[['type' => 'box-shadow', 'x' => 0.0, 'y' => 0.0, 'width' => 80.0, 'height' => 32.0, 'color' => '#ff0000', 'inset' => false, 'layers' => [['x' => 0.0, 'y' => 8.0, 'blur' => 8.0, 'spread' => 0.0, 'color' => '#ff0000']]]], [3], 24];
        yield 'an image spans rows' => [[['type' => 'image', 'x' => 0.0, 'y' => 0.0, 'width' => 16.0, 'height' => 32.0, 'color' => '#000000', 'data' => '', 'mime-type' => 'image/png']], [3], 24];
        yield 'the last painted row decides the height' => [[], [19], 24];
        yield 'most of the rows change' => [[], [2, 16], 24];
    }

    public function testAChangedClipPaintsTheWholeList()
    {
        $list = static fn (float $width): DisplayList => new DisplayList([
            // A clip of the columns only reaches every row
            ['type' => 'push-clip', 'x' => 0.0, 'y' => 0.0, 'width' => $width, 'height' => 16.0, 'clip-y' => false],
            ...self::rows(\array_map(static fn (int $row): string => 'Row '.$row, range(0, 19)))->getOperations(),
            ['type' => 'pop-clip'],
        ]);
        $renderer = new DisplayListRenderer();
        $previous = $renderer->render($list(80.0), 20, 24);

        $this->assertNull($renderer->renderChanged($list(80.0), $previous, $renderer->getPaintedRows(), $list(40.0), 20, 24));
    }

    #[DataProvider('provideEmptyOperations')]
    public function testAnEmptyOperationIsPaintedInTheRowItStartsIn(float $y)
    {
        $list = static fn (string $text): DisplayList => new DisplayList([
            ...self::rows(\array_map(static fn (int $row): string => 'Row '.$row, range(0, 19)))->getOperations(),
            ['type' => 'text', 'x' => 120.0, 'y' => $y, 'width' => 16.0, 'height' => 0.0, 'text' => $text, 'color' => '#ffffff'],
        ]);
        $renderer = new DisplayListRenderer();
        $previous = $renderer->render($list('ab'), 20, 24);

        $this->assertSame((new DisplayListRenderer())->render($list('cd'), 20, 24), $renderer->renderChanged($list('ab'), $previous, $renderer->getPaintedRows(), $list('cd'), 20, 24));
    }

    #[DataProvider('provideEmptyOperations')]
    public function testAnEmptyOperationInAClipIsPainted(float $y)
    {
        $lines = (new DisplayListRenderer())->render(new DisplayList([
            ['type' => 'push-clip', 'x' => 0.0, 'y' => 48.0, 'width' => 160.0, 'height' => 16.0],
            ['type' => 'text', 'x' => 0.0, 'y' => $y, 'width' => 16.0, 'height' => 0.0, 'text' => 'ab', 'color' => '#ffffff'],
            ['type' => 'pop-clip'],
        ]), 20, 6);

        $this->assertStringContainsString('ab', $lines[3]);
    }

    public static function provideEmptyOperations(): iterable
    {
        yield 'at the top of a row' => [48.0];
        // Text starts in the row its top rounds to
        yield 'just above a row' => [48.0 - 1e-14];
    }

    /** @param list<string> $texts */
    private static function rows(array $texts): DisplayList
    {
        return new DisplayList(\array_map(static fn (int $row, string $text): array => ['type' => 'text', 'x' => 0.0, 'y' => 16.0 * $row, 'width' => 8.0 * \strlen($text), 'height' => 16.0, 'text' => $text, 'color' => '#ffffff'], array_keys($texts), $texts));
    }
}
