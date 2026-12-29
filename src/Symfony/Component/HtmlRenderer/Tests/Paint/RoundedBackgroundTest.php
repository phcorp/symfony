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

final class RoundedBackgroundTest extends TestCase
{
    public function testBorderlessBootstrapSwatchCarriesItsRoundedBackgroundClip()
    {
        $result = new HtmlRenderer()->render('<style>html,body{margin:0}#swatch{width:40px;height:24px;background:#2040c0;border:0;border-radius:4px}</style><div id="swatch"></div>', new RenderingContext(100, 100));
        $clips = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'push-clip' === $op['type'] && isset($op['radii'])));
        $this->assertNotEmpty($clips);
        $this->assertSame([[4.0, 4.0], [4.0, 4.0], [4.0, 4.0], [4.0, 4.0]], $clips[0]['radii']);
    }

    public function testChromeCornerAndInteriorSamplesRespectTheRoundedSwatch()
    {
        $result = new HtmlRenderer()->render('<style>html,body{margin:0}div{width:40px;height:24px;background:#2040c0;border-radius:4px}</style><div></div>', new RenderingContext(100, 100));
        $clip = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'push-clip' === $op['type']))[0];
        $rect = new \Symfony\Component\HtmlRenderer\Geometry\Rect($clip['x'], $clip['y'], $clip['width'], $clip['height']);
        $this->assertFalse(\Symfony\Component\HtmlRenderer\Paint\RoundedRectangle::contains($rect, $clip['radii'], .5, .5));
        $this->assertTrue(\Symfony\Component\HtmlRenderer\Paint\RoundedRectangle::contains($rect, $clip['radii'], 20.5, 12.5));
    }

    public function testEveryApplicableDiagonalCornerConditionIsApplied()
    {
        $rect = new \Symfony\Component\HtmlRenderer\Geometry\Rect(0, 0, 100, 100);
        $radii = [[80.0, 80.0], [0.0, 0.0], [80.0, 80.0], [0.0, 0.0]];
        $this->assertFalse(\Symfony\Component\HtmlRenderer\Paint\RoundedRectangle::contains($rect, $radii, 79, 79));
        $this->assertFalse(\Symfony\Component\HtmlRenderer\Paint\RoundedRectangle::contains($rect, $radii, 21, 21));
        $this->assertTrue(\Symfony\Component\HtmlRenderer\Paint\RoundedRectangle::contains($rect, $radii, 50, 50));
    }

    public function testPaddingAndContentClipUseTheirOwnInsetEllipses()
    {
        foreach (['padding-box' => [[16.0, 12.0], [14.0, 12.0], [14.0, 10.0], [16.0, 10.0]], 'content-box' => [[13.0, 9.0], [11.0, 9.0], [11.0, 7.0], [13.0, 7.0]]] as $clip => $expected) {
            $html = '<style>html,body{margin:0}div{width:100px;height:80px;border-style:solid;border-width:8px 6px 10px 4px;padding:3px;border-radius:20px;background:red;background-clip:'.$clip.'}</style><div></div>';
            $result = new HtmlRenderer()->render($html, new RenderingContext(200, 200));
            $clips = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'push-clip' === $op['type']));
            $this->assertSame($expected, $clips[0]['radii']);
        }
    }

    public function testZeroRadiiPreserveExactOperations()
    {
        $renderer = new HtmlRenderer();
        $render = static fn (string $radius): array => $renderer->render('<style>html,body{margin:0}div{width:40px;height:24px;background:red;overflow:hidden;'.$radius.'}</style><div>text</div>', new RenderingContext(100, 100))->getDisplayList()->getOperations();
        $this->assertSame($render(''), $render('border-radius:0'));
    }

    public function testRoundedAncestorClipsAreUsedByTransformedHitTesting()
    {
        $result = new HtmlRenderer()->render('<style>html,body{margin:0}#owner{width:40px;height:40px;border-radius:20px;overflow:hidden;transform:translate(10px,10px)}#child{width:40px;height:40px;background:red}</style><div id="owner"><div id="child"></div></div>', new RenderingContext(100, 100));
        $child = $result->getDocument()->getElementById('child');
        $this->assertNotSame($child, $result->getElementAt(10.5, 10.5));
        $this->assertSame($child, $result->getElementAt(30, 30));
    }

    public function testOneAxisOverflowDoesNotRoundTheOtherAxisOrSelectionClips()
    {
        $box = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', ['width' => '40px', 'height' => '40px', 'border-radius' => '20px', 'overflow-x' => 'hidden', 'overflow-y' => 'visible'], [new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'inline', [], [], 'word')]);
        $fragment = new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine(new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer())->layout($box, 100, 100);
        $clips = array_values(array_filter(new \Symfony\Component\HtmlRenderer\Paint\Painter()->paint($fragment)->getOperations(), static fn (array $op): bool => 'push-clip' === $op['type']));
        $this->assertCount(1, $clips);
        $this->assertTrue($clips[0]['clip-x']);
        $this->assertFalse($clips[0]['clip-y']);
        $this->assertArrayNotHasKey('radii', $clips[0]);
    }

    public function testRoundedClipsDoNotDuplicateAlphaOrClipVisibleChildren()
    {
        $result = new HtmlRenderer()->render('<style>html,body{margin:0}#owner{width:40px;height:24px;border-radius:8px;background:rgba(255,0,0,.5);opacity:.5}#child{width:50px;height:2px;background:blue}</style><div id="owner"><div id="child"></div></div>', new RenderingContext(100, 100));
        $ops = $result->getDisplayList()->getOperations();
        $this->assertCount(1, array_filter($ops, static fn (array $op): bool => 'push-opacity' === $op['type']));
        $red = array_keys(array_filter($ops, static fn (array $op): bool => 'rectangle' === $op['type'] && 40.0 === $op['width']));
        $this->assertCount(1, $red);
        $index = $red[0];
        $this->assertSame('push-clip', $ops[$index - 1]['type']);
        $this->assertSame('pop-clip', $ops[$index + 1]['type']);
        $blue = array_keys(array_filter($ops, static fn (array $op): bool => 'rectangle' === $op['type'] && '#0000ff' === $op['color']))[0];
        $this->assertGreaterThan($index + 1, $blue);
        $this->assertSame($result->getDocument()->getElementById('child'), $result->getElementAt(45, 1));
    }

    public function testRoundedBlendLayersAreSampledInsideEveryClipAndCompositeAlphaOnce()
    {
        $result = new HtmlRenderer()->render('<style>html,body{margin:0}div{width:40px;height:24px;border-radius:4px;background-color:rgba(0,0,255,.5);background-image:linear-gradient(rgba(255,0,0,.5),rgba(255,0,0,.5));background-blend-mode:multiply}</style><div></div>', new RenderingContext(100, 100));
        $group = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'background-group' === $op['type']))[0];
        $image = static function (): never {throw new \LogicException('No image expected'); };
        $corner = \Symfony\Component\HtmlRenderer\Paint\BackgroundCompositor::sample($group['layers'], .5, .5, $image);
        $this->assertSame(0.0, $corner[1]);
        $center = \Symfony\Component\HtmlRenderer\Paint\BackgroundCompositor::sample($group['layers'], 20, 12, $image);
        $this->assertSame(.75, $center[1]);
        $this->assertEqualsWithDelta(1 / 3, $center[0][0], 1e-12);
        $this->assertEqualsWithDelta(1 / 3, $center[0][2], 1e-12);
    }

    public function testTextMasksAndEmbeddedPlacementRetainRoundedClipDescriptors()
    {
        $result = new HtmlRenderer()->render('<style>html,body{margin:0}#owner{background:red;background-clip:text}#child{display:block;width:40px;height:24px;border-radius:4px;overflow:hidden;transform:translate(2px,2px)}</style><div id="owner"><span id="child">word</span></div>', new RenderingContext(100, 100));
        $masked = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => isset($op['text-mask'])))[0];
        $clips = array_merge(...array_column($masked['text-mask'], 'clips'));
        $this->assertNotEmpty(array_filter($clips, static fn (array $clip): bool => isset($clip['radii'],$clip['matrix'])));
        $placed = \Symfony\Component\HtmlRenderer\Html\EmbeddedDocuments::place($result->getDisplayList(), new \Symfony\Component\HtmlRenderer\Geometry\Rect(10, 20, 100, 100));
        $this->assertSame($result->getDisplayList()->getOperations(), \array_slice($placed, 2, -2));
    }

    public function testChromeStableInteriorAndExteriorSamplesForEllipticalAndPercentageCurves()
    {
        // Chrome158 recorded fixtures; antialiased edge samples are deliberately excluded.
        foreach ([
            ['border-radius:60px / 20px', [[.5, .5, false], [30.5, 5.5, true], [60.5, 40.5, true], [119.5, 79.5, false]]],
            ['border-radius:80% 60% / 70% 90%', [[.5, .5, false], [20.5, 20.5, true], [40.5, 10.5, true], [110.5, 10.5, false], [90.5, 60.5, true]]],
        ] as [$radius,$points]) {
            $result = new HtmlRenderer()->render('<style>html,body{margin:0}div{width:120px;height:80px;background:#2040c0;'.$radius.'}</style><div></div>', new RenderingContext(200, 200));
            $clip = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'push-clip' === $op['type']))[0];
            $rect = new \Symfony\Component\HtmlRenderer\Geometry\Rect($clip['x'], $clip['y'], $clip['width'], $clip['height']);
            foreach ($points as [$x,$y,$inside]) {
                $this->assertSame($inside, \Symfony\Component\HtmlRenderer\Paint\RoundedRectangle::contains($rect, $clip['radii'], $x, $y));
            }
        }
    }

    public function testChromeInsetBackgroundModesHaveDifferentCoverageAtTheSamePoint()
    {
        foreach (['padding-box' => true, 'content-box' => false] as $mode => $inside) {
            $result = new HtmlRenderer()->render('<style>html,body{margin:0}div{width:100px;height:80px;border-style:solid;border-color:transparent;border-width:8px 12px 16px 20px;padding:10px 14px 18px 22px;border-radius:60px / 40px;background:#2040c0;background-clip:'.$mode.'}</style><div></div>', new RenderingContext(200, 200));
            $clip = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'push-clip' === $op['type']))[0];
            $rect = new \Symfony\Component\HtmlRenderer\Geometry\Rect($clip['x'], $clip['y'], $clip['width'], $clip['height']);
            $this->assertSame($inside, \Symfony\Component\HtmlRenderer\Paint\RoundedRectangle::contains($rect, $clip['radii'], 42.5, 18.5));
        }
    }

    public function testChromeInsetCurveIsNotRefittedToTheSmallerPaddingBox()
    {
        $result = new HtmlRenderer()->render('<style>html,body{margin:0}div{box-sizing:border-box;width:100px;height:100px;border:10px solid transparent;border-top-right-radius:100px;background:#2040c0;background-clip:padding-box}</style><div></div>', new RenderingContext(200, 200));
        $clip = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'push-clip' === $op['type']))[0];
        $rect = new \Symfony\Component\HtmlRenderer\Geometry\Rect($clip['x'], $clip['y'], $clip['width'], $clip['height']);
        // Chrome158: the inset90px curve extends beyond this80px padding box.
        $this->assertFalse(\Symfony\Component\HtmlRenderer\Paint\RoundedRectangle::contains($rect, $clip['radii'], 50.5, 24.5));
        $this->assertTrue(\Symfony\Component\HtmlRenderer\Paint\RoundedRectangle::contains($rect, $clip['radii'], 45.5, 24.5));
        $this->assertTrue(\Symfony\Component\HtmlRenderer\Paint\RoundedRectangle::contains($rect, $clip['radii'], 50.5, 30.5));
        $this->assertFalse(\Symfony\Component\HtmlRenderer\Paint\RoundedRectangle::contains($rect, $clip['radii'], 55.5, 24.5));
        $this->assertSame([[0.0, 0.0], [90.0, 90.0], [0.0, 0.0], [0.0, 0.0]], $clip['radii']);
    }
}
