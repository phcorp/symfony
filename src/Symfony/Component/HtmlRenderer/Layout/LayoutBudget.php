<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Layout;

/**
 * The work one layout may still do, shared by the engine and its formatting contexts.
 *
 * @internal
 */
final class LayoutBudget
{
    /**
     * The parts one text, or one run of a line, may be counted to need before it is cut, whatever the length of the
     * document: its characters for emphasis marks or visual order, its tab stops, the inline parts of its lines. The
     * parts counted as they are cut, like its words, are no more than its bytes and count against the document's budget.
     */
    public const RUN = 100000;

    public int $justificationFragments;
    public int $inlineFragments;
    public float $imageShapeWork;
    public int $shapeFitWork;
    /**
     * The boxes of elements one pass may still place: formatting contexts measure some boxes before they place them,
     * and place some again at other sizes, but share placements so that a box is placed a few times, not once per
     * level of the boxes it is in. Pages place each element less than ten times.
     */
    public int $placements;
    /** The columns probed to place the cells of tables: a few per cell, however large their spans */
    public int $tableProbes;
    /** The steps down past floats to fit a line or a box, and the empty lines left beside them before a word: one per edge of a float, not one per line beside it */
    public int $floatSteps;
    private int $passPlacements;

    public function __construct()
    {
        $this->reset();
    }

    /**
     * @param int $textBytes The length of the text of the document: each part of a text holds at least one of its bytes,
     *                       so a long document may be cut into as many parts as it has bytes, a few times over for the
     *                       passes that measure it again
     * @param int $elements  The number of elements of the document
     */
    public function reset(int $textBytes = 0, int $elements = 0): void
    {
        $this->justificationFragments = 100000 + 4 * $textBytes;
        $this->inlineFragments = 100000 + 4 * $textBytes;
        $this->imageShapeWork = 16777216.0;
        $this->shapeFitWork = 16777216;
        $this->placements = $this->passPlacements = 16384 + 128 * $elements;
        $this->tableProbes = $this->floatSteps = 0;
    }

    /**
     * Starts a pass of the layout, which may place as many boxes as each other pass.
     */
    public function beginPass(): void
    {
        $this->placements = $this->passPlacements;
    }
}
