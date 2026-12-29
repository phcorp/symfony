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

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\TuiHtml\Internal\BackgroundImageCache;
use Symfony\Component\TuiHtml\Render\CellBuffer;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\MediaContext;

#[RequiresPhpExtension('gd')]
final class MaskRenderingTest extends TestCase
{
    public function testDiscMaskKeepsTheOriginalTwoPixelCellShape()
    {
        $operations = [$this->mask('<circle cx="8" cy="8" r="8"/>', 16), $this->rectangle('#ff0000'), ['type' => 'pop-mask']];
        $buffer = $this->render($operations);
        $red = [255, 0, 0];
        $this->assertSame([[null, $red], [$red, $red], [$red, $red], [null, $red]], \array_map(static fn (int $x): array => $buffer->getPaintedPixels(0, $x), range(0, 3)));
        $this->assertSame([[$red, null], [$red, $red], [$red, $red], [$red, null]], \array_map(static fn (int $x): array => $buffer->getPaintedPixels(1, $x), range(0, 3)));
    }

    public function testThinChevronKeepsStrokesInsteadOfBecomingAnEmptyMask()
    {
        $operations = [$this->mask('<path fill="none" stroke="black" stroke-width="1" d="m6 9 6 6 6-6"/>', 24), $this->rectangle('#ff0000'), ['type' => 'pop-mask']];
        $buffer = $this->render($operations);
        $red = [255, 0, 0];
        $this->assertSame([[null, null], [null, $red], [null, $red], [null, null]], \array_map(static fn (int $x): array => $buffer->getPaintedPixels(0, $x), range(0, 3)));
        $this->assertSame([[null, null], [$red, null], [$red, null], [null, null]], \array_map(static fn (int $x): array => $buffer->getPaintedPixels(1, $x), range(0, 3)));
    }

    public function testUnavailableMaskPreservesBackdropAndFollowingText()
    {
        $mask = $this->mask('', 16);
        $mask['source'] = null;
        $operations = [$this->rectangle('#0000ff'), $mask, $this->rectangle('#ff0000'), ['type' => 'text', 'x' => 0, 'y' => 0, 'width' => 32, 'height' => 16, 'text' => 'Lost', 'color' => '#ffffff', 'font-size' => 16], ['type' => 'pop-mask'], ['type' => 'text', 'x' => 32, 'y' => 0, 'width' => 40, 'height' => 16, 'text' => 'After', 'color' => '#ffffff', 'font-size' => 16]];
        $buffer = $this->render($operations, 9);
        $this->assertSame([[0, 0, 255], [0, 0, 255]], $buffer->getPaintedPixels(0, 0));
        $this->assertSame('    After', AnsiUtils::stripAnsiCodes($buffer->toLines()[0]));
    }

    public function testMaskDoesNotTintOrReplaceTheContentInsideTheGroup()
    {
        $operations = [$this->mask('<rect width="16" height="16" fill="lime"/>', 16), $this->rectangle('#0000ff'), ['type' => 'text', 'x' => 0, 'y' => 0, 'width' => 32, 'height' => 16, 'text' => "A界e\u{0301}", 'color' => '#ffffff', 'font-size' => 16], ['type' => 'pop-mask']];
        $buffer = $this->render($operations);
        $this->assertSame([[0, 0, 255], [0, 0, 255]], $buffer->getPaintedPixels(1, 0));
        $this->assertStringContainsString("A界e\u{0301}", AnsiUtils::stripAnsiCodes($buffer->toLines()[0]));
        $this->assertStringNotContainsString('0;255;0', implode('', $buffer->toLines()));
    }

    public function testMaskedTextKeepsTheGlyphsOfEveryRow()
    {
        $operations = [$this->mask('<rect width="16" height="16"/>', 16), ['type' => 'text', 'x' => 0, 'y' => 0, 'width' => 16, 'height' => 16, 'text' => 'Up', 'color' => '#ffffff', 'font-size' => 16], ['type' => 'text', 'x' => 0, 'y' => 16, 'width' => 32, 'height' => 16, 'text' => 'Down', 'color' => '#ffffff', 'font-size' => 16], ['type' => 'pop-mask']];
        $lines = \array_map(AnsiUtils::stripAnsiCodes(...), $this->render($operations)->toLines());
        $this->assertSame(['Up  ', 'Down'], $lines);
    }

    public function testTheLegacyStrokePolicyRetainsItsPartialAlphaApproximation()
    {
        foreach (['0' => false, '0.25' => true, '0.5' => true, '1' => true] as $alpha => $visible) {
            $operations = [$this->mask('<rect width="16" height="16" opacity="'.$alpha.'"/>', 16), $this->rectangle('#ff0000'), ['type' => 'pop-mask']];
            $this->assertSame($visible ? [[255, 0, 0], [255, 0, 0]] : [null, null], $this->render($operations)->getPaintedPixels(0, 0));
        }
    }

