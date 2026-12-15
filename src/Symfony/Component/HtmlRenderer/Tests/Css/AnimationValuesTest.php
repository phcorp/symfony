<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\AnimationValues;
use Symfony\Component\HtmlRenderer\Css\ColorResolver;
use Symfony\Component\HtmlRenderer\Css\TypographyResolver;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;

final class AnimationValuesTest extends TestCase
{
    public function testKeyframesOfUsedAnimationsAreComputed()
    {
        $keyframes = [
            'grow' => [[0.0, ['font-size' => '2em', 'color' => 'var(--accent)', '--size' => 'red']], [1.0, ['font-weight' => 'bolder']]],
            'unused' => [[0.0, ['width' => 'var(--missing)']]],
        ];
        $values = ['animation' => 'grow 1s', 'color' => 'black', '--accent' => 'blue'];

        $frames = $this->animationValues()->keyframeValues($keyframes, $values, 'light', ['--size' => [true, '0px', '<length>']], ['font-size' => '10px', 'font-weight' => '400']);

        $this->assertSame([0.0, ['color' => 'blue', 'font-size' => '2em']], $frames['grow'][0]);
        $this->assertSame([1.0, ['font-weight' => '700']], $frames['grow'][1]);
        $this->assertSame($keyframes['unused'], $frames['unused']);
    }

    public function testInheritedAndCurrentColorDependentPropertiesAreAnimated()
    {
        $declarations = ['border-top-color' => ['valid' => true], 'font-size' => ['valid' => true]];

        $animated = $this->animationValues()->animatedProperties(['opacity'], ['color' => true, 'font-size' => true], ['border-top-color' => 'currentcolor', 'font-size' => '2em'], $declarations, ['color' => true], [], true);

        $this->assertSame(['opacity' => true, 'color' => true, 'font-size' => true, 'border-top-color' => true, 'line-height' => true], $animated);
    }

    public function testImportantPropertiesAreListed()
    {
        $this->assertSame(['color'], AnimationValues::importantProperties(['color' => ['red', [1]], 'width' => ['1px', [0]]]));
    }

    private function animationValues(): AnimationValues
    {
        return new AnimationValues(new TypographyResolver(new FontStyle(), new MonospaceTextMeasurer(), null), new ColorResolver([], null, 'light'), new FontStyle());
    }
}
