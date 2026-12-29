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
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\Text\TextSelection;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class FigletPaintTest extends TestCase
{
    public function testSelectionKeepsTheFullSourceFontRunAcrossAllInkRows()
    {
        $metrics = new TerminalTextMeasurer();
        $selection = new TextSelection(0, 1, false, '#00ff00', '#0000ff');
        $box = new Box(null, 'inline-block', ['font-family' => 'small', 'font-size' => '16px', 'line-height' => '80px', 'color' => '#ffffff'], [], 'Hi', null, $selection);
        $list = (new Painter($metrics))->paint((new LayoutEngine($metrics))->layout($box, 160, 160));
        $ops = array_values(array_filter($list->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertNotEmpty($ops);
        foreach ($ops as $op) {
            $this->assertSame('Hi', $op['text']);
        }
        $buffer = new ScreenBuffer(20, 10);
        $buffer->write(implode("\r\n", (new DisplayListRenderer($metrics))->render($list, 20, 10)));
        $cells = $buffer->getCells();
        $this->assertSame('|', $cells[1][1]['char']);
        $this->assertStringContainsString('38;2;0;255;0', $cells[1][1]['style']);
        $this->assertSame('(', $cells[1][8]['char']);
        $this->assertStringContainsString('38;2;255;255;255', $cells[1][8]['style']);
        $this->assertSame('Hi', $box->text);
    }

    public function testSelectionDoesNotDuplicateTheShadowSilhouette()
    {
        $pictures = [];
        foreach ([null, new TextSelection(0, 1, false, '#00ff00', '#0000ff')] as $selection) {
            $metrics = new TerminalTextMeasurer();
            $box = new Box(null, 'inline-block', ['font-family' => 'small', 'font-size' => '16px', 'line-height' => '80px', 'color' => '#ffffff', 'text-shadow' => '16px 0 0 #ff0000'], [], 'Hi', null, $selection);
            $list = (new Painter($metrics))->paint((new LayoutEngine($metrics))->layout($box, 160, 160));
            $buffer = new ScreenBuffer(20, 10);
            $buffer->write(implode("\r\n", (new DisplayListRenderer($metrics))->render($list, 20, 10)));
            $pictures[] = \array_map(static fn (array $row): array => \array_slice($row, 11, 2), \array_slice($buffer->getCells(), 0, 5));
        }
        $this->assertSame($pictures[0], $pictures[1]);
        $this->assertNotSame(array_fill(0, 5, array_fill(0, 2, ['char' => ' ', 'style' => ''])), $pictures[0]);
    }
}
