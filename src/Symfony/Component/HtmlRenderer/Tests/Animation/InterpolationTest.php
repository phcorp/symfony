<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Animation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Animation\Interpolation;
use Symfony\Component\HtmlRenderer\Animation\TypedInterpolation;
use Symfony\Component\HtmlRenderer\Css\ColorValue;

class InterpolationTest extends TestCase
{
    public function testNumericInterpolationPreservesOvershootingEasing()
    {
        $this->assertSame('12.5px', Interpolation::between('0px', '10px', 1.25));
        $this->assertSame('-2.5px', Interpolation::between('0px', '10px', -0.25));
    }

    public function testFunctionsAndMixedUnitsUseSharedComponentValues()
    {
        $this->assertSame('translate(5px, 10px)', Interpolation::between('translate(0px, 0px)', 'translate(10px, 20px)', 0.5));
        $this->assertSame('calc(1em * 0.5 + 20px * 0.5)', Interpolation::between('1em', '20px', 0.5));
        $this->assertSame('12px', Interpolation::add('2px', '10px'));
    }

    public function testDegenerate3dTransformsChangeDiscretely()
    {
        // A scale that underflows to 0 leaves no rotation to decompose
        $this->assertNull(TypedInterpolation::transform('scale3d(1e-200, 1, 1)', 'rotateX(30deg)', .5));
        $this->assertNull(TypedInterpolation::transform('matrix3d(1e-200,0,0,0,0,1,0,0,0,0,1,0,0,0,0,1)', 'rotateX(30deg)', .5));
        $this->assertNull(TypedInterpolation::transform('matrix3d(1,0,0,1e300,0,1,0,0,0,0,1,0,0,0,0,1e-300)', 'rotateX(30deg)', .5));
        $this->assertNull(TypedInterpolation::individual('rotate', '', '45deg', .5));
        $this->assertNull(TypedInterpolation::individual('rotate', 'x 45deg', ' ', .5));
    }

    public function testPerspectivesOfTwoUnitsAddTheirInverses()
    {
        $this->assertSame('perspective(20px) perspective(20em)', TypedInterpolation::transform('perspective(10px)', 'perspective(10em)', .5));
        // Past the interval, the sign of their sum needs the pixels of an em: no term is kept without the other
        $this->assertNull(TypedInterpolation::transform('perspective(10px)', 'perspective(10em)', 1.1));
        $this->assertNull(TypedInterpolation::transform('perspective(10px)', 'perspective(10em)', -.1));
    }

    public function testColorsRetainAlphaWithoutChoosingABackdrop()
    {
        $this->assertSame('#800080', Interpolation::between('red', 'blue', 0.5));
        $this->assertSame('rgba(255, 0, 0, 0.5)', Interpolation::between('transparent', 'red', 0.5));
    }

    public function testColorsInterpolateInOklabUnlessBothAreLegacy()
    {
        $this->assertSame('#800080', Interpolation::between('red', 'blue', .5, 'color'));
        $this->assertStringStartsWith('color(srgb ', Interpolation::between('red', 'oklch(60% .2 200)', .5, 'color'));
        // An OKLab interpolation is a color(srgb) value at either end too
        $start = ColorValue::parse(Interpolation::between('red', 'oklch(60% .2 200)', 0.0, 'color'));
        $this->assertEqualsWithDelta([[1.0, 0.0, 0.0], 1.0], $start, 1e-6);
        $this->assertStringStartsWith('color(srgb ', Interpolation::between('red', 'oklch(60% .2 200)', 0.0, 'color'));
        // light-dark() follows the branch that it is parsed by, the light one, for both the value and the space
        $this->assertSame('#800080', Interpolation::between('light-dark(red, oklch(60% .2 200))', 'blue', .5, 'color'));
        $this->assertStringStartsWith('color(srgb ', Interpolation::between('light-dark(oklch(60% .2 200), red)', 'blue', .5, 'color'));
    }
}
