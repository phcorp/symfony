<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Paint;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry;

final class BackgroundGeometryTest extends TestCase
{
    public function testImageSizingPreservesFractionalRatiosAndContainCover()
    {
        $this->assertSame([10.5, 5.25], BackgroundGeometry::imageSize(40, 20, 100, 100, 10.5, null));
        $this->assertSame([100.0, 50.0], BackgroundGeometry::imageSize(40, 20, 100, 100, null, null, 'contain'));
        $this->assertSame([200.0, 100.0], BackgroundGeometry::imageSize(40, 20, 100, 100, null, null, 'cover'));
        $this->assertSame([40.0, 20.0], BackgroundGeometry::imageSize(40, 20, 100, 100, null, null));
    }

    public function testRepeatSupportsNegativeCoordinatesWithoutEnumeratingTiles()
    {
        $axis = BackgroundGeometry::axis(1.5, 1000000.0, 2.5, ['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false], 'repeat');
        $this->assertEqualsWithDelta(1.0, BackgroundGeometry::sampleAxis($axis, 0.0), 1e-10);
        $this->assertEqualsWithDelta(1.0, BackgroundGeometry::sampleAxis($axis, 1000000.0), 1e-10);
        $this->assertCount(4, $axis);
    }

    public function testSpaceUsesWholeTilesAndRoundPreservesTheCompleteArea()
    {
        $start = ['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false];
        $space = BackgroundGeometry::axis(0, 10, 3, $start, 'space');
        $this->assertSame(3, $space['count']);
        $this->assertNull(BackgroundGeometry::sampleAxis($space, 3.25));
        $this->assertEqualsWithDelta(0.5, BackgroundGeometry::sampleAxis($space, 4), 1e-10);
        $this->assertSame(0.0, BackgroundGeometry::sampleAxis($space, 10));
        $round = BackgroundGeometry::axis(0, 10, 3, $start, 'round');
        $this->assertEqualsWithDelta(10 / 3, $round['size'], 1e-10);
        $this->assertEqualsWithDelta(0.0, BackgroundGeometry::sampleAxis($round, 10), 1e-10);
        $single = BackgroundGeometry::axis(0, 5, 4, ['percent' => 100.0, 'offset' => 0.0, 'fromEnd' => false], 'space');
        $this->assertNull(BackgroundGeometry::sampleAxis($single, 0));
        $this->assertSame(0.0, BackgroundGeometry::sampleAxis($single, 1));
    }

    public function testSpacePatternRepeatsOutsideItsPositioningArea()
    {
        $axis = BackgroundGeometry::axis(0, 10, 3, ['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false], 'space');
        $this->assertSame(2.0, BackgroundGeometry::sampleAxis($axis, -1));
        $this->assertSame(0.0, BackgroundGeometry::sampleAxis($axis, 10));
        $this->assertNull(BackgroundGeometry::sampleAxis($axis, 13.25));
    }
}