    public function testNestedMasksAndOpacityApplyOnceToTheGroup()
    {
        $operations = [$this->rectangle('#0000ff'), ['type' => 'push-opacity', 'opacity' => .5], $this->mask('<rect width="16" height="16"/>', 16), $this->mask('<rect width="16" height="16"/>', 16), $this->rectangle('#ff0000'), ['type' => 'pop-mask'], ['type' => 'pop-mask'], ['type' => 'pop-opacity']];
        $buffer = $this->render($operations);
        $this->assertSame([[128, 0, 128], [128, 0, 128]], $buffer->getPaintedPixels(0, 0));
    }

    public function testForcedColorsDoesNotLeaveTheUnmaskedBackgroundBlock()
    {
        $operations = [$this->mask('<circle cx="8" cy="8" r="8"/>', 16), $this->rectangle('#ff0000'), ['type' => 'pop-mask']];
        $buffer = $this->render($operations, 4, (new MediaContext())->withForcedColors(true));
        $this->assertSame([null, null], $buffer->getPaintedPixels(0, 0));
        $this->assertStringNotContainsString('255;0;0', implode('', $buffer->toLines()));
    }

    public function testTemporaryCellsAdmitTheExactBoundaryAndReleaseAcrossFrames()
    {
        $renderer = new DisplayListRenderer();
        $mask = $this->mask('<rect width="16" height="16"/>', 16);
        $list = new DisplayList([$mask, ['type' => 'pop-mask']]);
        foreach ([65535, 65536] as $columns) {
            $this->assertCount(1, $renderer->render($list, $columns, 1));
        }
        try {
            $renderer->render($list, 65537, 1);
            $this->fail('The temporary surface must be admitted before allocation.');
        } catch (\LengthException $exception) {
            $this->assertSame('Mask groups exceed the temporary cell budget.', $exception->getMessage());
        }
        $this->assertSame([' '], $renderer->render(new DisplayList([]), 1, 1));
        $this->assertSame([' '], $renderer->render($list, 1, 1));
    }

