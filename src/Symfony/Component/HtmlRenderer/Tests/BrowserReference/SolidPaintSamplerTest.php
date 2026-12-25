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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;

class SolidPaintSamplerTest extends TestCase
{
    public function testCompositesAnOverlappingGroupOnlyOnce()
    {
        $display = new DisplayList([['type' => 'push-opacity', 'opacity' => .5], ['type' => 'rectangle', 'x' => 0, 'y' => 0, 'width' => 10, 'height' => 10, 'color' => 'red'], ['type' => 'rectangle', 'x' => 0, 'y' => 0, 'width' => 10, 'height' => 10, 'color' => 'blue'], ['type' => 'pop-opacity']]);
        $this->assertSame([128, 128, 255, 255], SolidPaintSampler::sample($display, 5, 5));
    }

    public function testClippedPaintCannotReachTheProbe()
    {
        $display = new DisplayList([['type' => 'push-clip', 'x' => 0, 'y' => 0, 'width' => 4, 'height' => 4], ['type' => 'rectangle', 'x' => 0, 'y' => 0, 'width' => 10, 'height' => 10, 'color' => 'red'], ['type' => 'pop-clip']]);
        $this->assertSame([255, 255, 255, 255], SolidPaintSampler::sample($display, 5, 5));
    }

    public function testUnsupportedOperationsCannotSilentlyPass()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('does not support "gradient"');
        SolidPaintSampler::sample(new DisplayList([['type' => 'gradient']]), 5, 5);
    }

    public function testTextIntersectionsRequireARasterizedTypographyReference()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('intersects text');
        SolidPaintSampler::sample(new DisplayList([['type' => 'text', 'x' => 0, 'y' => 0, 'width' => 10, 'height' => 10, 'text' => 'A', 'color' => 'red']]), 5, 5);
    }

    public function testProvablyDisjointLinesCannotPaintTheProbe()
    {
        $line = ['type' => 'line', 'x1' => 0.0, 'y1' => 20.0, 'x2' => 10.0, 'y2' => 20.0, 'width' => 2.0, 'style' => 'solid', 'color' => [[1.0, 0.0, 0.0], 1.0]];
        $this->assertSame([255, 255, 255, 255], SolidPaintSampler::sample(new DisplayList([$line]), 5, 5));
    }

    public function testIntersectingLinesAreNotSilentlyDropped()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('intersects a line');
        SolidPaintSampler::sample(new DisplayList([['type' => 'line', 'x1' => 0.0, 'y1' => 5.0, 'x2' => 10.0, 'y2' => 5.0, 'width' => 2.0]]), 5, 5);
    }

    public function testUnsupportedDiagonalLinesAreRejected()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('only accepts axis-aligned');
        SolidPaintSampler::sample(new DisplayList([['type' => 'line', 'x1' => 0.0, 'y1' => 0.0, 'x2' => 10.0, 'y2' => 10.0, 'width' => 2.0]]), 20, 20);
    }

    public function testExplicitClipEdgesOverrideTheirAxisDefault()
    {
        foreach ([[['clip-x' => false, 'clip-left' => true], [255, 255, 255, 255], [255, 0, 0, 255]], [['clip-x' => true, 'clip-left' => false], [255, 0, 0, 255], [255, 255, 255, 255]], [['clip-x' => true, 'clip-right' => false], [255, 255, 255, 255], [255, 0, 0, 255]]] as [$flags,$left,$right]) {
            $clip = ['type' => 'push-clip', 'x' => 5, 'y' => 0, 'width' => 5, 'height' => 10] + $flags;
            $display = new DisplayList([$clip, ['type' => 'rectangle', 'x' => 0, 'y' => 0, 'width' => 20, 'height' => 10, 'color' => 'red'], ['type' => 'pop-clip']]);
            $this->assertSame($left, SolidPaintSampler::sample($display, 4, 5));
            $this->assertSame($right, SolidPaintSampler::sample($display, 12, 5));
        }
    }

    public function testActualDisplayListReplayMatchesTheRecordedChromeIsolationControl()
    {
        $reference = json_decode(file_get_contents(__DIR__.'/../Fixtures/BrowserReference/chrome/solid-paint-mobile-dpr1.json'), true, 512, \JSON_THROW_ON_ERROR);
        $probe = array_values(array_filter($reference['probes'], static fn (array $probe): bool => 'stripe' === $probe['element']))[0];
        $this->assertSame($probe['rgba'], $probe['opacityControl']['isolated']);
        $base = ['type' => 'rectangle', 'x' => 0, 'y' => 0, 'width' => 96, 'height' => 64, 'color' => '#2040c0'];
        $overlay = ['type' => 'rectangle', 'x' => 16, 'y' => 8, 'width' => 32, 'height' => 24, 'color' => '#c02030'];
        $stripe = ['type' => 'rectangle', 'x' => 24, 'y' => 16, 'width' => 16, 'height' => 16, 'color' => '#00c850'];
        $isolated = new DisplayList([$base, ['type' => 'push-opacity', 'opacity' => .5], $overlay, $stripe, ['type' => 'pop-opacity']]);
        $this->assertTrue(PixelComparison::matches(SolidPaintSampler::sample($isolated, ...$probe['pixelCenter']), $probe));
        $nonisolated = new DisplayList([$base, ['type' => 'push-opacity', 'opacity' => .5], $overlay, ['type' => 'pop-opacity'], ['type' => 'push-opacity', 'opacity' => .5], $stripe, ['type' => 'pop-opacity']]);
        $this->assertFalse(PixelComparison::matches(SolidPaintSampler::sample($nonisolated, ...$probe['pixelCenter']), $probe));
    }

    public function testRoundedClipsUseEveryApplicableCornerEllipse()
    {
        $clip = ['type' => 'push-clip', 'x' => 0, 'y' => 0, 'width' => 100, 'height' => 100, 'radii' => [[80, 80], [0, 0], [80, 80], [0, 0]]];
        $display = new DisplayList([$clip, ['type' => 'rectangle', 'x' => 0, 'y' => 0, 'width' => 100, 'height' => 100, 'color' => 'red'], ['type' => 'pop-clip']]);
        $this->assertSame([255, 255, 255, 255], SolidPaintSampler::sample($display, 79.5, 79.5));
        $this->assertSame([255, 0, 0, 255], SolidPaintSampler::sample($display, 70.5, 70.5));
    }

    #[DataProvider('partialRoundedClips')]
    public function testRoundedClipsRejectPartialAxes(array $flags)
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('require both complete axes');
        SolidPaintSampler::sample(new DisplayList([['type' => 'push-clip', 'x' => 0, 'y' => 0, 'width' => 10, 'height' => 10, 'radii' => [[4, 4], [4, 4], [4, 4], [4, 4]]] + $flags]), 5, 5);
    }

    public static function partialRoundedClips(): iterable
    {
        yield [['clip-x' => false]];
        yield [['clip-y' => false]];
        yield [['clip-left' => false]];
        yield [['clip-right' => false]];
    }

    public function testInsetClipsPreserveTheOuterCornerCurve()
    {
        $clip = ['type' => 'push-clip', 'x' => 10, 'y' => 10, 'width' => 80, 'height' => 80, 'radii' => [[0, 0], [90, 90], [0, 0], [0, 0]]];
        $display = new DisplayList([$clip, ['type' => 'rectangle', 'x' => 0, 'y' => 0, 'width' => 100, 'height' => 100, 'color' => 'red'], ['type' => 'pop-clip']]);
        $this->assertSame([255, 255, 255, 255], SolidPaintSampler::sample($display, 50.5, 24.5));
        $this->assertSame([255, 0, 0, 255], SolidPaintSampler::sample($display, 45.5, 24.5));
        $this->assertSame([255, 0, 0, 255], SolidPaintSampler::sample($display, 50.5, 30.5));
    }

    public function testTransparentShadowLayersHaveNoPaintAtAnyProbe()
    {
        $shadow = ['type' => 'box-shadow', 'x' => 0.0, 'y' => 0.0, 'width' => 100.0, 'height' => 100.0, 'radii' => [], 'border-widths' => [0.0, 0.0, 0.0, 0.0], 'inset' => true, 'layers' => [['x' => 0.0, 'y' => 0.0, 'blur' => 0.0, 'spread' => 9999.0, 'color' => 'transparent', 'inset' => true]]];
        $this->assertSame([255, 255, 255, 255], SolidPaintSampler::sample(new DisplayList([$shadow]), 5, 5));
        $shadow['layers'][] = ['x' => 0.0, 'y' => 0.0, 'blur' => 20.0, 'spread' => 1.0, 'color' => 'rgba(255,0,0,0)', 'inset' => false];
        $this->assertSame([255, 255, 255, 255], SolidPaintSampler::sample(new DisplayList([$shadow]), 5, 5));
        $shadow['layers'][0]['color'] = 'red';
        $this->expectException(\LogicException::class);
        SolidPaintSampler::sample(new DisplayList([$shadow]), 5, 5);
    }
}
