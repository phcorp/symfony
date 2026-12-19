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
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RoundedClipPolicyTest extends TestCase
{
    public function testRoundedCellEnvelopePreservesNestedClipsAndWholeGraphemesInBothDensities()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(8, 2, ColorScheme::Dark, $density));
            $outer = ['type' => 'push-clip', 'x' => 8.0, 'y' => 0.0, 'width' => 24.0, 'height' => 16.0];
            $inner = ['type' => 'push-clip', 'x' => 0.0, 'y' => 0.0, 'width' => 24.0, 'height' => 16.0];
            $text = ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'text' => "界a\u{0301}Z", 'color' => 'red', 'font-size' => 16.0];
            $ops = [$outer, $inner, $text, ['type' => 'pop-clip'], ['type' => 'pop-clip']];
            $expected = $renderer->render(new DisplayList($ops), 8, 2);
            $ops[0]['radii'] = $ops[1]['radii'] = [[8.0, 8.0], [8.0, 8.0], [8.0, 8.0], [8.0, 8.0]];
            $actual = $renderer->render(new DisplayList($ops), 8, 2);
            self::assertSame($expected, $actual);
            self::assertStringContainsString("a\u{0301}", AnsiUtils::stripAnsiCodes(implode('', $actual)));
            self::assertStringNotContainsString('界', AnsiUtils::stripAnsiCodes(implode('', $actual)));
            self::assertStringNotContainsString('Z', AnsiUtils::stripAnsiCodes(implode('', $actual)));
        }
    }

    public function testSmallRoundedBorderKeepsExistingTerminalCornerGlyphs()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $metrics = new TerminalTextMeasurer();
            $context = new \Symfony\Component\HtmlRenderer\RenderingContext(100, 100, $metrics, null, new \Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics($metrics));
            $result = new \Symfony\Component\HtmlRenderer\HtmlRenderer()->render('<style>html,body{margin:0}div{width:32px;height:16px;border:1px solid red;border-radius:4px}</style><div></div>', $context);
            $lines = new DisplayListRenderer($metrics, new MediaContext(10, 5, ColorScheme::Dark, $density))->render($result->getDisplayList(), 10, 5);
            self::assertSame('╭────╮', rtrim(AnsiUtils::stripAnsiCodes($lines[0])));
            self::assertSame('╰────╯', rtrim(AnsiUtils::stripAnsiCodes($lines[2])));
        }
    }
}
