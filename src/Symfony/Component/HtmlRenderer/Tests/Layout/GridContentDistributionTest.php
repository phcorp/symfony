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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\Layout\RemainderAllocation;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class GridContentDistributionTest extends TestCase
{
    public function testTheFreeSpaceOfTheTracksFollowsTheUnitsOfTheMetrics()
    {
        // Chrome: centered at 116px and 164px, evenly at 53.328125px and 146.65625px (shares truncated to layout units); in whole 8px units here
        foreach ([[null, 'center', 320, [116.0, 164.0]], [null, 'space-evenly', 240, [53.328125, 146.65625]], [new GridUnitMetrics(), 'center', 320, [112.0, 160.0]], [new GridUnitMetrics(), 'space-evenly', 240, [56.0, 152.0]], [new GridUnitMetrics(), 'end', 320, [232.0, 280.0]]] as [$metrics, $justify, $width, $expected]) {
            $gap = 'space-evenly' === $justify ? 0 : 8;
            $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><div style="display:grid;grid-template-columns:40px 40px;column-gap:'.$gap.'px;justify-content:'.$justify.';width:'.$width.'px"><p id="a" style="margin:0">a</p><p id="b" style="margin:0">x</p></div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(400, 100, null, null, $metrics, null, [], ''));
            $x = static fn (string $id): float => $result->getBounds($document->getElementById($id))[0]->x;
            $this->assertEqualsWithDelta($expected, [$x('a'), $x('b')], 1e-9, $justify);
        }
    }

    public function testTheFreeSpaceOfTheRowsFollowsTheUnitsOfTheMetrics()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><div style="display:grid;grid-template-rows:16px;align-content:center;height:56px"><p id="a" style="margin:0;line-height:16px;font-size:8px">a</p></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(400, 100, null, null, new GridUnitMetrics(), null, [], ''));
        $this->assertSame(16.0, $result->getBounds($document->getElementById('a'))[0]->y, 'Chrome: 20px, its 40px of free space shared; here in 16px rows, the odd one after.');
    }
}

final class GridUnitMetrics implements LayoutMetricsInterface
{
    public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
    {
        return $resolved;
    }

    public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
    {
        return $length;
    }

    public function outsideMarkerGutter(float $naturalGroupWidth): float
    {
        return 0.0;
    }

    public function scrollbarThickness(bool $vertical, bool $thin = false): float
    {
        return 0.0;
    }

    public function distribute(array $lengths, bool $vertical): array
    {
        $unit = $vertical ? 16.0 : 8.0;

        return \array_map(static fn (int $units): float => $units * $unit, RemainderAllocation::round(\array_map(static fn (float $length): float => $length / $unit, $lengths)));
    }
}
