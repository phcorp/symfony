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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class InterpolationPrecisionTest extends TestCase
{
    public function testFractionalAnimatedPercentageKeepsItsUsedGeometry()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>html,body{margin:0}main{width:1000000px}@keyframes size{from{width:0%}to{width:100%}}p{margin:0;height:1px;animation:size 1s ease-in .1s both}</style><main><p></p></main>', new RenderingContext(160, 160));
        $p = $session->getDocument()->querySelector('p');
        $session->render();
        $session->advance(.10390525);
        $result = $session->render();
        // 28.6921px, 28.6875px in Chrome's layout units of 1/64 pixel
        $this->assertEqualsWithDelta(28.6875, $result->getBounds($p)[0]->width, .0001);
        $this->assertEqualsWithDelta(.00286921, (float) $result->getComputedStyle($p)['width'], .00000001);
    }

    public function testScientificNotationRoundTripsThroughCssLengthLayout()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>html,body{margin:0}@keyframes size{from{width:0px}to{width:.0000000002px}}p{margin:0;height:1px;animation:size 1s linear both}</style><p></p>', new RenderingContext(160, 160));
        $p = $session->getDocument()->querySelector('p');
        $session->render();
        $session->advance(.5);
        $result = $session->render();
        // A width less than a layout unit of 1/64 pixel is none, as in Chrome; one that did not parse would be auto
        $this->assertSame(0.0, $result->getBounds($p)[0]->width);
        $this->assertEqualsWithDelta(1e-10, (float) $result->getComputedStyle($p)['width'], 1e-20);
    }

    public function testFiniteNumbersKeepTheirPrecisionInAvailableNumericLocales()
    {
        $before = setlocale(\LC_NUMERIC, 0);
        try {
            foreach (['C', 'fr_FR.UTF-8', 'de_DE.UTF-8'] as $locale) {
                setlocale(\LC_NUMERIC, $locale);
                foreach ([1e-10, 1e-100, 1.2345678901234567, -.000028692059755735556, 1e100] as $number) {
                    $value = Interpolation::format($number);
                    $this->assertStringNotContainsString(',', $value);
                    $this->assertSame($number, (float) $value);
                }
                $this->assertSame('0', Interpolation::format(-0.0));
                $this->assertSame('0', Interpolation::format(0.0));
            }
        } finally {
            setlocale(\LC_NUMERIC, $before);
        }
    }
}
