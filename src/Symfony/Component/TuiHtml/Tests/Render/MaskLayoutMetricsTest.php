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
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class MaskLayoutMetricsTest extends TestCase
{
    public function testMaskIntrinsicRatioIsPreservedBeforeFinalCellQuantization()
    {
        foreach ([1, 2] as $scale) {
            $metrics = new TerminalLayoutMetrics(new TerminalTextMeasurer(8 * $scale, 16 * $scale));
            $width = $metrics->constrainLength(24, 'mask-intrinsic-width', false);
            $height = $metrics->constrainLength($width, 'mask-intrinsic-height', true);
            $this->assertSame(24.0 * $scale, $width);
            $this->assertSame($width, $height);
            $this->assertSame(32.0 * $scale, $metrics->constrainLength(32 * $scale, 'mask-size', false));
            $this->assertSame(32.0 * $scale, $metrics->constrainLength(32 * $scale, 'mask-size', true));
            $this->assertSame(24.0 * $scale, $metrics->constrainLength(24, 'background-intrinsic-width', false));
            $this->assertSame(32.0 * $scale, $metrics->constrainLength(24 * $scale, 'background-intrinsic-height', true));
        }
    }
}
