<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Content;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Content\ContentLayout;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\Tui\Render\SgrCodec;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\TuiHtml\Content\CellDisplayList;
use Symfony\Component\TuiHtml\Internal\TerminalHyperlink;
use Symfony\Component\TuiHtml\Internal\TextMarkers;
use Symfony\Component\TuiHtml\Render\CellBuffer;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\MediaContext;

class CellDisplayListTest extends TestCase
{
    public function testCoverageWideGraphemesColorsAndHiddenCells()
    {
        $list = new CellDisplayList()->convert(["A\u{0301}界\x1b[7m \x1b[0;44;8msecret"], 20, 1, Color::hex('#eeeeee'), Color::hex('#111111'));
        $operations = $list->getOperations();
        $texts = array_values(array_filter($operations, static fn ($op) => 'text' === $op['type']));
        $this->assertSame(["A\u{0301}", '界', ' '], array_column($texts, 'text'));
        $this->assertSame(16.0, $texts[1]['width']);
        $this->assertSame('#eeeeee', $texts[2]['color']);
        $this->assertTrue($texts[2]['reverse']);
        $rectangles = array_values(array_filter($operations, static fn ($op) => 'rectangle' === $op['type']));
        $this->assertCount(6, $rectangles);
        $this->assertSame('#0000ee', $rectangles[0]['color']);
        $this->assertStringNotContainsString("\x1b", json_encode($operations, \JSON_UNESCAPED_UNICODE));
    }

    public function testUnderlineHyperlinkBlinkAndCaretRemainSemantic()
    {
        $list = new CellDisplayList()->convert(["\x1b]8;;https://example.org\x07\x1b[4:3;58;2;255;0;0;5mX\x1b_pi:c1\x07"], 4, 1, Color::hex('#eeeeee'), Color::hex('#111111'));
        $text = $list->getOperations()[0];
        $this->assertSame('https://example.org', $text['href']);
        $this->assertSame('wavy', $text['text-decoration-style']);
        $this->assertSame('#ff0000', $text['text-decoration-color']);
        $this->assertStringContainsString('blink', $text['text-decoration-line']);
        $this->assertSame('caret', $list->getOperations()[1]['type']);
        $lines = new DisplayListRenderer()->render($list, 4, 1);
        $this->assertStringContainsString("\x1b]8;;https://example.org\x07", $lines[0]);
        $this->assertStringContainsString(';5', $lines[0]);
    }

    public function testUnderlineColorsInBothForms()
    {
        foreach (["\x1b[4;58;5;21mX", "\x1b[4;58:5:21mX", "\x1b[4;58;2;0;0;255mX", "\x1b[4;58:2::0:0:255mX", "\x1b[4;58:2:0:0:255mX"] as $line) {
            $text = new CellDisplayList()->convert([$line], 4, 1, Color::hex('#eeeeee'), Color::hex('#111111'))->getOperations()[0];
            $this->assertSame('#0000ff', $text['text-decoration-color'], $line);
        }
    }

    public function testTheChannelsOfAnUnderlineColorAreNotItsStyle()
    {
        foreach (["\x1b[4;58:2::20:4:2mX" => '#140402', "\x1b[4;58:2::4:3:0mX" => '#040300', "\x1b[4;58:2::104:5:0mX" => '#680500', "\x1b[4;58;2;4;4;4mX" => '#040404'] as $line => $color) {
            $text = new CellDisplayList()->convert([$line], 4, 1, Color::hex('#eeeeee'), Color::hex('#111111'))->getOperations()[0];
            $this->assertSame('solid', $text['text-decoration-style'], $line);
            $this->assertSame($color, $text['text-decoration-color'], $line);
        }
        $text = new CellDisplayList()->convert(["\x1b[4:4;58:2::4:3:0mX"], 4, 1, Color::hex('#eeeeee'), Color::hex('#111111'))->getOperations()[0];
        $this->assertSame('dotted', $text['text-decoration-style']);
        foreach (["\x1b[4:3:0mX" => 'wavy', "\x1b[04:4mX" => 'dotted'] as $line => $style) {
            $text = new CellDisplayList()->convert([$line], 4, 1, Color::hex('#eeeeee'), Color::hex('#111111'))->getOperations()[0];
            $this->assertSame($style, $text['text-decoration-style'], $line);
        }
    }

