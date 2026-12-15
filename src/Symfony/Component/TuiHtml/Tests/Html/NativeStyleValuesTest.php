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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;
use Symfony\Component\TuiHtml\Tests\DataProvider\ProfilesTrait;

final class NativeStyleValuesTest extends TestCase
{
    use ProfilesTrait;

    #[DataProvider('profiles')]
    public function testEquivalentComputedStylesRemainStableAfterPainting(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount('<style>.same{padding:1lh 2ch;color:red}</style><div id="a" class="same">a</div><div id="b" class="same">b</div><div id="c" class="same" style="color:blue">c</div><div id="zero" style="height:0;overflow:hidden">x</div><div id="auto">x</div>', $density, $scale);
        try {
            $frame = $view->getSession()->render();
            $style = $frame->getComputedStyle($view->getById('a'));
            $this->assertSame($style, $frame->getComputedStyle($view->getById('b')));
            $frame->getDisplayList();
            $this->assertSame($style, $frame->getComputedStyle($view->getById('a')));
            $this->assertNotSame($style, $frame->getComputedStyle($view->getById('c')));
            $this->assertSame(0.0, $frame->getBounds($view->getById('zero'))[0]->height);
            $this->assertGreaterThan(0, $frame->getBounds($view->getById('auto'))[0]->height);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testTerminalDefaultForegroundKeepsTheInheritedBackground(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount('<div style="background:blue;color:red"><span style="color:default">text</span></div>', $density, $scale);
        try {
            $output = $terminal->consumeOutput();
            $cells = TerminalCellSnapshot::normalize($output, 40, 30, [229, 229, 229], [0, 0, 0]);
            foreach (str_split('text') as $column => $letter) {
                $this->assertSame($letter, $cells[0][$column][0]);
                $this->assertSame([229, 229, 229], $cells[0][$column][1]);
                $this->assertSame([0, 0, 255], $cells[0][$column][2]);
            }
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testExplicitCssResetsOverrideEarlierDeclarations(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount('<style>.value{writing-mode:vertical-rl;font-size:2em;caret-color:#ff0000}.reset{writing-mode:initial;font-size:initial;caret-color:auto}.unchanged{color:blue}</style><div id="reset" class="value reset">a</div><div id="unchanged" class="value unchanged">b</div>', $density, $scale);
        try {
            $frame = $view->getSession()->render();
            $reset = $frame->getComputedStyle($view->getById('reset'));
            $unchanged = $frame->getComputedStyle($view->getById('unchanged'));
            $this->assertSame('horizontal-tb', $reset['writing-mode'] ?? 'horizontal-tb');
            $this->assertSame('16px', $reset['font-size']);
            $this->assertSame('auto', $reset['caret-color'] ?? 'auto');
            $this->assertSame('vertical-rl', $unchanged['writing-mode']);
            $this->assertSame('32px', $unchanged['font-size']);
            $this->assertSame('#ff0000', $unchanged['caret-color']);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testTransparentTextKeepsBackgroundAndWideCharacterAdvances(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount('<div id="text" style="background:blue;color:transparent">ab<strong>一</strong>c</div>', $density, $scale);
        try {
            $output = $terminal->consumeOutput();
            $cells = TerminalCellSnapshot::normalize($output, 40, 30, [229, 229, 229], [0, 0, 0]);
            for ($column = 0; $column < 5; ++$column) {
                $this->assertSame(' ', $cells[0][$column][0]);
                $this->assertSame([0, 0, 255], $cells[0][$column][2]);
            }
            $text = $view->getById('text');
            $this->assertSame('transparent', $view->getSession()->render()->getComputedStyle($text->firstElementChild)['color']);
            $text->innerHTML = '<span style="color:default">ab</span>';
            $view->getRoot()->invalidate();
            $tui->requestRender();
            $tui->processRender();
            $output .= $terminal->consumeOutput();
            $cells = TerminalCellSnapshot::normalize($output, 40, 30, [229, 229, 229], [0, 0, 0]);
            $this->assertSame('a', $cells[0][0][0]);
            $this->assertSame('b', $cells[0][1][0]);
            $text->setAttribute('style', 'color:default');
            $view->getRoot()->invalidate();
            $tui->requestRender();
            $tui->processRender();
            $output .= $terminal->consumeOutput();
            $cells = TerminalCellSnapshot::normalize($output, 40, 30, [229, 229, 229], [0, 0, 0]);
            $this->assertSame('a', $cells[0][0][0]);
            $this->assertSame('b', $cells[0][1][0]);
            $this->assertSame([0, 0, 0], $cells[0][0][2]);
            $this->assertSame('ab', $text->textContent);
            $this->assertSame($text, $view->getById('text'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testPercentageHeightOffsetsFollowTheCssCascade(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount('<div style="height:20lh"><div id="text" style="min-height:calc(100% - 2lh);max-height:calc(50% + 1lh)">a</div></div>', $density, $scale);
        try {
            $session = $view->getSession();
            $text = $view->getById('text');
            $height = static fn (): float => $session->render()->getBounds($text)[0]->height;
            $this->assertEqualsWithDelta(18 * 16 * $scale, $height(), 0.001);
            $text->setAttribute('style', 'min-height:calc(100% - 2lh);max-height:calc(50% + 1lh);color:blue');
            $this->assertEqualsWithDelta(18 * 16 * $scale, $height(), 0.001);
            $text->setAttribute('style', 'min-height:80%;max-height:calc(50% + 1lh)');
            $this->assertEqualsWithDelta(16 * 16 * $scale, $height(), 0.001);
            $text->setAttribute('style', 'min-height:0;max-height:none');
            $this->assertEqualsWithDelta(16 * $scale, $height(), 0.001);
            $text->setAttribute('style', 'height:20lh;min-height:0;max-height:calc(50% + 1lh)');
            $this->assertEqualsWithDelta(11 * 16 * $scale, $height(), 0.001);
            $text->setAttribute('style', 'height:20lh;min-height:0;max-height:50%');
            $this->assertEqualsWithDelta(10 * 16 * $scale, $height(), 0.001);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    private function mount(string $html, Density $density, int $scale): array
    {
        $terminal = new VirtualTerminal(40, 30);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $view->mount($tui);
        $tui->start();
        $tui->processRender();

        return [$tui, $terminal, $view];
    }
}
