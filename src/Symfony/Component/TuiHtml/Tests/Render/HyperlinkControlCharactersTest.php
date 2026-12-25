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
use Symfony\Component\TuiHtml\Internal\FragmentLink;
use Symfony\Component\TuiHtml\Internal\TerminalHyperlink;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;

final class HyperlinkControlCharactersTest extends TestCase
{
    public function testLinksWithoutAnIdCarryTheSanitizedTarget()
    {
        $lines = (new DisplayListRenderer())->render(new DisplayList([['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'link', 'color' => '#000000', 'href' => "https://example.com/\u{9c}\u{9b}2J\u{9d}0;owned\u{9c}"]]), 10, 1);
        $output = implode("\n", $lines);
        $this->assertDoesNotMatchRegularExpression('/\xc2[\x80-\x9f]/', $output);
        $this->assertStringContainsString("\x1b]8;;https://example.com/2J0;owned\x07", $output);
    }

    public function testOpeningWithoutAnIdKeepsTheProtocolOfAnonymousLinks()
    {
        $this->assertSame("\x1b]8;;https://example.com/2J\x07", TerminalHyperlink::opening("https://example.com/\u{9b}2J", ''));
        $this->assertSame("\x1b]8;;https://example.com/a\x07", TerminalHyperlink::opening('https://example.com/a', ''));
        $this->assertSame("\x1b]8;tui-fragment:id=;#a\x07", TerminalHyperlink::opening('#a', ''));
    }

    public function testFragmentTargetsRejectC1Controls()
    {
        $this->assertNull(FragmentLink::target("#a\u{9c}b"));
        $this->assertNull(TerminalHyperlink::opening("#a\u{9b}2J", 'id'));
        $this->assertSame('#été', FragmentLink::target('#été'));
    }
}
