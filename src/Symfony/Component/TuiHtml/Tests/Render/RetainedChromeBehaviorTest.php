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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\ArrayLineBuffer;
use Symfony\Component\Tui\Render\ChromeApplier;
use Symfony\Component\Tui\Render\ConcatenatedLineBuffer;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Style\Border;
use Symfony\Component\Tui\Style\Padding;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\TextAlign;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class RetainedChromeBehaviorTest extends TestCase
{
    public function testOriginalBoxedLineWidthsMatchTheirActualOutput()
    {
        $applier = new ChromeApplier(new Renderer()->resolveStyle(...));
        foreach ([new Style(new Padding(1, 2, 1, 3)), new Style(new Padding(0, 1, 0, 1), Border::from([1])), new Style(null, Border::from([0, 2, 1, 1]))] as $style) {
            $result = $applier->apply(new ArrayLineBuffer(['Content', '', 'A wider line of text', 'Content']), 30, $style, new TextWidget('test'));
            $measured = max(\array_map(AnsiUtils::visibleWidth(...), $result->toArray()));
            $this->assertSame($measured, $result->getMaxVisibleWidth());
            $this->assertSame(30, $measured);
            $plain = AnsiUtils::stripAnsiCodes(implode("\n", $result->toArray()));
            $this->assertSame(2, substr_count($plain, 'Content'));
            $this->assertStringContainsString('A wider line of text', $plain);
        }
    }

    #[DataProvider('provideSupportedUniformBoxes')]
    public function testSupportedChromePreservesNativeLineContent(Style $style)
    {
        $lines = ["\x1b[31mred\x1b[0m     ", 'plain   ', '        '];
        $applier = new ChromeApplier(new Renderer()->resolveStyle(...));
        $result = $applier->apply(new ArrayLineBuffer($lines), 20, $style, new TextWidget('test'));
        foreach ($result as $line) {
            $this->assertSame(20, AnsiUtils::visibleWidth($line));
        }
        $this->assertSame(20, $result->getMaxVisibleWidth());
        $this->assertSame(['', 'red', 'plain', '', ''], \array_map(static fn (string $line): string => trim(AnsiUtils::stripAnsiCodes($line)), $result->toArray()));
    }

    public static function provideSupportedUniformBoxes(): iterable
    {
        yield 'padding' => [new Style(new Padding(1, 2, 1, 3))];
        yield 'background' => [new Style(Padding::all(1))->withBackground('blue')];
    }

    #[DataProvider('provideSupportedMixedBoxes')]
    public function testSupportedChromeKeepsOriginalMixedRunsAndTheirOrder(Style $style, string $wide = 'wider than the box, cut')
    {
        $runs = [['a', 'abcd'], ["\x1b[1mbold\x1b[0m    ", '        '], [$wide], ['xy      ']];
        $lines = new ConcatenatedLineBuffer([new ArrayLineBuffer($runs[0]), new ConcatenatedLineBuffer([new ArrayLineBuffer($runs[1]), new ArrayLineBuffer($runs[2])]), new ArrayLineBuffer($runs[3])]);
        $applier = new ChromeApplier(new Renderer()->resolveStyle(...));
        $flat = $applier->apply(new ArrayLineBuffer(array_merge(...$runs)), 16, $style, new TextWidget('test'))->toArray();
        $joined = $applier->apply($lines, 16, $style, new TextWidget('test'))->toArray();
        $this->assertSame($flat, $joined);
        $plain = \array_map(static fn (string $line): string => trim(AnsiUtils::stripAnsiCodes($line)), $joined);
        $this->assertSame(['a', 'abcd', 'bold', ''], \array_slice($plain, 0, 4));
        $this->assertStringStartsWith('short' === $wide ? 'short' : 'wider', $plain[4]);
        $this->assertSame('xy', $plain[5]);
    }

    public static function provideSupportedMixedBoxes(): iterable
    {
        yield 'padding' => [new Style(new Padding(0, 1, 0, 2))];
        yield 'centered' => [new Style()->withTextAlign(TextAlign::Center)];
        yield 'centered by a run' => [new Style()->withTextAlign(TextAlign::Center), 'short'];
    }

    public function testOriginalOversizeLinesAreEachTruncated()
    {
        $lines = ['0123456789abcdef', 'fedcba9876543210'];
        $style = new Style(Padding::all(1));
        $applier = new ChromeApplier(new Renderer()->resolveStyle(...));
        $result = $applier->apply(new ArrayLineBuffer($lines), 10, $style, new TextWidget('test'))->toArray();
        $this->assertSame(' 01234... ', $result[1]);
    }

    public function testNativeBuffersMeasureTheOriginalRepeatedWidthInputs()
    {
        $this->assertSame(5, (new ArrayLineBuffer(['ab', 'ab', '', 'abcde', 'ab']))->getMaxVisibleWidth());
        $this->assertSame(5, (new ArrayLineBuffer(['abcde', 'ab']))->getMaxVisibleWidth());
    }

    public function testOriginalBorderAndPaddingKeepTenVisibleColumns()
    {
        $applier = new ChromeApplier(new Renderer()->resolveStyle(...));
        foreach ([new Style(null, Border::all(1)), new Style(Padding::all(1))] as $style) {
            $result = $applier->apply(new ArrayLineBuffer(['a', 'b']), 10, $style, new TextWidget('test'));
            $lines = $result->toArray();
            $this->assertCount(4, $lines);
            $this->assertSame(10, $result->getMaxVisibleWidth());
            foreach ($lines as $line) {
                $this->assertSame(10, AnsiUtils::visibleWidth($line));
            }
            $this->assertStringContainsString('a', AnsiUtils::stripAnsiCodes($lines[1]));
            $this->assertStringContainsString('b', AnsiUtils::stripAnsiCodes($lines[2]));
        }
    }

    #[DataProvider('provideCssRowBounds')]
    public function testCssRowBoundsKeepTheirOwnSizingAndClippingContract(int $minimum, int $maximum, float $height, array $visible)
    {
        $metrics = new TerminalTextMeasurer();
        $html = '<!doctype html><style>html,body,pre,p{margin:0;font:16px/16px monospace;color:#eeeeee}#box{white-space:pre;width:32px;min-height:'.($minimum * 16).'px;max-height:'.($maximum * 16).'px;overflow:hidden}</style><pre id="box">a'."\n".'b'."\n".'cc'."\n".'dd</pre><p id="after">After</p>';
        $result = new HtmlRenderer()->render($html, new RenderingContext(80, 160, $metrics, null, new TerminalLayoutMetrics($metrics), null, [], ''));
        $this->assertSame($height, $result->getBounds($result->getDocument()->getElementById('box'))[0]->height);
        $this->assertSame($height, $result->getBounds($result->getDocument()->getElementById('after'))[0]->y);
        $lines = new DisplayListRenderer($metrics)->render($result->getDisplayList(), 10, 10);
        $screen = new ScreenBuffer(10, 10);
        $screen->write(implode("\r\n", $lines));
        $plain = explode("\n", $screen->getScreen());
        $this->assertSame($visible, \array_map(rtrim(...), \array_slice($plain, 0, \count($visible))));
    }

    public static function provideCssRowBounds(): iterable
    {
        yield 'minimum wins over smaller maximum' => [5, 3, 80.0, ['a', 'b', 'cc', 'dd', '', 'After']];
        yield 'maximum clips without a larger minimum' => [0, 3, 48.0, ['a', 'b', 'cc', 'After']];
    }
}
