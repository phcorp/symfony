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
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Layout\GridGeometry;

final class GridPlacementBoundsTest extends TestCase
{
    #[DataProvider('provideOutsideTrackLimits')]
    public function testResolvedPlacementsOutsideTheSharedTrackLimitAreRejected(int $row, int $column, bool $columnFlow)
    {
        $this->expectException(\LengthException::class);
        $this->expectExceptionMessage('A grid cannot generate more than 1000 tracks along either axis.');
        GridGeometry::placeResolved([[$row - 1, $column - 1, 1, 1]], 1, false, $columnFlow);
    }

    public static function provideOutsideTrackLimits(): iterable
    {
        foreach ([false, true] as $columnFlow) {
            yield [\PHP_INT_MAX, 1, $columnFlow];
            yield [1, \PHP_INT_MAX, $columnFlow];
            yield [1001, 1, $columnFlow];
            yield [1, 1001, $columnFlow];
        }
    }
}
