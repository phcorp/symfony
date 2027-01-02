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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\FloatShapeParser;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\FloatShapeGeometry;
use Symfony\Component\HtmlRenderer\Layout\FlowGeometry;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class FloatShapeGeometryTest extends TestCase
{
    public function testOriginalCircleProfilesUseThePhysicalCellRatio()
    {
        $this->assertSame([11, 12, 12, 12, 12, 11], $this->profile('circle()', 12, 6, 'left'));
        $this->assertSame([11, 12, 12, 12, 12, 11], $this->profile('circle()', 12, 6, 'right'));
        $this->assertSame([0, 3, 3, 3, 3, 0], $this->profile('circle(3ch at 0% 50%)', 10, 6, 'left'));
        $this->assertSame([3, 3, 3, 3, 3, 3], $this->profile('circle(3ch at 0% 50%)', 10, 6, 'left', [], [], [], 8));
    }

    public function testOriginalEllipseProfilesKeepTheirCenters()
    {
        $this->assertSame([7, 8, 8, 8, 8, 8, 8, 7], $this->profile('ellipse(50% 50%)', 8, 8, 'left'));
        $this->assertSame([0, 0, 4, 4], $this->profile('ellipse(4ch 4ch at 0% 100%)', 8, 4, 'left'));
        $this->assertSame([0, 0, 0, 0], $this->profile('ellipse(closest-side closest-side at 0% 50%)', 8, 4, 'left'));
    }

    public function testOriginalPolygonAndOversizedCoordinates()
    {
        $this->assertSame([2, 4, 6], $this->profile('polygon(100% 0,100% 100%,0 100%)', 6, 3, 'right'));
        $this->assertSame([6, 6, 6], $this->profile('polygon(100% 0,100% 100%,0 100%)', 6, 3, 'left'));
        $this->assertSame([6, 6, 6], $this->profile('polygon(0% 0%,1.0E+400% 0%,0% 100%)', 6, 3, 'left'));
    }

    public function testOriginalInsetCornersAndReferenceBoxes()
    {
        $this->assertSame([7, 8, 8, 8, 8, 8, 8, 8], $this->profile('inset(0 round 0 4ch 0 0 / 0 8ch 0 0)', 8, 8, 'left'));
        $this->assertSame([7, 8, 8, 8, 8, 8, 8, 7], $this->profile('inset(0 round 8ch / 16ch)', 8, 8, 'left'));
        $this->assertSame([0, 6, 6, 0], $this->profile('inset(2ch 2ch 2ch 0)', 8, 4, 'left'));
        $this->assertSame([8, 8, 8, 8], $this->profile('margin-box', 8, 4, 'left'));
        $this->assertSame([0, 6, 6, 0], $this->profile('border-box', 8, 4, 'left', [1, 2, 1, 0]));
        $this->assertSame([0, 0, 5, 0, 0], $this->profile('content-box', 8, 5, 'left', [1, 1, 1, 1], [0, 1, 0, 0], [1, 1, 1, 0]));
        $this->assertSame([0, 0, 0, 0], $this->profile('inset(50%)', 8, 4, 'left'));
    }

    public function testOnlyShapeEdgesRoundOutward()
    {
        foreach ([[8, 16], [16, 32]] as [$width, $height]) {
            $metrics = new TerminalLayoutMetrics(new TerminalTextMeasurer($width, $height));
            $this->assertSame((float) $width, $metrics->constrainLength(.125, 'shape-exclusion-width', false));
            $this->assertSame(2.0 * $width, $metrics->constrainLength(1.125 * $width, 'shape-exclusion-width', false));
            $this->assertSame((float) $width, $metrics->constrainLength(1.125 * $width, 'object-position', false));
            $this->assertSame(0.0, $metrics->constrainLength(0.0, 'shape-exclusion-width', false));
        }
    }

    private function profile(string $value, int $columns, int $rows, string $side, array $margin = [], array $border = [], array $padding = [], int $cellHeight = 16): array
    {
        $metrics = new TerminalLayoutMetrics(new TerminalTextMeasurer(8, $cellHeight));
        $definition = FloatShapeParser::parse($value);
        $insets = [0.0, 0.0, 0.0, 0.0];
        foreach (\array_slice([$margin, $border, $padding], 0, array_search($definition['box'], ['margin-box', 'border-box', 'padding-box', 'content-box'], true)) as $edges) {
            foreach ($edges as $i => $edge) {
                $insets[$i] += $edge * (0 === $i % 2 ? $cellHeight : 8);
            }
        }
        $reference = new Rect($insets[3], $insets[0], max(0.0, $columns * 8 - $insets[1] - $insets[3]), max(0.0, $rows * $cellHeight - $insets[0] - $insets[2]));
        $shape = FloatShapeGeometry::resolve($definition, $reference, static fn (string $token, float $base, bool $vertical): float => str_ends_with($token, '%') ? (float) $token / 100 * $base : (float) $token * 8, 0.0);
        $entry = ['side' => $side, 'bounds' => new Rect(0.0, 0.0, $columns * 8.0, $rows * $cellHeight)];
        if (null !== $shape) {
            $entry += ['shape' => $shape, 'shape-gap' => 0.0, 'shape-quantize' => static fn (float $distance): float => $metrics->constrainLength($distance, 'shape-exclusion-width', false)];
        }
        $profile = [];
        for ($row = 0; $row < $rows; ++$row) {
            [$left, $room] = FlowGeometry::interval([$entry], 0.0, $row * $cellHeight, $columns * 8.0, $cellHeight, true);
            $profile[] = (int) (('left' === $side ? $left : $columns * 8 - $room) / 8);
        }

        return $profile;
    }
}
