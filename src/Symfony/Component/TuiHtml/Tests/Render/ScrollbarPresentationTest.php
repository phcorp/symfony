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
use Symfony\Component\HtmlRenderer\Layout\ScrollbarGeometry;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class ScrollbarPresentationTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testSharedGeometryPreservesTheExistingIntegerRoundingMatrix(Density $density, int $scale, bool $vertical)
    {
        $media = new MediaContext()->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale));
        $measurer = new TerminalTextMeasurer($media->cellSize->width, $media->cellSize->height);
        $metrics = new TerminalLayoutMetrics($measurer);
        $cell = $vertical ? $measurer->cellHeight : $measurer->cellWidth;
        $cases = 0;
        for ($viewport = 1; $viewport <= 40; ++$viewport) {
            for ($content = $viewport; $content <= $viewport + 120; ++$content) {
                $maximum = $content - $viewport;
                foreach (array_unique([0, min(1, $maximum), intdiv($maximum, 2), max(0, $maximum - 1), $maximum]) as $offset) {
                    $length = $content > $viewport ? max(1, intdiv($viewport * $viewport + ($content >> 1), $content)) : $viewport;
                    $position = $content > $viewport ? intdiv($offset * ($viewport - $length) + ($content - $viewport >> 1), $content - $viewport) : 0;
                    $thumb = $metrics->constrainLength(ScrollbarGeometry::thumbLength($viewport * $cell, $viewport * $cell, $content * $cell), 'scrollbar-thumb-length', $vertical);
                    $thumbOffset = $metrics->constrainLength(ScrollbarGeometry::thumbOffset($viewport * $cell, $thumb, $viewport * $cell, $content * $cell, $offset * $cell), 'scrollbar-thumb-offset', $vertical);
                    $actualLength = (int) ($thumb / $cell);
                    $actualPosition = (int) ($thumbOffset / $cell);
                    $this->assertSame([$length, $position], [$actualLength, $actualPosition], \sprintf('viewport=%d content=%d offset=%d', $viewport, $content, $offset));
                    ++$cases;
                }
            }
        }
        $this->assertSame(23800, $cases);
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                foreach ([false, true] as $vertical) {
                    yield $density->value.' '.$scale.' '.($vertical ? 'vertical' : 'horizontal') => [$density, $scale, $vertical];
                }
            }
        }
    }
}
