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
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class TerminalLayoutMetricsTest extends TestCase
{
    public function testAbsoluteUnitsKeepExistingCellConversionAtDifferentDensities()
    {
        foreach ([[8, 16], [16, 32]] as [$width, $height]) {
            $measure = new TerminalTextMeasurer($width, $height);
            $engine = new LayoutEngine($measure, new TerminalLayoutMetrics($measure));
            foreach ([['.125in', 2, 1], ['.375cm', 2, 1], ['3.75mm', 2, 1], ['15q', 2, 1], ['4.5pt', 1, 1], ['.375pc', 1, 1], ['6px', 1, 1], ['calc(.25in + 2pt)', 3, 2]] as [$length, $columns, $rows]) {
                $fragment = $engine->layout(new Box(null, 'block', ['width' => $length, 'height' => $length]), 1000, 1000);
                $this->assertSame((float) ($columns * $width), $fragment->bounds->width, $length);
                $this->assertSame((float) ($rows * $height), $fragment->bounds->height, $length);
            }
        }
    }

    public function testScriptBaselinesUseTerminalGlyphApproximation()
    {
        $metrics = new TerminalLayoutMetrics();
        $this->assertSame(0.0, $metrics->constrainLength(8.0, 'vertical-align-super', true));
        $this->assertSame(0.0, $metrics->constrainLength(-4.0, 'vertical-align-sub', true));
        $this->assertSame(16.0, $metrics->constrainLength(16.0, 'height', true));
    }

    public function testInlineBaselinesMatchTerminalPaintAndPointerCoordinates()
    {
        $metrics = new TerminalLayoutMetrics();
        $this->assertSame(0.0, $metrics->constrainLength(12.8, 'inline-baseline-position', true));
        $this->assertSame(16.0, $metrics->constrainLength(28.8, 'inline-baseline-position', true));
        $this->assertSame(-16.0, $metrics->constrainLength(-3.2, 'inline-baseline-position', true));
    }

    public function testUnitlessLengthsUseCellsAndPhysicalDensityIsExplicit()
    {
        $metrics = new TerminalLayoutMetrics();
        $this->assertSame(16.0, $metrics->resolveUnit(2, '', false, 2));
        $this->assertSame(32.0, $metrics->resolveUnit(2, '', true, 2));
        $this->assertSame(2.0, $metrics->resolveUnit(2, 'px', false, 2));
        $dense = new TerminalLayoutMetrics(new TerminalTextMeasurer(16, 32));
        $this->assertSame(32.0, $dense->resolveUnit(16, 'px', false, 16));
        $this->assertSame(16.0, $dense->resolveUnit(1, 'ch', false, 16));
    }

    public function testUsesExistingTerminalSpacingThresholdsBeforeLayout()
    {
        $metrics = new TerminalLayoutMetrics();
        $this->assertSame(8.0, $metrics->constrainLength(1, 'border-left-width', false));
        $this->assertSame(16.0, $metrics->constrainLength(1, 'border-top-width', true));
        $this->assertSame(0.0, $metrics->constrainLength(8, 'padding-top', true));
        $this->assertSame(16.0, $metrics->constrainLength(12, 'padding-top', true));
        $this->assertSame(8.0, $metrics->constrainLength(1, 'padding-left', false));
        $this->assertSame(0.0, $metrics->constrainLength(0, 'height', true));
    }

    public function testDistributesWholeCellsWithoutLosingTheSharedExtent()
    {
        $metrics = new TerminalLayoutMetrics();
        $this->assertSame([32.0, 24.0, 24.0], $metrics->distribute([80 / 3, 80 / 3, 80 / 3], false));
        $this->assertSame([16.0, 16.0, 24.0], $metrics->distribute([12.8, 20.0, 23.2], false));
    }

    public function testBackgroundIntrinsicPixelsKeepTheTerminalImageCellPolicy()
    {
        foreach ([[8.0, 16.0], [16.0, 32.0], [8.0, 32.0]] as [$width, $height]) {
            $metrics = new TerminalLayoutMetrics(new TerminalTextMeasurer($width, $height));
            $naturalWidth = $metrics->constrainLength(17.0, 'background-intrinsic-width', false);
            $this->assertSame(3 * $width, $naturalWidth);
            $this->assertSame(3 * $height, $metrics->constrainLength($naturalWidth * 37 / 17, 'background-intrinsic-height', true));
            $this->assertSame(0.0, $metrics->constrainLength(.1 * $width, 'background-position', false));
            $this->assertSame(1000 * $width, $metrics->constrainLength(10000 * $width, 'background-size', false));
            $this->assertSame(1000 * $width, $metrics->constrainLength(10000 * $width, 'image-object-size', false));
            $this->assertSame(1000 * $height, $metrics->constrainLength(10000 * $height, 'image-object-size', true));
            $this->assertSame(0.0, $metrics->constrainLength(0, 'image-object-size', true));
        }
    }
}
