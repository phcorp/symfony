<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\BrowserReference;

use PHPUnit\Framework\TestCase;

class PixelComparisonTest extends TestCase
{
    public function testOnlyCausallyVerifiedFractionalGroupsAllowRgbRounding()
    {
        $probe = ['rgba' => [15, 132, 135, 255], 'opacityControl' => ['kind' => 'isolated-solid-group', 'opacity' => .5, 'isolated' => [15, 132, 135, 255], 'nonisolated' => [56, 124, 100, 255]]];
        $this->assertTrue(PixelComparison::matches([16, 132, 136, 255], $probe));
        $this->assertFalse(PixelComparison::matches([17, 132, 135, 255], $probe));
        $this->assertFalse(PixelComparison::matches([15, 132, 135, 254], $probe));
        $this->assertFalse(PixelComparison::matches([56, 124, 100, 255], $probe));
        $probe['opacityControl']['isolated'] = [16, 132, 136, 255];
        $this->assertFalse(PixelComparison::matches([16, 132, 136, 255], $probe));
    }

    public function testOpaqueAndUncontrolledPixelsRemainExact()
    {
        foreach ([null, ['kind' => 'isolated-solid-group', 'opacity' => 1, 'isolated' => [15, 132, 135, 255]]] as $control) {
            $probe = ['rgba' => [15, 132, 135, 255], 'opacityControl' => $control];
            $this->assertTrue(PixelComparison::matches([15, 132, 135, 255], $probe));
            $this->assertFalse(PixelComparison::matches([16, 132, 136, 255], $probe));
        }
    }
}
