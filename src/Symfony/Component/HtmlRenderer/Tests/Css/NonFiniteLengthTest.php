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
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class NonFiniteLengthTest extends TestCase
{
    public function testTypedNanIsAValidLengthAndOverridesTheEarlierOffset()
    {
        $this->assertTrue(new CssParser()->supports('(left:calc(NaN * 1px))'));
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}#b{position:relative;left:16px;left:calc(NaN * 1px);width:8px;height:16px}</style><div id="b"></div>', new RenderingContext(640, 192));
        $this->assertSame(0.0, $result->getBounds($result->getDocument()->getElementById('b'))[0]->x);
    }

    public function testNegativeInfinityClampsAtTheNonnegativePropertyBoundary()
    {
        $this->assertTrue(new CssParser()->supports('(width:calc(-infinity * 1px))'));
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}#b{width:16px;width:calc(-infinity * 1px);height:16px}</style><div id="b"></div>', new RenderingContext(640, 192));
        $this->assertSame(0.0, $result->getBounds($result->getDocument()->getElementById('b'))[0]->width);
    }

    public function testTypedNanFontSizeUsesZeroRatherThanThePreviousSize()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}#b{font-size:16px;font-size:calc(NaN * 1px);line-height:16px;width:1ch;height:1lh}</style><div id="b"></div>', new RenderingContext(640, 192));
        $this->assertSame('0px', $result->getComputedStyle($result->getDocument()->getElementById('b'))['font-size']);
    }

    public function testNonfiniteConstantsDoNotEraseLengthDimensions()
    {
        $parser = new CssParser();
        foreach (['infinity', 'NaN', 'calc(infinity)', 'calc(NaN)', 'calc(infinity * 1px * 1px)', 'calc(infinity * 1px + 1)', 'calc(NaN * 1px / 1px)'] as $value) {
            $this->assertFalse($parser->supports('(left:'.$value.')'), $value);
            $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}#b{position:relative;left:16px;left:'.$value.';width:8px;height:16px}</style><div id="b"></div>', new RenderingContext(640, 192));
            $this->assertSame(16.0, $result->getBounds($result->getDocument()->getElementById('b'))[0]->x, $value);
        }
        foreach (['calc(NaN * 1px)', 'calc(1px / NaN)', 'calc(infinity * 1px - infinity * 1px)'] as $value) {
            $this->assertTrue($parser->supports('(left:'.$value.')'), $value);
            $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}#b{position:relative;left:16px;left:'.$value.';width:8px;height:16px}</style><div id="b"></div>', new RenderingContext(640, 192));
            $this->assertSame(0.0, $result->getBounds($result->getDocument()->getElementById('b'))[0]->x, $value);
        }
    }

    public function testUnsupportedGraphicalInfinityDoesNotLeakNonfiniteGeometry()
    {
        foreach (['left', 'font-size'] as $property) {
            $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}#b{position:relative;left:0;width:8px;height:16px;line-height:16px;'.$property.':calc(infinity * 1px)}</style><div id="b"></div>', new RenderingContext(640, 192));
            $b = $result->getDocument()->getElementById('b');
            foreach ((array) $result->getBounds($b)[0] as $number) {
                $this->assertTrue(is_finite($number));
            }
            $this->assertTrue(is_finite((float) $result->getComputedStyle($b)['font-size']));
        }
    }

    public function testNegativeInfinityUsesTheKnownNonnegativePropertyRanges()
    {
        foreach (['height' => [120.0, 0.0], 'max-width' => [0.0, 120.0], 'max-height' => [120.0, 0.0], 'min-width' => [100.0, 120.0], 'min-height' => [120.0, 100.0]] as $property => $expected) {
            foreach (['calc(-infinity * 1px)', 'calc(NaN * 1px)'] as $value) {
                $style = 'width:100px;height:100px;max-width:200px;max-height:200px;min-width:120px;min-height:120px;';
                if (\in_array($property, ['height', 'max-height'], true)) {
                    $style = str_replace('min-height:120px', 'min-height:0', $style);
                }
                if ('max-width' === $property) {
                    $style = str_replace('min-width:120px', 'min-width:0', $style);
                }
                $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}#b{'.$style.$property.':'.$value.'}</style><div id="b"><div style="height:40px"></div></div>', new RenderingContext(640, 192));
                $bounds = $result->getBounds($result->getDocument()->getElementById('b'))[0];
                $this->assertSame($expected, [$bounds->width, $bounds->height], $property.' '.$value);
            }
        }
    }

    public function testNegativeInfinityFontAndLineHeightUseZero()
    {
        foreach (['font-size', 'line-height'] as $property) {
            $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}#b{font-size:16px;line-height:16px;width:1ch;height:1lh;'.$property.':calc(-infinity * 1px)}</style><div id="b"></div>', new RenderingContext(640, 192));
            $this->assertSame('0px', $result->getComputedStyle($result->getDocument()->getElementById('b'))[$property], $property);
        }
    }

    public function testFiniteInputStillRejectsANonfiniteDeviceResult()
    {
        $metrics = new class implements \Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface {
            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?\Symfony\Component\HtmlRenderer\Font\FontStyle $font = null): float
            {
                return 'width' === $property && 32.0 === $length ? -\INF : $length;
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
        };
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}#b{width:32px;height:16px}</style><div id="b"></div>', new RenderingContext(640, 192, null, null, $metrics));
        $this->assertSame(640.0, $result->getBounds($result->getDocument()->getElementById('b'))[0]->width);
    }
}