    public function testSurfaceAdmissionRejectsBeforeMaskRasterCacheWork()
    {
        foreach ([false, true] as $depth) {
            $cache = new BackgroundImageCache(1);
            $first = $this->mask('<circle cx="8" cy="8" r="8"/>', 16);
            $next = $this->mask('<rect width="16" height="16"/>', 16);
            $raster = $cache->get($first['source']['data'], 'image/svg+xml', true, false, 4, 2, true);
            $this->assertNotNull($raster);
            $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(), $cache);
            $operations = $depth ? [...array_fill(0, 64, $first), $next, ...array_fill(0, 65, ['type' => 'pop-mask'])] : [$next, ['type' => 'pop-mask']];
            try {
                $renderer->render(new DisplayList($operations), $depth ? 1 : 65537, 1);
                $this->fail('Mask admission must precede rasterization and cache eviction.');
            } catch (\LengthException) {
                $this->assertSame($raster, $cache->get($first['source']['data'], 'image/svg+xml', true, false, 4, 2, true));
            }
        }
    }

    public function testFiltersShareTheMaskTemporaryBudgetWithoutChangingFilterOnlyFrames()
    {
        $renderer = new DisplayListRenderer();
        $filter = ['type' => 'push-filter', 'functions' => []];
        $mask = $this->mask('<rect width="16" height="16"/>', 16);
        $this->assertCount(1, $renderer->render(new DisplayList([$filter, ['type' => 'pop-filter']]), 65537, 1));
        foreach ([[$filter, $mask, ['type' => 'pop-mask'], ['type' => 'pop-filter']], [$mask, $filter, ['type' => 'pop-filter'], ['type' => 'pop-mask']]] as $operations) {
            $this->assertCount(1, $renderer->render(new DisplayList($operations), 32768, 1));
            try {
                $renderer->render(new DisplayList($operations), 32769, 1);
                $this->fail('All active temporary surfaces must share admission.');
            } catch (\LengthException $exception) {
                $this->assertSame('Mask groups exceed the temporary cell budget.', $exception->getMessage());
            }
        }
        $this->assertSame([' '], $renderer->render(new DisplayList([$filter, ['type' => 'pop-filter'], $mask, ['type' => 'pop-mask']]), 1, 1));
    }

    public function testTemporaryDepthAndUnavailableGroupsDoNotLeakRendererState()
    {
        $renderer = new DisplayListRenderer();
        $mask = $this->mask('<rect width="16" height="16"/>', 16);
        $this->assertSame([' '], $renderer->render(new DisplayList([...array_fill(0, 64, $mask), ...array_fill(0, 64, ['type' => 'pop-mask'])]), 1, 1));
        try {
            $renderer->render(new DisplayList([...array_fill(0, 65, $mask), ...array_fill(0, 65, ['type' => 'pop-mask'])]), 1, 1);
            $this->fail('The temporary group depth must be bounded.');
        } catch (\LengthException $exception) {
            $this->assertSame('Mask groups exceed the temporary cell budget.', $exception->getMessage());
        }
        $mask['source'] = null;
        $this->assertCount(1, $renderer->render(new DisplayList([$mask, $mask, ['type' => 'pop-mask'], ['type' => 'pop-mask']]), 65537, 1));
        $this->assertSame([' '], $renderer->render(new DisplayList([]), 1, 1));
    }

    public function testAllTemporaryKindsCountTowardDepthAndEmptyMasksNeedNoSurface()
    {
        $renderer = new DisplayListRenderer();
        $filter = ['type' => 'push-filter', 'functions' => []];
        $mask = $this->mask('<rect width="16" height="16"/>', 16);
        $this->assertSame([' '], $renderer->render(new DisplayList([...array_fill(0, 63, $filter), $mask, ['type' => 'pop-mask'], ...array_fill(0, 63, ['type' => 'pop-filter'])]), 1, 1));
        try {
            $renderer->render(new DisplayList([...array_fill(0, 64, $filter), $mask, ['type' => 'pop-mask'], ...array_fill(0, 64, ['type' => 'pop-filter'])]), 1, 1);
            $this->fail('Filter ancestors count toward mask group depth.');
        } catch (\LengthException) {
            $this->assertSame([' '], $renderer->render(new DisplayList([]), 1, 1));
        }
        $mask['pattern']['x']['size'] = 0.0;
        $this->assertCount(1, $renderer->render(new DisplayList([$mask, ['type' => 'pop-mask']]), 65537, 1));
    }

    public function testTranslatedMaskRetainsParentClippingAndRestoresTheFollowingGroup()
    {
        $mask = $this->mask('<rect width="16" height="16"/>', 16);
        $operations = [['type' => 'push-clip', 'x' => 8, 'y' => 0, 'width' => 16, 'height' => 32], ['type' => 'push-transform', 'matrix' => [1, 0, 0, 1, 8, 0]], $mask, $this->rectangle('#ff0000'), ['type' => 'pop-mask'], ['type' => 'pop-transform'], ['type' => 'pop-clip']];
        $buffer = $this->render($operations, 6);
        $this->assertSame([null, null], $buffer->getPaintedPixels(0, 0));
        $this->assertSame([[255, 0, 0], [255, 0, 0]], $buffer->getPaintedPixels(0, 1));
        $this->assertSame([[255, 0, 0], [255, 0, 0]], $buffer->getPaintedPixels(0, 2));
        $this->assertSame([null, null], $buffer->getPaintedPixels(0, 3));
    }

    public function testIncompleteUnknownAndMisnestedMaskGroupsAreRejected()
    {
        $renderer = new DisplayListRenderer();
        $mask = $this->mask('<rect width="16" height="16"/>', 16);
        $missing = $mask;
        $missing['source'] = null;
        $unknown = array_replace($mask, ['mode' => 'unknown']);
        foreach ([[$mask], [$missing], [['type' => 'pop-mask']], [$unknown, ['type' => 'pop-mask']], [$mask, ['type' => 'push-filter', 'functions' => []], ['type' => 'pop-mask']], [$mask, ['type' => 'pop-filter'], ['type' => 'pop-mask']]] as $operations) {
            try {
                $renderer->render(new DisplayList($operations), 1, 1);
                $this->fail('Invalid mask groups must not silently change the frame.');
            } catch (\UnexpectedValueException) {
                $this->assertSame([' '], $renderer->render(new DisplayList([]), 1, 1));
            }
        }
    }

    private function mask(string $shape, int $extent): array
    {
        $axis = BackgroundGeometry::axis(0, 32, 32, ['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false], 'no-repeat');

        return ['type' => 'push-mask', 'x' => 0.0, 'y' => 0.0, 'width' => 32.0, 'height' => 32.0, 'source' => ['mime-type' => 'image/svg+xml', 'data' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$extent.' '.$extent.'">'.$shape.'</svg>'], 'pattern' => ['x' => $axis, 'y' => $axis], 'clip' => ['x' => 0.0, 'y' => 0.0, 'width' => 32.0, 'height' => 32.0], 'mode' => 'alpha'];
    }

    private function rectangle(string $color): array
    {
        return ['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 32.0, 'height' => 32.0, 'color' => $color];
    }

    private function render(array $operations, int $columns = 4, MediaContext $media = new MediaContext()): CellBuffer
    {
        $lines = (new DisplayListRenderer(new TerminalTextMeasurer(), $media))->render(new DisplayList($operations), $columns, 2);
        $buffer = new CellBuffer($columns, 2, true);
        $buffer->writeAnsiLines($lines);

        return $buffer;
    }
}
