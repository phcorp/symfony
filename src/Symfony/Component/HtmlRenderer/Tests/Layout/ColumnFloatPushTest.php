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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class ColumnFloatPushTest extends TestCase
{
    public function testEachColumnEndPushesItsFloat()
    {
        // Each float crosses the end of its column once the floats before it are pushed: the line before it ends that column
        $result = $this->render(8, new ColumnFloatPushMetrics());
        foreach (range(1, 7) as $i) {
            $this->assertSame(65.0 * $i, $result->getFirstBounds($result->getDocument()->getElementById('f'.$i))->x, 'Float '.$i);
            $this->assertSame(65.0 * ($i - 1), $result->getFirstBounds($result->getDocument()->getElementById('m'.$i))->x, 'Line before float '.$i);
        }
    }

    public function testTheLayoutsOfARowAreBounded()
    {
        // Each push lays the row out again: past the bound, twice the floats and columns cost about twice as much
        $counts = [];
        foreach ([16, 32] as $floats) {
            $this->render($floats, $metrics = new ColumnFloatPushMetrics());
            $counts[] = $metrics->calls;
        }
        $this->assertLessThan(2.5 * $counts[0], $counts[1]);
    }

    private function render(int $floats, ColumnFloatPushMetrics $metrics): RenderingResult
    {
        $image = 'data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 width=%2730%27 height=%2730%27/%3E';
        $flow = '';
        foreach (range(1, $floats) as $i) {
            $flow .= str_repeat('l<br>', 4).'<img id="f'.$i.'" src="'.$image.'" style="float:left;width:20px;height:60px"><span id="m'.$i.'">m</span><br>';
        }
        $width = 65 * ($floats + 1);

        return (new HtmlRenderer())->render('<!doctype html><style>body{margin:0;font:16px/20px monospace}p{margin:0}</style><div style="columns:'.($floats + 1).';column-gap:0;width:'.$width.'px;height:100px;column-fill:auto"><p>'.$flow.'z</p></div>', new RenderingContext($width, 400, null, null, $metrics));
    }
}

/**
 * Counts the lengths the layout constrains, which each layout of the row does again.
 */
final class ColumnFloatPushMetrics implements LayoutMetricsInterface
{
    public int $calls = 0;

    public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
    {
        return $resolved;
    }

    public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
    {
        ++$this->calls;

        return $length;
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
}
