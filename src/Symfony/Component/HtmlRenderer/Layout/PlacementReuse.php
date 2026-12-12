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
    public ?array $scope = null;
    /** @var \WeakMap<\Dom\Element, list<array{Box, array, Fragment}>> */
    public \WeakMap $placements;
    /** @var \WeakMap<Fragment, array{array, Fragment, bool}> The positioned fragments of reused placements and what they were positioned in */
    public \WeakMap $positions;
    /** @var \WeakMap<Fragment, array<int, Rect>> The overflow bounds of positioned fragments of reused placements, by fixed-position containment */
    public \WeakMap $overflows;
    /** @var \WeakMap<Box, array<string, array>> The collapsed margins of boxes, by width and font */
    public \WeakMap $margins;

    public function __construct()
    {
        $this->placements = new \WeakMap();
        $this->positions = new \WeakMap();
        $this->overflows = new \WeakMap();
        $this->margins = new \WeakMap();
    }
}
