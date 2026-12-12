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
use Symfony\Component\TuiHtml\Render\CellBuffer;

final class CellBufferCoverageTest extends TestCase
{
    public function testTintAndAnsiWritesComposeAlphaWithoutChangingColors()
    {
        $buffer = new CellBuffer(4, 1, true, true);
        $buffer->setDrawAlpha(.5);
        $buffer->tint(0, 0, 1, '48;2;128;128;128');
        $buffer->writeAnsiLines(["\x1b[38;2;255;255;255m界e\u{301}"], 0, 1);
        self::assertSame([.5, .5, .5], array_column(iterator_to_array($buffer->getCoveredCells()), 'alpha'));
        $buffer->tint(0, 0, 1, '48;2;192;192;192');
        self::assertSame(.75, iterator_to_array($buffer->getCoveredCells())[0]['alpha']);
    }

    public function testCoverageGroupsApplyOpacityAfterOverlappingPaints()
    {
        $buffer = new CellBuffer(1, 1, true, true);
        $buffer->beginCoverageGroup();
        $buffer->writeAnsiLines(['X'], 0);
        $buffer->writeAnsiLines(['Y'], 0);
        $buffer->endCoverageGroup(.5);
        self::assertSame(.5, iterator_to_array($buffer->getCoveredCells())[0]['alpha']);
        $buffer->beginCoverageGroup();
        $buffer->writeAnsiLines(['Z'], 0);
        $buffer->endCoverageGroup(.5);
        self::assertSame(.75, iterator_to_array($buffer->getCoveredCells())[0]['alpha']);
    }

    public function testRawSourceCopyRetainsCoverageAndProtocolBytes()
    {
        $source = new CellBuffer(6, 2, true, true);
        $source->setDrawAlpha(.5);
        $source->writeAnsiLines(["\x1b]8;;https://example.test\x1b\\\x1b[4;38;2;12;34;56m界e\u{301}\x1b]8;;\x1b\\"], 0);
        $source->writeScaledText('A', 2, 0, 4);
        $target = new CellBuffer(6, 2, true, true);
        $target->setDrawAlpha(0);
        $target->writeAnsiLines($source->toLines(), 0);
        $target->writeScaledText('A', 2, 0, 4);
        $target->copyCoverage($source, 0, 0, 6, .5);
        self::assertSame($source->toLines(), $target->toLines());
        self::assertSame([.25, .25, .25, .25], array_column(iterator_to_array($target->getCoveredCells()), 'alpha'));
    }

    public function testExplicitDefaultBackgroundSurvivesGlyphsScaledReservationsAndCopies()
    {
        $plain = new CellBuffer(2, 2, true, true);
        $plain->writeAnsiLines(['A'], 0, 0, true);
        self::assertFalse(iterator_to_array($plain->getCoveredCells())[0]['background-covered']);
        $source = new CellBuffer(2, 2, true, true);
        $source->writeAnsiLines(['  ', '  ']);
        $source->writeScaledText('A', 2, 0, 0);
        self::assertSame([true, true, true, true], array_column(iterator_to_array($source->getCoveredCells()), 'background-covered'));
        $target = new CellBuffer(2, 2, true, true);
        $target->copyCoverage($source, 0, 0, 2);
        self::assertSame([true, true], array_column(iterator_to_array($target->getCoveredCells()), 'background-covered'));
    }

    public function testZeroAlphaDoesNotIntroduceCoverageOrCopiedBackgroundOwnership()
    {
        $source = new CellBuffer(1, 1, true, true);
        $source->setDrawAlpha(0);
        $source->writeAnsiLines([' ']);
        self::assertSame([], iterator_to_array($source->getCoveredCells()));
        $source->setDrawAlpha(1);
        $source->writeAnsiLines([' ']);
        $target = new CellBuffer(1, 1, true, true);
        $target->copyCoverage($source, 0, 0, 1, 0);
        self::assertSame([], iterator_to_array($target->getCoveredCells()));
    }
}
