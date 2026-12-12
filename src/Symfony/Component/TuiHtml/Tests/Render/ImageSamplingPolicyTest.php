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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

#[RequiresPhpExtension('gd')]
final class ImageSamplingPolicyTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testSamplingPolicySurvivesFractionalPlacementAndClipping(Density $density, int $scale, bool $fractional, bool $clipped)
    {
        $sources = json_decode(file_get_contents(__DIR__.'/../Fixtures/ImagePolicySources.json'), true, 512, \JSON_THROW_ON_ERROR);
        $data = base64_decode(explode(',', $sources['pixels'], 2)[1], true);
        $media = new MediaContext(6, 4)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale));
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(8 * $scale, 16 * $scale), $media);
        $image = ['type' => 'image', 'data' => $data, 'mime-type' => 'image/png', 'x' => ($fractional ? 4.0 : 0.0) * $scale, 'y' => ($fractional ? 8.0 : 0.0) * $scale, 'width' => 24.0 * $scale, 'height' => 32.0 * $scale, 'image-rendering' => 'PIXELATED'];
        $clip = ['type' => 'push-clip', 'x' => 8.0 * $scale, 'y' => 0.0, 'width' => 16.0 * $scale, 'height' => 48.0 * $scale];
        $draw = static fn (array $operation): DisplayList => new DisplayList($clipped ? [$clip, $operation, ['type' => 'pop-clip']] : [$operation]);
        $cells = TerminalCellSnapshot::normalize(implode("\r\n", $renderer->render($draw($image), 6, 4)), 6, 4);
        $colors = $this->foregrounds($cells);
        self::assertNotEmpty($colors);
        foreach ($colors as $color) {
            self::assertContains($color, [[255, 0, 0], [0, 0, 255]]);
        }
        $image['image-rendering'] = 'auto';
        $cells = TerminalCellSnapshot::normalize(implode("\r\n", $renderer->render($draw($image), 6, 4)), 6, 4);
        self::assertNotEmpty(array_filter($this->foregrounds($cells), static fn (array $color): bool => $color[0] > 0 && $color[2] > 0));
    }

    #[DataProvider('profiles')]
    public function testStoredOrientationKeepsLeftAndRightColorsInVisibleCells(Density $density, int $scale, bool $fractional, bool $clipped)
    {
        $sources = json_decode(file_get_contents(__DIR__.'/../Fixtures/ImagePolicySources.json'), true, 512, \JSON_THROW_ON_ERROR);
        $data = base64_decode(explode(',', $sources['sideways'], 2)[1], true);
        $media = new MediaContext(6, 4)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale));
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(8 * $scale, 16 * $scale), $media);
        $image = ['type' => 'image', 'data' => $data, 'mime-type' => 'image/jpeg', 'x' => ($fractional ? 4.0 : 0.0) * $scale, 'y' => ($fractional ? 8.0 : 0.0) * $scale, 'width' => 32.0 * $scale, 'height' => 16.0 * $scale, 'image-orientation' => 'NONE'];
        $clip = ['type' => 'push-clip', 'x' => 8.0 * $scale, 'y' => 0.0, 'width' => 24.0 * $scale, 'height' => 32.0 * $scale];
        $list = new DisplayList($clipped ? [$clip, $image, ['type' => 'pop-clip']] : [$image]);
        $cells = TerminalCellSnapshot::normalize(implode("\r\n", $renderer->render($list, 6, 4)), 6, 4);
        self::assertSame([254, 0, 0], $cells[0][$clipped ? 1 : 0][1]);
        self::assertSame([0, 0, 254], $cells[0][3][1]);
    }

    #[DataProvider('profiles')]
    public function testBorderImageSourcesUseTheirSamplingPolicy(Density $density, int $scale, bool $fractional, bool $clipped)
    {
        $sources = json_decode(file_get_contents(__DIR__.'/../Fixtures/ImagePolicySources.json'), true, 512, \JSON_THROW_ON_ERROR);
        $data = base64_decode(explode(',', $sources['pixels'], 2)[1], true);
        $media = new MediaContext(6, 4)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale));
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(8 * $scale, 16 * $scale), $media);
        $geometry = ['x' => ($fractional ? 4.0 : 0.0) * $scale, 'y' => ($fractional ? 8.0 : 0.0) * $scale, 'width' => 24.0 * $scale, 'height' => 48.0 * $scale];
        $source = ['type' => 'image', 'data' => $data, 'mime-type' => 'image/png', 'image-rendering' => 'PIXELATED'];
        $border = ['type' => 'border', ...$geometry, 'style' => 'solid', 'thickness' => 1.0, 'color' => 'black', 'source' => $source, 'source-bounds' => $geometry];
        $clip = ['type' => 'push-clip', 'x' => 8.0 * $scale, 'y' => 0.0, 'width' => 16.0 * $scale, 'height' => 64.0 * $scale];
        $draw = static fn (array $operation): DisplayList => new DisplayList($clipped ? [$clip, $operation, ['type' => 'pop-clip']] : [$operation]);
        $colors = static function (array $lines): array {
            $colors = [];
            foreach (TerminalCellSnapshot::normalize(implode("\r\n", $lines), 6, 4) as $row) {
                foreach ($row as $cell) {
                    if (' ' !== $cell[0]) {
                        $colors[] = $cell[1];
                    }
                }
            }

            return $colors;
        };
        $sharp = $colors($renderer->render($draw($border), 6, 4));
        self::assertNotEmpty($sharp);
        foreach ($sharp as $color) {
            self::assertContains($color, [[255, 0, 0], [0, 0, 255]]);
        }
        $border['source']['image-rendering'] = 'auto';
        self::assertNotEmpty(array_filter($colors($renderer->render($draw($border), 6, 4)), static fn (array $color): bool => $color[0] > 0 && $color[2] > 0));
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                foreach ([false, true] as $fractional) {
                    foreach ([false, true] as $clipped) {
                        yield $density->value.' '.$scale.' fractional'.(int) $fractional.' clipped'.(int) $clipped => [$density, $scale, $fractional, $clipped];
                    }
                }
            }
        }
    }

    private function foregrounds(array $cells): array
    {
        $colors = [];
        foreach ($cells as $row) {
            foreach ($row as $cell) {
                if (\in_array($cell[0], ['▀', '▄'], true)) {
                    $colors[] = $cell[1];
                }
            }
        }

        return $colors;
    }
}
