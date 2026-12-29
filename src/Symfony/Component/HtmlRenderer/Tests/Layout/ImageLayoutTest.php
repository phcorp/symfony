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
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Layout\LayoutUnits;
use Symfony\Component\HtmlRenderer\Layout\ObjectGeometry;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;

final class ImageLayoutTest extends TestCase
{
    public function testReplacedContentUsesIntrinsicRatioWithFractionalCssWidth()
    {
        $image = new ImageResource('bytes', 'image/png', 40.0, 20.0);
        $box = new Box(null, 'inline-block', ['width' => '10.25px'], [], null, $image);
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 100, 100);
        $this->assertSame(10.25, $fragment->bounds->width);
        $this->assertSame(5.125, $fragment->bounds->height);
        $operation = (new Painter())->paint($fragment)->getOperations()[0];
        $this->assertSame('image', $operation['type']);
        $this->assertSame('bytes', $operation['data']);
        $this->assertSame(10.25, $operation['width']);
        $this->assertSame(5.125, $operation['height']);
    }

    public function testIntrinsicAndHeightOnlySizingDoNotFillViewport()
    {
        $image = new ImageResource('<svg/>', 'image/svg+xml', 40.0, 20.0);
        $engine = new LayoutEngine(new MonospaceTextMeasurer());
        $natural = $engine->layout(new Box(null, 'inline-block', [], [], null, $image), 100, 100);
        $this->assertSame(40.0, $natural->bounds->width);
        $this->assertSame(20.0, $natural->bounds->height);
        $scaled = $engine->layout(new Box(null, 'inline-block', ['height' => '7.5px'], [], null, $image), 100, 100);
        $this->assertSame(15.0, $scaled->bounds->width);
        $this->assertSame(7.5, $scaled->bounds->height);
        $this->assertSame('svg', (new Painter())->paint($scaled)->getOperations()[0]['type']);
    }

    public function testFlexIntrinsicContributionsHonorDefiniteFractionalHeightAndExplicitWidth()
    {
        $image = new ImageResource('bytes', 'image/png', 64.0, 32.0);
        foreach ([['height' => '7.25px'], [], ['height' => '7.25px', 'width' => '11.25px'], ['height' => '7.5px', 'aspect-ratio' => '4 / 1']] as $index => $style) {
            $box = new Box(null, 'flex', ['width' => '200px', 'align-items' => 'start', 'column-gap' => '8px'], [new Box(null, 'inline-block', $style, [], null, $image), new Box(null, 'inline', [], [], 'Title')]);
            $fragment = new LayoutEngine(new MonospaceTextMeasurer())->layout($box, 200, 100);
            $expected = [14.5, 64.0, 11.25, 30.0][$index];
            $this->assertSame($expected, $fragment->children[0]->bounds->width);
            $this->assertSame($expected + 8.0, $fragment->children[1]->bounds->x);
        }
    }

    public function testHeightBasedRatioUsesContentBoxChromeExactlyOnce()
    {
        $image = new ImageResource('bytes', 'image/png', 40.0, 20.0);
        $style = ['height' => '7.5px', 'box-sizing' => 'border-box', 'padding' => '1.25px', 'border-width' => '.5px'];
        $box = new Box(null, 'flex', ['width' => '200px', 'align-items' => 'start'], [new Box(null, 'inline-block', $style, [], null, $image)]);
        $fragment = new LayoutEngine(new MonospaceTextMeasurer())->layout($box, 200, 100)->children[0];
        // Like Chrome's, the border of .5px is one pixel wide, which leaves 3px of content height
        $this->assertSame(10.5, $fragment->bounds->width);
        $this->assertSame(7.5, $fragment->bounds->height);
        $this->assertSame(6.0, $fragment->children[0]->bounds->width);
        $this->assertSame(3.0, $fragment->children[0]->bounds->height);
    }

    public function testExplicitAutoAndPreferredRatioPreserveReplacedSizingSemantics()
    {
        $image = new ImageResource('bytes', 'image/png', 40.0, 20.0);
        $engine = new LayoutEngine(new MonospaceTextMeasurer());
        $fragment = $engine->layout(new Box(null, 'inline-block', ['width' => 'auto', 'height' => '7.5px'], [], null, $image), 200, 100);
        $this->assertSame(15.0, $fragment->bounds->width);
        $fragment = $engine->layout(new Box(null, 'inline-block', ['width' => '20px', 'aspect-ratio' => '4'], [], null, $image), 200, 100);
        $this->assertSame(5.0, $fragment->bounds->height);
        $fragment = $engine->layout(new Box(null, 'inline-block', ['height' => '7.5px', 'aspect-ratio' => 'auto 4'], [], null, $image), 200, 100);
        $this->assertSame(15.0, $fragment->bounds->width, 'A loaded image uses its intrinsic ratio when the author also specifies auto.');
    }

    public function testReplacedBaselineUsesOuterBorderBoxInsteadOfItsPaintedImage()
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>';
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p style="margin:0;font-size:20px;line-height:20px"><img id="image" style="width:10px;height:10px;padding:2px;border:1px solid" src="data:image/svg+xml,'.rawurlencode($svg).'"><span id="text">A</span></p>');
        $result = new \Symfony\Component\HtmlRenderer\HtmlRenderer()->render($document, new \Symfony\Component\HtmlRenderer\RenderingContext(200, 100, null, null, null, null, [], ''));
        $this->assertSame(0.0, $result->getBounds($document->getElementById('image'))[0]->y);
        $this->assertSame(0.0, $result->getBounds($document->getElementById('text'))[0]->y);
        $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'svg' === $op['type']));
        $this->assertCount(1, $images);
        $this->assertSame(3.0, $images[0]['y']);
    }

    public function testAuthorsCannotSpoofTheInternalReplacedBaselineFlag()
    {
        $html = '<!doctype html><p style="margin:0;font-size:20px;line-height:20px"><span style="display:inline-block;padding:2px;border:1px solid;EXTRA">A</span><b>B</b></p>';
        $renderer = new \Symfony\Component\HtmlRenderer\HtmlRenderer();
        $context = new \Symfony\Component\HtmlRenderer\RenderingContext(200, 100);
        $this->assertSame($renderer->render(str_replace('EXTRA', '', $html), $context)->getDisplayList()->getOperations(), $renderer->render(str_replace('EXTRA', '-renderer-replaced:1', $html), $context)->getDisplayList()->getOperations());
    }

    public function testHeightConstraintsTransferThroughTheIntrinsicRatioBeforeFlexSizing()
    {
        $image = new ImageResource('bytes', 'image/png', 40.0, 20.0);
        foreach ([['height' => '15px', 'max-height' => '10px'], ['max-height' => '10px'], ['min-height' => '30px']] as $index => $style) {
            $box = new Box(null, 'flex', ['width' => '200px', 'align-items' => 'start'], [new Box(null, 'inline-block', $style, [], null, $image)]);
            $fragment = new LayoutEngine(new MonospaceTextMeasurer())->layout($box, 200, 100)->children[0];
            $this->assertSame([20.0, 20.0, 60.0][$index], $fragment->bounds->width);
            $this->assertSame([10.0, 10.0, 30.0][$index], $fragment->bounds->height);
        }
    }

    /**
     * Painted rects, clipped to the box, measured on a headless Chrome screenshot of the same page: the SVG draws a rect
     * of 100% by 100%.
     */
    public function testObjectFitOfAnSvgImageWithoutANaturalRatioOrSize()
    {
        $svg = static fn (string $attributes): string => 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" '.$attributes.'><rect width="100%" height="100%"/></svg>');
        $cases = [
            ['', 'contain', [0, 0, 200, 200]],
            ['', 'cover', [0, 0, 200, 200]],
            ['', 'none', [0, 0, 200, 200]],
            ['', 'scale-down', [0, 0, 200, 200]],
            ['viewBox="0 0 40 20"', 'none', [0, 50, 200, 100]],
            ['viewBox="0 0 40 20"', 'contain', [0, 50, 200, 100]],
            ['viewBox="0 0 40 20"', 'cover', [0, 0, 200, 200]],
            ['viewBox="0 0 40 20"', 'scale-down', [0, 50, 200, 100]],
            ['width="50"', 'none', [0, 0, 200, 200]],
            ['height="50"', 'none', [0, 0, 200, 200]],
            ['width="50"', 'contain', [0, 0, 200, 200]],
            ['viewBox="0 0 40 20" width="100"', 'none', [50, 75, 100, 50]],
            ['height="50"', 'scale-down', [0, 0, 200, 200]],
        ];
        $html = '<!doctype html><style>html,body{margin:0}img{display:block;width:200px;height:200px;margin-bottom:40px}</style>';
        foreach ($cases as [$attributes, $fit]) {
            $html .= '<img style="object-fit:'.$fit.'" src="'.$svg($attributes).'">';
        }
        $operations = array_values(array_filter((new \Symfony\Component\HtmlRenderer\HtmlRenderer())->render($html, new \Symfony\Component\HtmlRenderer\RenderingContext(400, 4000))->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type']));
        $this->assertCount(\count($cases), $operations);
        foreach ($cases as $index => [$attributes, $fit, $expected]) {
            $operation = $operations[$index];
            $top = 240 * $index;
            $x = max(0, $operation['x']);
            $y = max($top, $operation['y']);
            $this->assertEquals($expected, [$x, $y - $top, min(200, $operation['x'] + $operation['width']) - $x, min($top + 200, $operation['y'] + $operation['height']) - $y], $attributes.' '.$fit);
        }
    }

    public function testATinyAspectRatioOfAnSvgImageOfAHeightAloneLeavesItRendered()
    {
        $svg = 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" height="0.01"><rect width="10" height="10"/></svg>');
        $ratio = '0.'.str_repeat('0', 322).'1';
        $operations = (new \Symfony\Component\HtmlRenderer\HtmlRenderer())->render('<!doctype html><img src="'.$svg.'" style="aspect-ratio:'.$ratio.'">', new \Symfony\Component\HtmlRenderer\RenderingContext(400, 300))->getDisplayList()->getOperations();
        $this->assertSame(['svg'], array_values(\array_map(static fn (array $operation): string => $operation['type'], array_filter($operations, static fn (array $operation): bool => \in_array($operation['type'], ['svg', 'image'], true)))));
    }

    public function testASrcsetDensityNearZeroLeavesTheImageRendered()
    {
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $operations = (new \Symfony\Component\HtmlRenderer\HtmlRenderer())->render('<!doctype html><img srcset="'.$png.' 1e-320x">', new \Symfony\Component\HtmlRenderer\RenderingContext(400, 300))->getDisplayList()->getOperations();
        $this->assertSame(['image'], array_values(\array_map(static fn (array $operation): string => $operation['type'], array_filter($operations, static fn (array $operation): bool => \in_array($operation['type'], ['svg', 'image'], true)))));
    }

    public function testAHugeAspectRatioLeavesBoxesFinite()
    {
        $svg = 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" height="100000"><rect width="10" height="10"/></svg>');
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $huge = str_repeat('9', 304);
        $wide = str_repeat('9', 300);
        foreach ([
            '<img src="'.$svg.'" style="aspect-ratio:'.$huge.'">',
            '<img src="'.$png.'" style="height:100000px;aspect-ratio:'.$huge.'">',
            '<img src="'.$png.'" style="width:100000px;aspect-ratio:1/'.$huge.'">',
            '<canvas style="height:100000px;aspect-ratio:'.$huge.'"></canvas>',
            '<span style="display:inline-block;height:100000px;aspect-ratio:'.$huge.'"></span>',
            '<div style="float:left;height:100000px;aspect-ratio:'.$huge.'"></div>',
            '<div style="display:grid;grid-template-rows:100000px"><img src="'.$png.'" style="aspect-ratio:'.$huge.';align-self:stretch"></div>',
            '<img src="'.$png.'" style="width:'.$wide.'px;aspect-ratio:1/'.$wide.'">',
            '<div style="width:'.$wide.'px;aspect-ratio:1/'.$wide.'"></div>',
            '<span style="display:inline-block;width:'.$wide.'px;aspect-ratio:1/'.$wide.'"></span>',
            '<canvas style="width:'.$wide.'px;aspect-ratio:1/'.$wide.'"></canvas>',
            '<img src="'.$png.'" style="width:'.$wide.'px;height:1px;object-fit:contain">',
        ] as $html) {
            $session = (new \Symfony\Component\HtmlRenderer\HtmlRenderer())->createSession('<!doctype html><style>body{margin:0}</style><div id="target">'.$html.'</div>', new \Symfony\Component\HtmlRenderer\RenderingContext(400, 300));
            $element = $session->getDocument()->getElementById('target')->firstElementChild;
            $bounds = $session->render()->getBounds($element)[0];
            $this->assertTrue(is_finite($bounds->width) && is_finite($bounds->height), $html);
        }
        // At least as wide as Chrome, which saturates it at its layout units: a finite length keeps its ratio here
        $session = (new \Symfony\Component\HtmlRenderer\HtmlRenderer())->createSession('<!doctype html><img id="image" src="'.$svg.'" style="aspect-ratio:'.$huge.'">', new \Symfony\Component\HtmlRenderer\RenderingContext(400, 300));
        $width = $session->render()->getBounds($session->getDocument()->getElementById('image'))[0]->width;
        $this->assertTrue(is_finite($width) && $width >= LayoutUnits::MAX_LAYOUT_UNIT);
    }

    public function testAspectRatioTermsAreClampedBeforeTheirQuotient()
    {
        $this->assertSame(1 / LayoutUnits::MAX_FLOAT, LayoutUnits::ratio('1/'.str_repeat('9', 310)));
        $this->assertSame(1.0, LayoutUnits::ratio(str_repeat('9', 400).'/'.str_repeat('9', 400)));
        $this->assertSame(LayoutUnits::MAX_FLOAT, LayoutUnits::ratio(str_repeat('9', 400)));
        $this->assertNull(LayoutUnits::ratio('0/1'));
        // Chrome 2026-12 takes a term below a millionth as 0, which leaves no ratio
        $this->assertNull(LayoutUnits::ratio('0.0000009/1'));
        $this->assertNull(LayoutUnits::ratio('1/0.'.str_repeat('0', 60).'1'));
        $this->assertSame(1.5E-6, LayoutUnits::ratio('0.0000015'));
        $this->assertSame([100.0, 0.0], self::bounds('<div id="target" style="width:100px;aspect-ratio:0.'.str_repeat('0', 60).'1/1"></div>'));
        // Chrome 2026-12: 100 by 100, and a height that saturates its layout units
        $this->assertSame([100.0, 100.0], self::bounds('<div id="target" style="width:100px;aspect-ratio:'.str_repeat('9', 400).'/'.str_repeat('9', 400).'"></div>'));
        $this->assertGreaterThanOrEqual(LayoutUnits::MAX_LAYOUT_UNIT, self::bounds('<div id="target" style="width:100px;aspect-ratio:1/'.str_repeat('9', 310).'"></div>')[1]);
    }

    public function testAnSvgImageTakesAnInfiniteAspectRatioAsTheLayoutDoes()
    {
        $svg = 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><rect width="10" height="10"/></svg>');
        $bounds = static fn (string $ratio): array => self::bounds('<div style="width:200px"><img id="target" src="'.$svg.'" style="aspect-ratio:'.$ratio.'"></div>');
        $this->assertSame($bounds('340282346638528860000000000000000000000/1'), $bounds(str_repeat('9', 400).'/1'));
    }

    public function testATableOfATinyAspectRatioStaysFinite()
    {
        foreach (['100px', str_repeat('9', 300).'px'] as $width) {
            [, $height] = self::bounds('<table id="target" style="width:'.$width.';aspect-ratio:1/'.str_repeat('9', 310).'"><tr><td>x</td></tr></table>');
            $this->assertTrue(is_finite($height) && $height >= LayoutUnits::MAX_LAYOUT_UNIT, $width);
        }
    }

    public function testObjectFitCoverOfABoxPastTheLayoutUnits()
    {
        $this->assertSame([1.0E9, 1.0E9], ObjectGeometry::size(1.0E9, 4.0E7, 1.0, 'cover', 10.0, 10.0));
        // A transferred length that overflows still covers the box, and the other one contains it
        $this->assertSame([1.0E300, LayoutUnits::MAX_LAYOUT_UNIT], ObjectGeometry::size(1.0E300, 1.0E300, 1.0E-10, 'cover', 10.0, 10.0));
        $this->assertSame([1.0E290, 1.0E300], ObjectGeometry::size(1.0E300, 1.0E300, 1.0E-10, 'contain', 10.0, 10.0));
    }

    public function testRatiosOfBoxesPastTheLayoutUnitsAreKept()
    {
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        foreach ([
            '<div id="target" style="width:50000000px;aspect-ratio:1"></div>',
            '<div id="target" style="display:inline-block;height:50000000px;aspect-ratio:1"></div>',
            '<div id="target" style="position:absolute;height:50000000px;aspect-ratio:1"></div>',
            '<img id="target" src="'.$png.'" style="height:50000000px">',
            '<img id="target" src="'.$png.'" style="height:50000000px;aspect-ratio:1;box-sizing:border-box;padding:1px">',
            '<div style="display:flex;height:50000000px"><div id="target" style="aspect-ratio:1"></div></div>',
            '<div style="display:flex;align-items:start"><div id="target" style="height:50000000px;aspect-ratio:1"></div></div>',
            '<div style="display:grid;grid-template-rows:50000000px;justify-content:start"><div id="target" style="aspect-ratio:1"></div></div>',
        ] as $html) {
            $this->assertSame([5.0E7, 5.0E7], self::bounds($html), $html);
        }
    }

    /** @return array{float, float} */
    private static function bounds(string $html): array
    {
        $session = (new \Symfony\Component\HtmlRenderer\HtmlRenderer())->createSession('<!doctype html><style>body{margin:0}</style>'.$html, new \Symfony\Component\HtmlRenderer\RenderingContext(400, 300));
        $bounds = $session->render()->getBounds($session->getDocument()->getElementById('target'))[0];

        return [$bounds->width, $bounds->height];
    }
}
