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
    /**
     * The copies that the lines of inline boxes and the parts of boxes cut at their lines may still make: each level of
     * nested cut boxes moves the parts of the levels in it again, which keeps the coordinates of every level exact but
     * grows with the cube of the depth. Pages make fewer than one copy per 20 bytes of text; 200 levels of nested boxes
     * cut at their lines make about 920,000, and fit, while 400 would make about eight times as many, and stop.
     */
    public int $lineCopies;
    public float $imageShapeWork;
    public int $shapeFitWork;
    /**
     * The boxes of elements one pass may still place: formatting contexts measure some boxes before they place them,
     * and place some again at other sizes, but share placements so that a box is placed a few times, not once per
     * level of the boxes it is in. Pages place each element less than ten times.
     */
    public int $placements;
    /**
     * The boxes of elements that grids may still place in one pass to lay out their items again, to size their columns
     * from their rows or to place a subgrid in the rows it gets: each level of such grids nested in their items does it
     * again, which lays out the levels inside it once per level around it. Twice the elements of the document, which grids not nested in each other place
     * again once at most, and a few more.
     */
    public int $gridRelayouts;
    /** The columns probed to place the cells of tables: a few per cell, however large their spans */
    public int $tableProbes;
    /** The steps down past floats to fit a line or a box, and the empty lines left beside them before a word: one per edge of a float, not one per line beside it */
    public int $floatSteps;
    private int $passPlacements;
    private int $passGridRelayouts;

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
        $this->lineCopies = 1000000 + 32 * $textBytes;
        $this->imageShapeWork = 16777216.0;
        $this->shapeFitWork = 16777216;
        $this->placements = $this->passPlacements = 16384 + 128 * $elements;
        $this->gridRelayouts = $this->passGridRelayouts = 256 + 2 * $elements;
        $this->tableProbes = $this->floatSteps = 0;
    }

    /**
     * Starts a pass of the layout, which may place as many boxes as each other pass.
     */
    public function beginPass(): void
    {
        $this->placements = $this->passPlacements;
        $this->gridRelayouts = $this->passGridRelayouts;
    }
}
