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
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class BackgroundOnlyInvertTest extends TestCase
{
    public function testBackgroundOnlyInvertChangesTheRectangleAndPreservesItsSurroundings()
    {
        $list = new DisplayList([
            ['type' => 'rectangle', 'x' => 0, 'y' => 0, 'width' => 24, 'height' => 16, 'color' => '#0000ff'],
            ['type' => 'push-filter', 'functions' => [['invert', 1.0]]],
            ['type' => 'rectangle', 'x' => 8, 'y' => 0, 'width' => 8, 'height' => 16, 'color' => '#123456'],
            ['type' => 'pop-filter'],
        ]);
        $lines = (new DisplayListRenderer())->render($list, 3, 1);
        $cells = TerminalCellSnapshot::normalize(implode("\r\n", $lines), 3, 1);
        self::assertSame([0, 0, 255], $cells[0][0][2]);
        self::assertSame([237, 203, 169], $cells[0][1][2]);
        self::assertSame($cells[0][0], $cells[0][2]);
    }

    public function testBackgroundOnlyInvertPreservesForcedColorsAndPaletteCapabilities()
    {
        $list = new DisplayList([
            ['type' => 'push-filter', 'functions' => [['invert', 1.0]]],
            ['type' => 'rectangle', 'x' => 0, 'y' => 0, 'width' => 8, 'height' => 16, 'color' => '#123456'],
            ['type' => 'pop-filter'],
        ]);
        $forced = new \Symfony\Component\TuiHtml\Style\MediaContext(1, 1, \Symfony\Component\TuiHtml\Style\ColorScheme::Dark, \Symfony\Component\TuiHtml\Style\Density::Regular, false, true);
        $lines = (new DisplayListRenderer(new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer(), $forced))->render($list, 1, 1);
        self::assertDoesNotMatchRegularExpression('/(?:38|48);(?:2|5);/', implode('', $lines));
        $limited = new \Symfony\Component\TuiHtml\Style\MediaContext(1, 1, \Symfony\Component\TuiHtml\Style\ColorScheme::Dark, \Symfony\Component\TuiHtml\Style\Density::Regular, false, false, false, null, false, 16);
        $lines = (new DisplayListRenderer(new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer(), $limited))->render($list, 1, 1);
        self::assertDoesNotMatchRegularExpression('/(?:38|48);(?:2|5);/', implode('', $lines));
    }

    public function testDecoratedBlankAndLinkedTextKeepReverseVideo()
    {
        foreach ([['text-decoration-line' => 'underline'], ['href' => 'https://example.test/link']] as $extra) {
            $list = new DisplayList([
                ['type' => 'push-filter', 'functions' => [['invert', 1.0]]],
                ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => isset($extra['href']) ? 'L' : ' ', 'color' => '#123456', ...$extra],
                ['type' => 'pop-filter'],
            ]);
            $lines = (new DisplayListRenderer())->render($list, 1, 1);
            $screen = new ScreenBuffer(1, 1);
            $screen->write(implode("\r\n", $lines));
            self::assertMatchesRegularExpression('/(?:^|;)7(?:;|$)/', str_replace(["\x1b[", 'm'], '', $screen->getCells()[0][0]['style']));
            if (isset($extra['href'])) {
                self::assertStringContainsString('https://example.test/link', implode('', $lines));
            }
        }
    }
}