    public function testNativeLinkIdsAndFragmentTargetsRemainSemantic()
    {
        $first = TerminalHyperlink::opening('https://example.org', 'native-first');
        $second = TerminalHyperlink::opening('#target', 'native-second');
        $this->assertSame("\x1b]8;id=native-first;https://example.org\x07", $first);
        $this->assertSame("\x1b]8;tui-fragment:id=native-second;#target\x07", $second);
        $list = new CellDisplayList()->convert([$first.'A'.$second.'B'."\x1b]8;;\x07"], 2, 1, Color::hex('#eeeeee'), Color::named('default'));
        $this->assertSame(['https://example.org', '#target'], array_column($list->getOperations(), 'href'));
        $this->assertSame(['native-first', 'native-second'], array_column($list->getOperations(), 'link-id'));
        $lines = new DisplayListRenderer()->render($list, 2, 1);
        $this->assertStringContainsString($first, $lines[0]);
        $this->assertStringContainsString($second, $lines[0]);
        $operations = $list->getOperations();
        foreach (['bad:field', 'bad;field', "bad\x1b[31m", "bad\x07", "bad\r\n", "bad;\x1b]8;;https://invalid.example\x07"] as $id) {
            $operations[0]['link-id'] = $id;
            $lines = implode('', new DisplayListRenderer()->render(new DisplayList($operations), 2, 1));
            $this->assertStringNotContainsString('id=bad', $lines);
            $this->assertStringNotContainsString('https://invalid.example', $lines);
            $this->assertStringContainsString("\x1b]8;;https://example.org\x07", $lines);
        }
    }

    public function testReverseKeepsTheActualParentBackdropAndDimIsOpacity()
    {
        $native = new CellDisplayList()->convert(["\x1b[7mX\x1b[0;2mY"], 4, 1, Color::hex('#eeeeee'), Color::hex('#000000'));
        $this->assertSame('push-opacity', $native->getOperations()[1]['type']);
        $this->assertSame(400, $native->getOperations()[2]['font-weight']);
        new ContentLayout(16, $native);
        $operations = [['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 32.0, 'height' => 16.0, 'color' => '#0000ee'], ...$native->getOperations()];
        $lines = new DisplayListRenderer()->render(new DisplayList($operations), 4, 1);
        $buffer = new CellBuffer(4, 1, true);
        $buffer->writeAnsiLines($lines);
        $cells = iterator_to_array($buffer->getCoveredCells());
        $this->assertSame('#0000ee', $buffer->getBackgroundColor(0, 0)->toHex());
        $this->assertSame(SgrCodec::ATTR_REVERSE, $cells[0]['attributes'] & SgrCodec::ATTR_REVERSE);
        $this->assertSame(SgrCodec::ATTR_DIM, $cells[1]['attributes'] & SgrCodec::ATTR_DIM);
    }

    public function testKnownScaledMarkerBecomesPortableTextAndReservedGeometry()
    {
        $marker = TextMarkers::scaled('Hi', 2);
        $list = new CellDisplayList()->convert([$marker.'    ', '    '], 4, 2, Color::hex('#eeeeee'), Color::hex('#000000'));
        $texts = array_values(array_filter($list->getOperations(), static fn ($op) => 'text' === $op['type'] && ' ' !== $op['text']));
        $this->assertSame(['H', 'i'], array_column($texts, 'text'));
        $this->assertSame([32.0, 32.0], array_column($texts, 'font-size'));
        $this->assertSame([0.0, 16.0], array_column($texts, 'x'));
        new ContentLayout(32, $list);
        $lines = new DisplayListRenderer(new TerminalTextMeasurer(8, 16, true), new MediaContext())->render($list, 4, 2);
        // The portable list is valid independently; transport opt-in remains a backend decision.
        $this->assertCount(2, $lines);
    }

    public function testUnknownVisualProtocolFailsExplicitly()
    {
        $this->expectException(\InvalidArgumentException::class);
        new CellDisplayList()->convert(["\x1bPqopaque-sixel\x1b\\"], 4, 1, Color::hex('#eeeeee'), Color::hex('#000000'));
    }
}
