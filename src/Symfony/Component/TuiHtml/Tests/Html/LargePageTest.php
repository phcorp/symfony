<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

/**
 * What the renderer keeps from frame to frame so that large pages draw fast follows what changes.
 */
final class LargePageTest extends TestCase
{
    public function testTheRowsOfAHorizontalGradientArePaintedOnlyWhereItsImageIs()
    {
        [, $terminal] = $this->render('<div style="height: 6; background: linear-gradient(to right, #ff0000, #0000ff) no-repeat; background-size: 100% 2">x</div><p>after</p>', 20, 10);
        $buffer = new ScreenBuffer(20, 10);
        $buffer->write($terminal->getOutput());
        $rows = explode("\n", $buffer->getStyledScreen());
        // The two rows of the image are the same, the text aside; below it, the color of the box only, not the gradient.
        // The second cell, the average of its pixels in Chrome
        $this->assertStringContainsString('48;2;236;0;19m', $rows[0]);
        // From the second cell on: the first holds the text, its style written with the color of its glyph
        $this->assertSame(substr($rows[0], strpos($rows[0], "\e[0m")), substr($rows[1], strpos($rows[1], "\e[0m")));
        foreach ([2, 3, 4, 5] as $row) {
            $this->assertStringNotContainsString('48;2;236;0;19m', $rows[$row]);
        }
    }

    private function render(string $html, int $columns = 20, int $rows = 5): array
    {
        $terminal = new VirtualTerminal($columns, $rows);
        $tui = new Tui(null, $terminal);
        $view = (new HtmlBuilder())->build($html);
        $view->mount($tui);
        $tui->start();
        $tui->processRender();

        return [$tui, $terminal, $view];
    }
}
