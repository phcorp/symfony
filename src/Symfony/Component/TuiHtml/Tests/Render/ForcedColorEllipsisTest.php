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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class ForcedColorEllipsisTest extends TestCase
{
    public function testGeneratedMarkerKeepsItsOwnerOptOutAndClipsTheFullSourceRun()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="width:24px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;color:blue;forced-color-adjust:none">a<span style="color:red">bcdef</span></div>');
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(80, 32, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16), [], 'html,body,div{display:block;margin:0}'));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn ($op) => 'text' === $op['type']));
        self::assertSame(['a', 'bcdef', '…'], array_column($text, 'text'));
        self::assertSame('blue', $text[2]['color']);
        self::assertSame(16., $text[2]['x']);
        foreach ($text as $op) {
            self::assertSame('none', $op['forced-color-adjust']);
        }
        self::assertSame($source, $document->saveHtml());
        $lines = (new DisplayListRenderer(new TerminalTextMeasurer(), (new MediaContext())->withForcedColors()))->render($result->getDisplayList(), 10, 2);
        self::assertSame('ab…', trim(AnsiUtils::stripAnsiCodes(implode("\n", $lines))));
        $screen = new ScreenBuffer();
        $screen->write(implode("\n", $lines));
        $cells = $screen->getCells();
        self::assertStringContainsString('38;2;0;0;255', $cells[0][0]['style']);
        self::assertStringContainsString('38;2;255;0;0', $cells[0][1]['style']);
        self::assertSame('…', $cells[0][2]['char']);
        self::assertStringContainsString('38;2;0;0;255', $cells[0][2]['style']);
        self::assertSame(' ', $cells[0][3]['char']);
    }
}
