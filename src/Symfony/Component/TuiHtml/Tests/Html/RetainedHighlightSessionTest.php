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
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class RetainedHighlightSessionTest extends TestCase
{
    #[DataProvider('densities')]
    public function testTheTextsAreDrawnInTheStyleOfTheirRules(Density $density)
    {
        $view = $this->build('<p>Find the needle in the Needle stack</p>', $density);
        $view->getSession()->highlight('found', 'needle');
        self::assertSame($this->cells("Find the \x1b[1mneedle\x1b[22m in the \x1b[1mNeedle\x1b[22m stack"), $this->text($view));
        $view->getSession()->highlight('found', 'needle', true);
        self::assertSame($this->cells("Find the \x1b[1mneedle\x1b[22m in the Needle stack"), $this->text($view));
        $view->getSession()->removeHighlight('found');
        self::assertSame($this->cells('Find the needle in the Needle stack'), $this->text($view));
    }

    #[DataProvider('densities')]
    public function testATextIsFoundAcrossInlineElementsAndWhitespace(Density $density)
    {
        $view = $this->build("<p>a <em>big</em>\n   cat</p>", $density);
        $view->getSession()->highlight('found', 'big cat');
        self::assertSame($this->cells("a \x1b[1m\x1b[3mbig\x1b[23m\x1b[22m\x1b[1m cat\x1b[22m"), $this->text($view));
    }

    #[DataProvider('densities')]
    public function testALaterHighlightIsOverTheOthers(Density $density)
    {
        $view = $this->build('<p>abcdef</p>', $density);
        $view->getSession()->highlight('found', 'abcd');
        $view->getSession()->highlight('other', 'cdef');
        self::assertSame($this->cells("\x1b[1mab\x1b[22m\x1b[1m\x1b[29m\x1b[55m\x1b[4mcd\x1b[24m\x1b[22m\x1b[29m\x1b[55m\x1b[4mef\x1b[24m"), $this->text($view));
    }

    #[DataProvider('densities')]
    public function testAHighlightWithoutRulesIsNotDrawn(Density $density)
    {
        $view = $this->build('<p>abc</p>', $density);
        $view->getSession()->highlight('unstyled', 'b');
        self::assertSame($this->cells('abc'), $this->text($view));
        $this->expectException(InvalidArgumentException::class);
        $view->getSession()->highlight('not a name', 'b');
    }

    #[DataProvider('densities')]
    public function testTheHighlightIsDrawnAgainWhenItChanges(Density $density)
    {
        $view = $this->build('<p>one two</p>', $density);
        $tui = new Tui(null, $terminal = new VirtualTerminal(60, 8));
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $screen = $terminal->getOutput();
            self::assertSame($this->cells('one two'), array_values(TerminalCellSnapshot::normalize($screen, 60, 8, [229, 229, 229], [0, 0, 0])));
            $terminal->consumeOutput();
            $view->getSession()->highlight('found', 'two');
            $tui->processRender();
            $update = $terminal->consumeOutput();
            self::assertNotSame('', $update);
            self::assertSame($this->cells("one \x1b[1mtwo\x1b[22m"), array_values(TerminalCellSnapshot::normalize($screen.$update, 60, 8, [229, 229, 229], [0, 0, 0])));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    private function build(string $html, Density $density): HtmlView
    {
        $view = new HtmlBuilder()->build('<style>::highlight(found) { font-weight: bold } ::highlight(other) { text-decoration: underline }</style>'.$html);
        $view->getRoot()->setMediaContext((new MediaContext(60, 8))->withDensity($density));

        return $view;
    }

    private function cells(string $text): array
    {
        return array_values(TerminalCellSnapshot::normalize($text, 60, 1, [229, 229, 229], [0, 0, 0]));
    }

    private function text(HtmlView $view): array
    {
        return array_values(TerminalCellSnapshot::normalize(implode("\r\n", $view->getRoot()->render(new RenderContext(60, 8))), 60, 8, [229, 229, 229], [0, 0, 0]));
    }
}
