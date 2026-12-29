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

use Symfony\Component\HtmlRenderer\Geometry\Rect;

/**
 * Keeps the last placements of unchanged blocks from one layout to the next.
 *
 * @internal
 */
final class PlacementReuse
{
    /** @var list<mixed>|null The viewport and root font the placements were computed for */
    private ?array $scope = null;
    /** @var \WeakMap<\Dom\Element, list<array{Box, array, Fragment, float}>> */
    public \WeakMap $placements;
    /** @var \WeakMap<Fragment, array{array, Fragment, bool}> The positioned fragments of reused placements and what they were positioned in */
    public \WeakMap $positions;
    /** @var \WeakMap<Fragment, array<int, Rect>> The overflow bounds of positioned fragments of reused placements, by fixed-position containment */
    public \WeakMap $overflows;
    /** @var \WeakMap<Box, array<string, array>> The collapsed margins of boxes, by width and font */
    public \WeakMap $margins;
    /** @var \WeakMap<Box, bool> Whether the placement of a box can be reused, which depends on the box alone */
    public \WeakMap $reusable;
    /** @var \WeakMap<Box, bool> Whether a box holds tables, which depends on the box alone */
    public \WeakMap $tables;
    /** @var \WeakMap<Box, bool> Whether a box and its descendants have no part that keeps their placement, which depends on the box alone */
    public \WeakMap $shapes;
    /** The witnesses of the subtrees of boxes, which a layout whose flow could not be retained leaves to the next */
    public ?FlowWitness $witness = null;

    public function __construct()
    {
        $this->placements = new \WeakMap();
        $this->positions = new \WeakMap();
        $this->overflows = new \WeakMap();
        $this->margins = new \WeakMap();
        $this->reusable = new \WeakMap();
        $this->tables = new \WeakMap();
        $this->shapes = new \WeakMap();
    }

    /**
     * Starts a layout of the given viewport and root font: what was kept for others is dropped, except what boxes
     * alone decide.
     */
    public function begin(array $scope): void
    {
        if ($scope !== $this->scope) {
            $this->forget();
            $this->margins = new \WeakMap();
            $this->scope = $scope;
        }
    }

    /**
     * Drops the placements kept, with their positions and overflows.
     */
    public function forget(): void
    {
        $this->placements = new \WeakMap();
        $this->positions = new \WeakMap();
        $this->overflows = new \WeakMap();
    }
}
