<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class NativeStyleInvalidationTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testOneStyleSourceKeepsItsIdentityAndCascadePrecedence(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount('<style>select{font-weight:bold}option:checked{font-style:italic}</style><style id="author">select{color:red}option:checked{color:blue}</style><select id="list" size="2"><option selected>one</option><option>two</option></select>', $density, $scale);
        try {
            $session = $view->getSession();
            $document = $view->getDocument();
            $style = $view->getById('author');
            $document->head->appendChild($style);
            $document->head->appendChild($style);
            self::assertCount(1, iterator_to_array($document->querySelectorAll('#author')));
            $list = $view->getById('list');
            $selected = $list->firstElementChild;
            $result = $session->render();
            self::assertSame('700', $result->getComputedStyle($list)['font-weight']);
            self::assertSame('red', $result->getComputedStyle($list)['color']);
            self::assertSame('italic', $result->getComputedStyle($selected)['font-style']);
            self::assertSame('blue', $result->getComputedStyle($selected)['color']);
            $list->setAttribute('style', 'color:green');
            self::assertSame('green', $session->render()->getComputedStyle($list)['color']);
            self::assertSame($list, $view->getById('list'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testFocusWithinUpdatesInheritanceWithoutRepaintingUnchangedRows(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount('<style>.left{color:red}.right:focus-within{color:blue}</style><div class="left" id="left"><span id="left-text">a</span></div><div class="right" id="right"><span id="right-text">b</span><input id="input"></div>', $density, $scale);
        try {
            $session = $view->getSession();
            $tui->setFocus($view->getRoot());
            $session->focus(null);
            $this->redraw($view, $tui);
            $initialOutput = $terminal->consumeOutput();
            $source = $view->getDocument()->saveHtml();
            $left = $view->getById('left-text');
            $right = $view->getById('right-text');
            $before = $session->render();
            $leftStyle = $before->getComputedStyle($left);
            self::assertNotSame('blue', $before->getComputedStyle($right)['color']);
            $session->focus($view->getById('input'));
            $this->redraw($view, $tui);
            $output = $terminal->consumeOutput();
            $after = $session->render();
            self::assertSame('blue', $after->getComputedStyle($view->getById('right'))['color']);
            self::assertSame('blue', $after->getComputedStyle($right)['color']);
            self::assertSame($leftStyle, $after->getComputedStyle($left));
            self::assertStringNotContainsString('a', AnsiUtils::stripAnsiCodes($output));
            self::assertStringContainsString('b', AnsiUtils::stripAnsiCodes($output));
            $cells = TerminalCellSnapshot::normalize($initialOutput.$output, 40, 8, [229, 229, 229], [0, 0, 0]);
            self::assertSame([255, 0, 0], $cells[0][0][1]);
            self::assertSame([0, 0, 255], $cells[1][0][1]);
            self::assertSame($left, $view->getById('left-text'));
            self::assertSame($source, $view->getDocument()->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testEquivalentMediaAndRepeatedRenderingAreNoops(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount('<style>.x{color:red}</style><div id="root"><div class="x" id="text">a</div></div>', $density, $scale);
        try {
            $session = $view->getSession();
            $frame = $session->render();
            $revision = $view->getRoot()->getRenderRevision();
            self::assertSame($frame, $session->render());
            $view->getRoot()->setMediaContext(new MediaContext(40, 8)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
            self::assertSame($revision, $view->getRoot()->getRenderRevision());
            self::assertSame($frame, $session->render());
            self::assertSame('red', $frame->getComputedStyle($view->getById('text'))['color']);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testAnUnrelatedMutationKeepsUnchangedStylesAndRows(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount('<style id="author">.x{color:red}</style><div id="root"><div class="x" id="text">a</div><div id="other">b</div></div>', $density, $scale);
        try {
            $session = $view->getSession();
            $terminal->consumeOutput();
            $text = $view->getById('text');
            $frame = $session->render();
            $style = $frame->getComputedStyle($text);
            $view->getById('other')->textContent = 'c';
            $this->redraw($view, $tui);
            $output = $terminal->consumeOutput();
            $changed = $session->render();
            self::assertNotSame($frame, $changed);
            self::assertSame($style, $changed->getComputedStyle($text));
            self::assertSame($text, $view->getById('text'));
            self::assertSame('.x{color:red}', $view->getById('author')->textContent);
            self::assertStringNotContainsString('a', AnsiUtils::stripAnsiCodes($output));
            self::assertStringContainsString('c', AnsiUtils::stripAnsiCodes($output));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }

    private function mount(string $html, Density $density, int $scale): array
    {
        $terminal = new VirtualTerminal(40, 8);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(40, 8)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $view->mount($tui);
        $tui->start();
        $tui->processRender();

        return [$tui, $terminal, $view];
    }

    private function redraw(HtmlView $view, Tui $tui): void
    {
        $view->getRoot()->invalidate();
        $tui->requestRender();
        $tui->processRender();
    }
}
