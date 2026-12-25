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
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FloatMarginBoxTest extends TestCase
{
    public function testPercentageFloatsKeepTheWholeUnitsOfTheirMarginBoxes()
    {
        $bounds = $this->bounds('<div style="width:58px"><div id="a" style="float:left;width:20%;height:1px"></div><div id="b" style="float:left;width:70%;margin:0 5%;height:1px"></div></div>', new FloorFloatMarginBoxMetrics());

        // Rounded one by one, 20% + 5% + 70% + 5% of 58 would take 12 + 3 + 41 + 3 = 59
        $this->assertSame([[0.0, 0.0, 12.0], [15.0, 0.0, 41.0]], $bounds);
    }

    public function testAFloatThatDoesNotFitNarrowsToTheWholeUnitsOfItsSpecifiedWidth()
    {
        // 35% + 65% of 10 rounded one by one would take 4 + 7
        $this->assertSame([[0.0, 0.0, 4.0], [4.0, 0.0, 6.0]], $this->bounds('<div style="width:10px"><div id="a" style="float:left;width:35%;height:1px"></div><div id="b" style="float:left;width:65%;height:1px"></div></div>', new FloorFloatMarginBoxMetrics()));
    }

    public function testContentKeepsTheMinimumWidthItNeeds()
    {
        $bounds = $this->bounds('<div style="width:10px;font:2px/1px monospace"><div id="a" style="float:left;width:35%;height:1px"></div><div id="b" style="float:left;width:65%">xxxxxxxx</div></div>', new FloorFloatMarginBoxMetrics());

        // Its words need more than the 6 that would fit beside the first float
        $this->assertSame([0.0, 1.0, 7.0], $bounds[1]);
    }

    public function testLengthsWithoutPercentagesAreLeftToTheirOwnConstraints()
    {
        $metrics = new FloorFloatMarginBoxMetrics();
        (new HtmlRenderer())->createSession('<div style="width:58px"><div style="float:left;width:11.6px;height:1px"></div><div style="float:right;width:40.6px;margin:0 2.9px;height:1px"></div></div>', new RenderingContext(100, 10, null, null, $metrics, null, [], ''))->render();

        $this->assertNotContains('float-margin-box', $metrics->properties);
    }

    /**
     * @return list<array{float, float, float}>
     */
    private function bounds(string $html, FloorFloatMarginBoxMetrics $metrics): array
    {
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(100, 10, null, null, $metrics, null, [], ''));
        $result = $session->render();
        $bounds = [];
        foreach (['a', 'b'] as $id) {
            $box = $result->getBounds($session->getDocument()->getElementById($id))[0];
            $bounds[] = [$box->x, $box->y, $box->width];
        }

        return $bounds;
    }
}

class FloorFloatMarginBoxMetrics implements LayoutMetricsInterface
{
    public array $properties = [];

    public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
    {
        return $resolved;
    }

    public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
    {
        $this->properties[] = $property;

        return 'float-margin-box' === $property ? floor($length) : round($length);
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
        return $lengths;
    }
}
