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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Layout\ColumnGeometry;

final class ColumnContinuousGeometryTest extends TestCase
{
    public function testTheOptionalIntervalsPreserveDiscreteCallers()
    {
        $this->assertSame([[0.0, 16.0], [16.0, 64.0]], ColumnGeometry::partition(64.0, 2, [0.0, 16.0, 64.0]));
        $this->assertSame([[0.0, 32.0], [32.0, 64.0]], ColumnGeometry::partition(64.0, 2, [0.0, 16.0, 64.0], [], null, false, [[16.0, 64.0]]));
    }

    public function testAnIntervalEndpointCanBeTheBalancedBreak()
    {
        $this->assertSame([[0.0, 32.0], [32.0, 64.0]], ColumnGeometry::partition(64.0, 2, [0.0, 64.0], [], null, false, [[0.0, 32.0]]));
    }

    public function testForcedBreaksTakePrecedenceOverContinuousIntervals()
    {
        $this->assertSame([[0.0, 16.0], [16.0, 64.0]], ColumnGeometry::partition(64.0, 2, [0.0, 16.0, 64.0], [16.0], null, false, [[0.0, 64.0]]));
    }

    public function testFixedHeightOverflowReusesTheExistingAdditionalColumns()
    {
        $this->assertSame([[0.0, 16.0], [16.0, 32.0], [32.0, 48.0], [48.0, 64.0]], ColumnGeometry::partition(64.0, 2, [0.0, 64.0], [], 16.0, true, [[0.0, 64.0]]));
    }
}
