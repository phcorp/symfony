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
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class EmptyClipIntervalTest extends TestCase
{
    #[DataProvider('provideIntervals')]
    public function testLogicalClipIntervalsKeepTheirMeaningBeforeCellRounding(array $clip, array $matrix, int $expected, Density $density, int $cw, int $ch)
    {
        $ops = [];
        if ($matrix) {
            $ops[] = ['type' => 'push-transform', 'matrix' => $matrix];
        }$ops[] = ['type' => 'push-clip'] + $clip;
        if ($matrix) {
            $ops[] = ['type' => 'pop-transform'];
        }$ops[] = ['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 5.0 * $cw, 'height' => 3.0 * $ch, 'color' => '#ff0000'];
        $ops[] = ['type' => 'pop-clip'];
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer($cw, $ch), new MediaContext(ColorScheme::Dark, $density, false, false, false, new CellSize($cw, $ch)));
        $cells = TerminalCellSnapshot::normalize(implode("\n", $renderer->render(new DisplayList($ops), 5, 3)), 5, 3);
        $red = 0;
        foreach ($cells as $row) {
            foreach ($row as $cell) {
                if ([255, 0, 0] === $cell[2]) {
                    ++$red;
                }
            }
        }$this->assertSame($expected, $red);
    }

    public static function provideIntervals(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([[8, 16], [10, 20], [7, 13]] as [$cw,$ch]) {
                $point = ['x' => $cw / 2, 'y' => $ch / 2, 'width' => 0.0, 'height' => 0.0];
                $cases = [
                    'fractional-empty' => [$point, [], 0],
                    'aligned-empty' => [['x' => $cw, 'y' => $ch, 'width' => 0.0, 'height' => 0.0], [], 0],
                    'negative-origin' => [['x' => -$cw / 2, 'y' => -$ch / 2, 'width' => 0.0, 'height' => 0.0], [], 0],
                    'zero-width' => [array_replace($point, ['height' => 2.0 * $ch]), [], 0],
                    'zero-height' => [array_replace($point, ['width' => 2.0 * $cw]), [], 0],
                    'ignored-axes' => [$point + ['clip-x' => false, 'clip-y' => false], [], 15],
                    'left-edge-only' => [$point + ['clip-right' => false, 'clip-y' => false], [], 15],
                    'right-edge-only' => [$point + ['clip-left' => false, 'clip-y' => false], [], 3],
                    'ignored-x' => [array_replace($point, ['height' => $ch / 10, 'clip-x' => false]), [], 5],
                    'ignored-y' => [array_replace($point, ['width' => $cw / 10, 'clip-y' => false]), [], 3],
                    'small-positive' => [array_replace($point, ['width' => $cw / 10, 'height' => $ch / 10]), [], 1],
                    'translated-empty' => [
                        ['x' => 0.0, 'y' => 0.0, 'width' => 0.0, 'height' => 0.0],
                        [1.0, 0.0, 0.0, 1.0, $cw / 2, $ch / 2],
                        0,
                    ],
                    'translated-positive' => [
                        ['x' => 0.0, 'y' => 0.0, 'width' => $cw / 10, 'height' => $ch / 10],
                        [1.0, 0.0, 0.0, 1.0, $cw / 2, $ch / 2],
                        1,
                    ],
                ];
                foreach ($cases as $name => [$clip,$matrix,$expected]) {
                    yield $density->value.'-'.$cw.'x'.$ch.'-'.$name => [$clip, $matrix, $expected, $density, $cw, $ch];
                }
            }
        }
    }

    public function testPoppingAnEmptyClipRestoresTheOuterClip()
    {
        $list = new DisplayList([
            ['type' => 'push-clip', 'x' => 0.0, 'y' => 0.0, 'width' => 16.0, 'height' => 16.0],
            ['type' => 'push-clip', 'x' => 4.0, 'y' => 8.0, 'width' => 0.0, 'height' => 0.0],
            ['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 40.0, 'height' => 48.0, 'color' => 'red'],
            ['type' => 'pop-clip'],
            ['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 40.0, 'height' => 48.0, 'color' => '#00ff00'],
            ['type' => 'pop-clip'],
        ]);
        $lines = (new DisplayListRenderer())->render($list, 5, 3);
        $cells = TerminalCellSnapshot::normalize(implode("\n", $lines), 5, 3);
        $green = 0;
        foreach ($cells as $row) {
            foreach ($row as $cell) {
                if ([0, 255, 0] === $cell[2]) {
                    ++$green;
                }
            }
        }$this->assertSame(2, $green);
    }
}
