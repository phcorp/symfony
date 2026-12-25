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

final class TerminalColumnCellPolicyTest extends TestCase
{
    public function testColumnTracksFitTheirAllocatedRoomAtDifferentDeviceMetrics()
    {
        foreach ([[8, 16], [8.5, 17.25], [16, 32]] as [$width, $height]) {
            $metrics = new TerminalLayoutMetrics(new TerminalTextMeasurer($width, $height));
            foreach ([15.0, 15.25, 15.5, 15.75, 16.0] as $cells) {
                $this->assertSame(floor($cells) * $width, $metrics->constrainLength($cells * $width, 'column-width', false));
                $this->assertSame(round($cells) * $width, $metrics->constrainLength($cells * $width, 'width', false));
            }
            $this->assertSame(0.0, $metrics->constrainLength(0.0, 'column-width', false));
        }
    }
}
