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
use Symfony\Component\HtmlRenderer\Css\FloatShapeParser;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\FloatShapeGeometry;
use Symfony\Component\HtmlRenderer\Layout\FlowGeometry;

final class ZeroHeightRadialBandTest extends TestCase
{
    #[DataProvider('shapes')]
    public function testPointBandsMatchTheRecordedChromeExclusion(string $css, float $left)
    {
        $bounds = new Rect(0, 0, 96, 96);
        $shape = FloatShapeGeometry::resolve(FloatShapeParser::parse($css), $bounds, static fn (string $value, float $base, bool $vertical): float => (float) $value, 0.0);
        $floats = [['side' => 'left', 'bounds' => $bounds, 'shape' => $shape, 'shape-gap' => 0.0, 'shape-quantize' => static fn (float $value): float => $value]];
        $this->assertEqualsWithDelta($left, FlowGeometry::interval($floats, 0, 24, 192, 0, true)[0], 0.03125);
        $this->assertSame([0.0, 192.0], FlowGeometry::interval($floats, 0, -1, 192, 0, true));
        $this->assertSame([0.0, 192.0], FlowGeometry::interval($floats, 0, 96, 192, 0, true));
    }

    public static function shapes(): iterable
    {
        yield ['circle(48px at 0 48px)', 41.5625];
        yield ['ellipse(24px 48px at 0 48px)', 20.78125];
        yield ['inset(0)', 96.0];
    }
}
