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
use Symfony\Component\Tui\Tui as NativeTui;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Tests\Fixtures\CpuTime;

/**
 * The lines of a text beside a float or a drop cap on the rows they are drawn on, below the rows of line-height and
 * of ruby.
 */
final class FloatRowsTest extends TestCase
{
    use CpuTime;

    public function testAFloatIsDrawnOverItsColumnsOnly()
    {
        [$screen, $view, $output] = $this->mount('<div style="background: #ff0000"><span style="float: left; width: 3ch">F</span><a href="https://x.test/">abcdefghij</a></div>');
        $this->assertSame('F   abcdefghij', rtrim($screen[0]), 'The text beside it after its columns.');
        // Nor does it hide what is under its blank cells there, and the style after it is as it was
        $this->assertSame(array_fill(0, 20, '#ff0000'), self::backgrounds($output));
        // Not in the link beside it, which goes on after it
        $this->assertSame([...array_fill(0, 4, null), ...array_fill(0, 10, 'https://x.test/')], array_map(static fn (int $col): ?string => $view->hrefAt(0, $col), range(0, 13)));

        // The cursor once, at its column beside it
        [, , $output] = $this->mount('<span style="float: left; width: 3ch">F</span><input id="field" value="xy" style="width: 5ch">', 'field');
        $this->assertSame(1, substr_count($output, "\x1b[?25h"));
        $this->assertStringEndsWith("\x1b[7G\x1b]12;#e5e5e5\x07\x1b[1 q\x1b[?25h\x1b[?2026l", $output);

        // A tab as many columns as it is drawn in, at the stops of the block, like Chrome (8.03 columns in)
        $this->assertSame('F   a   bc', rtrim($this->mount('<pre style="margin: 0"><span style="float: left; width: 3ch">F</span>a'."\t".'bc</pre>')[0][0]));

        // Past the edges of the row: cut to it, like Chrome
        $this->assertSame('G abc              H', $this->mount('<div><span style="float: left; margin-left: -1ch">FG</span>abc <span style="float: right; margin-right: -1ch">HI</span></div>')[0][0]);
    }

    public function testTheRowsOfRubyAnnotationsCountBesideAFloat()
    {
        $screen = $this->render('<style>.f { float: left; width: 4ch; height: 2; border: 1px solid } p { margin: 0 }</style><div><div class="f">F</div><p>one <ruby>東<rt>tō</rt></ruby> two three four</p></div>', 20);
        // Its F, past its two rows of borders, over its bottom border, like CSS overflow: visible
        $this->assertSame(['┌──┐     tō', '└F─┘ one 東 two', 'three four'], array_map('rtrim', \array_slice($screen, 0, 3)), 'The line below the float takes the whole width.');
    }

    public function testAClearedRowIsAsWideAsTheBlockUnderTheFloatsItClears()
    {
        $this->assertSame(['F', '', '', 'ab'], array_map(rtrim(...), \array_slice($this->render('<div style="float: left; width: 5ch; height: 3">F</div><div style="clear: both; margin-top: 2; display: flex"><span>a</span><span>b</span></div>', 20), 0, 4)));
    }

    public function testTheFloatsAClearedBlockClearsAreDrawnOverTheRowsOfItsMargin()
    {
        $this->assertSame(['               R', '               R', '               R', 'ab'], array_map(rtrim(...), \array_slice($this->render('<div style="float: right; width: 5ch; height: 3">R<br>R<br>R</div><div style="clear: both; margin-top: 2; display: flex"><span>a</span><span>b</span></div>', 20), 0, 4)));
        $this->assertSame(['', '', 'ab             R', '               R', '               R'], array_map(rtrim(...), \array_slice($this->render('<div style="float: right; width: 5ch; height: 3">R<br>R<br>R</div><div style="clear: left; margin-top: 2; display: flex"><span>a</span><span>b</span></div>', 20), 0, 5)), 'An unmatched clear allows the leading margin to collapse through the host.');
    }

    /**
     * @return array{list<string>, HtmlView, string}
     */
    private function mount(string $html, ?string $focus = null): array
    {
        $terminal = new VirtualTerminal(20, 3);
        $tui = new Tui(null, $terminal);
        $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build($html)->mount($tui);
        $tui->start();
        $tui->processRender();
        if (null !== $focus) {
            $view->getSession()->focus($view->getById($focus));
            $tui->requestRender();
            $tui->processRender();
        }
        $output = $terminal->getOutput();
        $buffer = new ScreenBuffer(20, 3);
        $buffer->write($output);
        $tui->stop();

        return [explode("\n", $buffer->getScreen()), $view, $output];
    }

    /**
     * The background color of each cell of the first row, '' for none.
     *
     * @return list<string>
     */
    private static function backgrounds(string $output): array
    {
        $buffer = new ScreenBuffer(20, 3);
        $buffer->write($output);
        $cells = [];
        $background = '';
        foreach (preg_split('/(\e\[[0-9;]*m)/', explode("\n", $buffer->getStyledScreen())[0], -1, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY) as $part) {
            if (preg_match('/^\e\[([0-9;]*)m$/', $part, $code)) {
                if (preg_match('/(?:^|;)48;2;(\d+);(\d+);(\d+)/', $code[1], $rgb)) {
                    $background = \sprintf('#%02x%02x%02x', $rgb[1], $rgb[2], $rgb[3]);
                } elseif (preg_match('/(?:^|;)(?:0|49)?$/', $code[1])) {
                    $background = '';
                }
                continue;
            }
            array_push($cells, ...array_fill(0, mb_strlen($part), $background));
        }

        return $cells;
    }

    /**
     * @return list<string>
     */
    private function frame(Tui $tui, int $columns, int $rows): array
    {
        $root = \Closure::bind(fn () => $this->root, $tui, NativeTui::class)();

        return $tui->getRenderer()->renderFrame($root, $columns, $rows)->toArray();
    }

    private function render(string $html, int $columns, int $rows = 8): array
    {
        $terminal = new VirtualTerminal($columns, $rows);
        $tui = new Tui(null, $terminal);
        \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build($html)->mount($tui);
        $tui->start();
        $tui->processRender();
        $buffer = new ScreenBuffer($columns, $rows);
        $buffer->write($terminal->consumeOutput());

        return explode("\n", $buffer->getScreen());
    }
}
