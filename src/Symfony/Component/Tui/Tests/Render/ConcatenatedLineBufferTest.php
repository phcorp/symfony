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
use Symfony\Component\Tui\Exception\OutOfBoundsException;
use Symfony\Component\Tui\Render\ArrayLineBuffer;
use Symfony\Component\Tui\Render\ConcatenatedLineBuffer;

class ConcatenatedLineBufferTest extends TestCase
{
    public function testGetLineThrowsOnOutOfBoundsIndex()
    {
        $this->expectException(OutOfBoundsException::class);

        new ConcatenatedLineBuffer([new ArrayLineBuffer(['A'])])->getLine(1);
    }

    public function testItsLinesAreThoseOfItsBuffersInOrder()
    {
        $lines = new ConcatenatedLineBuffer([new ArrayLineBuffer(['a', 'b']), new ArrayLineBuffer([]), new ConcatenatedLineBuffer([new ArrayLineBuffer(['c']), new ArrayLineBuffer(['d', 'e'])])]);
        $this->assertSame(['a', 'b', 'c', 'd', 'e'], iterator_to_array($lines));
        $this->assertSame(['b', 'c', 'd'], $lines->slice(1, 3));
        $this->assertSame(['e'], $lines->slice(4, 9));
        $this->assertSame([], $lines->slice(5, 1));
    }

    public function testTheBuffersJoinedInOneJoinedAtOnceDoNotKeepTheirLinesToo()
    {
        $lines = new ArrayLineBuffer(\array_map(static fn (int $i): string => "line $i", range(1, 50000)));
        for ($depth = 0; $depth < 10; ++$depth) {
            $lines = new ConcatenatedLineBuffer([$lines, new ArrayLineBuffer(['more'])]);
        }
        $before = memory_get_usage();
        $all = $lines->toArray();

        $this->assertCount(50010, $all);
        $this->assertSame($all, $lines->toArray());
        // The lines of the outer buffer kept, about 1 MB, not those of each buffer in it too: 10 MB
        $this->assertLessThan(3000000, memory_get_usage() - $before);
    }

    public function testSliceThrowsOnNegativeLength()
    {
        $this->expectException(OutOfBoundsException::class);

        new ConcatenatedLineBuffer([new ArrayLineBuffer(['A'])])->slice(0, -1);
    }

    public function testSliceThrowsOnNegativeOffset()
    {
        $this->expectException(OutOfBoundsException::class);

        new ConcatenatedLineBuffer([new ArrayLineBuffer(['A'])])->slice(-1, 1);
    }

    public function testSliceReturnsRowsAcrossBuffers()
    {
        $buffer = new ConcatenatedLineBuffer([new ArrayLineBuffer(['A1', 'A2']), new ArrayLineBuffer(['B1']), new ArrayLineBuffer(['C1', 'C2', 'C3'])]);

        $this->assertSame(['A2', 'B1', 'C1'], $buffer->slice(1, 3));
        $this->assertSame(['A1', 'A2', 'B1', 'C1', 'C2', 'C3'], $buffer->toArray());
    }

    public function testSliceStartsAtTheBoundaryOfABuffer()
    {
        $buffer = new ConcatenatedLineBuffer([new ArrayLineBuffer(['A1', 'A2']), new ArrayLineBuffer(['B1', 'B2']), new ArrayLineBuffer(['C1'])]);

        $this->assertSame(['B1', 'B2', 'C1'], $buffer->slice(2, 3));
        $this->assertSame(['C1'], $buffer->slice(4, 1));
        $this->assertSame(['A1', 'A2', 'B1', 'B2', 'C1'], [$buffer->getLine(0), $buffer->getLine(1), $buffer->getLine(2), $buffer->getLine(3), $buffer->getLine(4)]);
    }

    public function testSliceIsClippedToTheLastRow()
    {
        $buffer = new ConcatenatedLineBuffer([new ArrayLineBuffer(['A1']), new ArrayLineBuffer(['B1'])]);

        $this->assertSame(['B1'], $buffer->slice(1, 10));
        $this->assertSame([], $buffer->slice(2, 1));
        $this->assertSame([], $buffer->slice(1, 0));
    }

    public function testEmptyBuffersTakeNoRow()
    {
        $buffer = new ConcatenatedLineBuffer([new ArrayLineBuffer([]), new ArrayLineBuffer(['A1']), new ArrayLineBuffer([]), new ArrayLineBuffer(['B1']), new ArrayLineBuffer([])]);

        $this->assertSame(2, $buffer->count());
        $this->assertSame(['A1', 'B1'], $buffer->toArray());
        $this->assertSame(['B1'], $buffer->slice(1, 1));
        $this->assertSame([], (new ConcatenatedLineBuffer([]))->slice(0, 1));
    }

    public function testSliceDoesNotCountTheBuffersBeforeItsFirstRow()
    {
        $buffers = [];
        for ($i = 0; $i < 100; ++$i) {
            $buffers[] = new CountingLineBuffer(1);
        }
        $buffer = new ConcatenatedLineBuffer($buffers);

        $this->assertCount(1, $buffer->slice(99, 1));
        $this->assertCount(1, $buffer->slice(49, 1));
        $this->assertSame(1, $buffers[0]->getCountCalls());
        $this->assertSame(1, $buffers[50]->getCountCalls());
    }
}
