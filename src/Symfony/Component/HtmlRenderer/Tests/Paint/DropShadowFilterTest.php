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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class DropShadowFilterTest extends TestCase
{
    public function testSourceGroupsKeepTheOrderOfSpatialAndColorFilters()
    {
        $html = '<!doctype html><div style="color:blue;filter:invert(1) drop-shadow(2px 3px .5px currentColor) sepia(1);width:10px;height:10px;background:red">X</div>';
        $result = (new HtmlRenderer())->render($html, new RenderingContext(200, 200, null, null, null, null, [], ''));
        $ops = $result->getDisplayList()->getOperations();
        $groups = array_values(array_filter($ops, static fn (array $op): bool => str_contains($op['type'], 'filter') || str_contains($op['type'], 'drop-shadow')));
        $this->assertSame(['push-filter', 'push-drop-shadow', 'push-filter', 'pop-filter', 'pop-drop-shadow', 'pop-filter'], array_column($groups, 'type'));
        $this->assertSame([['sepia', 1.0]], $groups[0]['functions']);
        $this->assertSame(['type' => 'push-drop-shadow', 'x' => 2.0, 'y' => 3.0, 'blur' => .5, 'color' => '#0000ff'], $groups[1]);
        $this->assertSame([['invert', 1.0]], $groups[2]['functions']);
        $this->assertSame($ops, json_decode(json_encode($ops, \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR));
        $this->assertSame($ops, (new HtmlRenderer())->render($html, new RenderingContext(200, 200, null, null, null, null, [], ''))->getDisplayList()->getOperations());
    }

    public function testShadowLengthsRetainTheDeclaringFontAndFractionalGeometry()
    {
        $html = '<!doctype html><div style="font-size:20px;color:green;filter:drop-shadow(.5em 1ch .125em)">A</div>';
        $ops = (new HtmlRenderer())->render($html, new RenderingContext(200, 200, null, null, null, null, [], ''))->getDisplayList()->getOperations();
        $shadow = array_values(array_filter($ops, static fn (array $op): bool => 'push-drop-shadow' === $op['type']));
        $this->assertSame([['type' => 'push-drop-shadow', 'x' => 10.0, 'y' => 10.0, 'blur' => 2.5, 'color' => '#008000']], $shadow);
    }

    public function testUsedGeometryAppliesTheDeviceLengthContractAfterComputedStyles()
    {
        $metrics = new class implements \Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface {
            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return 'px' === $unit ? $resolved * ($vertical ? 3 : 2) : $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?\Symfony\Component\HtmlRenderer\Font\FontStyle $font = null): float
            {
                return $length;
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
        $result = (new HtmlRenderer())->render('<!doctype html><div style="filter:drop-shadow(1.25px -2.5px .75px red)">X</div>', new RenderingContext(200, 200, null, null, $metrics, null, [], ''));
        $ops = $result->getDisplayList()->getOperations();
        $shadow = array_values(array_filter($ops, static fn (array $op): bool => 'push-drop-shadow' === $op['type']));
        $this->assertSame([['type' => 'push-drop-shadow', 'x' => 2.5, 'y' => -7.5, 'blur' => 1.5, 'color' => '#ff0000']], $shadow);
    }

    public function testGeometryAndColorAmountsDoNotDependOnPhpPrecision()
    {
        $precision = ini_set('precision', '3');
        try {
            $result = (new HtmlRenderer())->render('<!doctype html><div style="filter:drop-shadow(.123456789px .234567891px .345678912px red) brightness(.456789123)">X</div>', new RenderingContext(200, 200, null, null, null, null, [], ''));
            $ops = $result->getDisplayList()->getOperations();
            $drop = array_values(array_filter($ops, static fn (array $op): bool => 'push-drop-shadow' === $op['type']));
            $color = array_values(array_filter($ops, static fn (array $op): bool => 'push-filter' === $op['type']));
            $this->assertSame([['type' => 'push-drop-shadow', 'x' => .123456789, 'y' => .234567891, 'blur' => .345678912, 'color' => '#ff0000']], $drop);
            $this->assertSame([['brightness', .456789123]], $color[0]['functions']);
        } finally {
            ini_set('precision', $precision);
        }
    }
}
