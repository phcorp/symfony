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
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class OpaqueBackdropTest extends TestCase
{
    #[DataProvider('densities')]
    public function testAnOpaqueOverlayPaintsEveryAllocatedCellAndOccludesEarlierInk(Density $density)
    {
        $operations = [
            ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'text' => 'ab', 'color' => '#ffffff'],
            ['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 32.0, 'height' => 32.0, 'color' => '#202020'],
        ];
        $list = new DisplayList($operations);
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(4, 2)->withDensity($density));
        $visible = new ScreenBuffer(4, 2);
        $visible->write(implode("\r\n", $renderer->render(new DisplayList([$operations[0]]), 4, 2)));
        self::assertSame('ab  ', implode('', array_column($visible->getCells()[0], 'char')));
        $lines = $renderer->render($list, 4, 2);
        self::assertCount(2, $lines);
        $screen = new ScreenBuffer(4, 2);
        $screen->write(implode("\r\n", $lines));
        $cells = $screen->getCells();
        self::assertCount(2, $cells);
        foreach ($cells as $row) {
            self::assertCount(4, $row);
            foreach ($row as $cell) {
                self::assertSame(' ', $cell['char']);
                self::assertStringContainsString('48;2;32;32;32', $cell['style']);
            }
        }
        self::assertSame($operations, $list->getOperations());
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
