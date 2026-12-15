<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\ColorSpace;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class ExtendedColorDisplayListTest extends TestCase
{
    #[DataProvider('colors')]
    public function testTerminalKeepsItsDeviceGamutMappedCells(string $color)
    {
        $rgba = ColorValue::parse($color);
        $mapped = ColorValue::stringify([ColorSpace::mapToSrgbGamut($rgba[0]), $rgba[1]]);
        $metrics = new TerminalTextMeasurer();
        $context = new RenderingContext(24, 16, $metrics, null, null, new FontStyle('monospace', 16, 16), [], 'html,body,p{display:block;margin:0}');
        $renderer = new HtmlRenderer();
        $source = $renderer->render('<p style="color:'.$color.'">X</p>', $context);
        $reference = $renderer->render('<p style="color:'.$mapped.'">X</p>', $context);
        $backend = new DisplayListRenderer($metrics);
        $this->assertSame($backend->render($reference->getDisplayList(), 3, 1), $backend->render($source->getDisplayList(), 3, 1));
    }

    public function testTerminalQuantizesTheOriginalAlphaInsteadOfARoundedIntermediate()
    {
        $metrics = new TerminalTextMeasurer();
        $context = new RenderingContext(8, 16, $metrics, null, null, new FontStyle('monospace', 16, 16), [], 'html,body,p{display:block;margin:0}');
        $renderer = new HtmlRenderer();
        $backend = new DisplayListRenderer($metrics);
        $exact = $renderer->render('<p style="color:color(display-p3 0 1 0 / .0049999)">X</p>', $context);
        $black = $renderer->render('<p style="color:black">X</p>', $context);
        $rounded = $renderer->render('<p style="color:rgba(0,251,41,.005)">X</p>', $context);
        $actual = $backend->render($exact->getDisplayList(), 1, 1);
        $this->assertSame($backend->render($black->getDisplayList(), 1, 1), $actual);
        $this->assertNotSame($backend->render($rounded->getDisplayList(), 1, 1), $actual);
    }

    public static function colors(): iterable
    {
        yield ['color(display-p3 0 1 0)'];
        yield ['oklch(100% .4 30)'];
        yield ['oklch(from #2b7fff calc(l + .1) c h)'];
        yield ['color(srgb 1.0000001 0 0)'];
        yield ['color(srgb 1.1 0 .5 / .1234567891234567)'];
        yield ['rgb(255 0 0 / .5)'];
    }
}
