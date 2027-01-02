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
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;

final class CacheGeometryPrecisionTest extends TestCase
{
    public function testReusedBoxesKeepDistinctContainingBlockMarginMetricsAtLowPrecision()
    {
        $precision = \ini_get('serialize_precision');
        ini_set('serialize_precision', '3');
        try {
            $shared = new Box(null, 'block', ['margin-top' => '10%', 'height' => '1px', 'width' => '1px']);
            // Both widths are 100 at this precision; their 10% stays apart in layout units of 1/64 pixel
            $root = new Box(null, 'block', ['width' => '200px'], [new Box(null, 'block', ['width' => '100.15625px', 'overflow' => 'hidden'], [$shared]), new Box(null, 'block', ['width' => '100.3125px', 'overflow' => 'hidden'], [$shared])]);
            $layout = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($root, 200, 200);
            $first = $layout->children[0];
            $second = $layout->children[1];
            $this->assertEqualsWithDelta(10.015625, $first->children[0]->bounds->y - $first->bounds->y, 1.0E-10);
            $this->assertEqualsWithDelta(10.03125, $second->children[0]->bounds->y - $second->bounds->y, 1.0E-10);
        } finally {
            ini_set('serialize_precision', $precision);
        }
    }
}
