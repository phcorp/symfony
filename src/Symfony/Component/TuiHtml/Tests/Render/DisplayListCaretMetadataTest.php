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
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class DisplayListCaretMetadataTest extends TestCase
{
    public function testAutoShapeDoesNotDiscardManualAnimationOrColor()
    {
        foreach ([
            [[], '1'],
            [['blink' => false], '2'],
            [['color' => '#123456'], '1;#123456'],
            [['blink' => false, 'color' => '#123456'], '2;#123456'],
            [['shape' => 'underline', 'blink' => false, 'color' => '#123456'], '4;#123456'],
        ] as [$metadata, $payload]) {
            $operation = $metadata + ['type' => 'caret', 'x' => 0.0, 'y' => 0.0, 'width' => 1.0, 'height' => 16.0, 'color' => 'transparent'];
            if (!isset($metadata['color'])) {
                $operation['color'] = 'default';
            }
            $line = (new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext()))->render(new DisplayList([$operation]), 2, 1)[0];
            $this->assertStringContainsString(AnsiUtils::CURSOR_MARKER_PREFIX.$payload."\x07", $line);
        }
    }

    public function testForcedColorsLeaveTheCursorColorToTheTerminal()
    {
        $operation = ['type' => 'caret', 'x' => 0.0, 'y' => 0.0, 'width' => 1.0, 'height' => 16.0, 'color' => '#123456', 'shape' => 'underline', 'blink' => false];
        $line = (new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext()->withForcedColors(true)))->render(new DisplayList([$operation]), 2, 1)[0];
        $this->assertStringContainsString(AnsiUtils::CURSOR_MARKER_PREFIX."4\x07", $line);
        $this->assertStringNotContainsString('#123456', $line);
    }
}
