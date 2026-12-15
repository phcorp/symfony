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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class AbsoluteLengthTest extends TestCase
{
    public function testAbsoluteUnitsResolveToFractionalLayoutUnits()
    {
        // Chrome's sizes of .125 and .375 of each unit, truncated to its layout units of 1/64 pixel
        foreach (['px' => [.125, .375], 'pt' => [.15625, .5], 'pc' => [2.0, 6.0], 'in' => [12.0, 36.0], 'cm' => [4.71875, 14.171875], 'mm' => [.46875, 1.40625], 'q' => [.109375, .34375]] as $unit => [$width, $height]) {
            $box = new Box(null, 'block', ['width' => '.125'.$unit, 'height' => '.375'.$unit]);
            $layout = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 200, 100);
            $this->assertEqualsWithDelta($width, $layout->bounds->width, 0.000001, $unit);
            $this->assertEqualsWithDelta($height, $layout->bounds->height, 0.000001, $unit);
        }
    }

    public function testAbsoluteUnitsInMathUseTheContainingBlockWithoutRounding()
    {
        $box = new Box(null, 'block', ['width' => 'calc(50% - .125in)', 'height' => 'min(2cm, 1pc)']);
        $engine = new LayoutEngine(new MonospaceTextMeasurer());
        $this->assertSame(88.25, $engine->layout($box, 200.5, 100)->bounds->width);
        $this->assertSame(138.25, $engine->layout($box, 300.5, 100)->bounds->width);
        $this->assertSame(16.0, $engine->layout($box, 300.5, 100)->bounds->height);
    }

    public function testComputedFontAndLayoutUseTheSameAbsoluteUnits()
    {
        foreach (['pt' => '12', 'pc' => '1', 'in' => '0.16666666666666666', 'cm' => '0.42333333333333334', 'mm' => '4.233333333333333', 'q' => '16.933333333333334'] as $unit => $number) {
            $result = (new HtmlRenderer())->render('<p style="margin:0;font-size:'.$number.$unit.';line-height:1.25;width:1in">X</p>', new RenderingContext(200, 100));
            $element = $result->getDocument()->querySelector('p');
            $this->assertEqualsWithDelta(16.0, (float) $result->getComputedStyle($element)['font-size'], 0.000001, $unit);
            $this->assertSame(96.0, $result->getBounds($element)[0]->width);
            $this->assertEqualsWithDelta(20.0, $result->getBounds($element)[0]->height, 0.000001, $unit);
        }
    }
}
