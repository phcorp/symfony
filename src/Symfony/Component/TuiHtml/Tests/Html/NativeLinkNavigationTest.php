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
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class NativeLinkNavigationTest extends TestCase
{
    private const HTML = '<p id="nav">See <a href="https://symfony.com">the site</a> or <a href="#end">the end</a>.</p><p>No link</p><h2 id="end">End</h2>';

    #[DataProvider('profiles')]
    public function testAuthoredLinkHighlightingKeepsNativeFocusCaretAndReversedCells(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount('<style>a:focus{filter:invert(1)}</style>'.self::HTML, $density, $scale);
        try {
            $session = $view->getSession();
            $links = $view->querySelectorAll('#nav a');
            self::assertSame('p', $view->getById('nav')->localName);
            self::assertSame(['https://symfony.com', '#end'], array_map(static fn (\Dom\Element $link): string => $link->getAttribute('href'), $links));
            self::assertNull($tui->getFocus());
            self::assertNull($session->getFocusedElement());
            $originalOutput = $terminal->consumeOutput();
            $bounds = $session->render()->getBounds($links[0])[0];
            $row = (int) floor($bounds->y / (16 * $scale));
            $column = (int) round($bounds->x / (8 * $scale));
            $before = TerminalCellSnapshot::normalize($originalOutput, 60, 10, [229, 229, 229], [0, 0, 0]);
            $tui->setFocus($view->getRoot());
            self::assertSame($links[0], $session->getFocusedElement());
            $tui->processRender();
            $focusedOutput = $terminal->consumeOutput();
            $after = TerminalCellSnapshot::normalize($originalOutput.$focusedOutput, 60, 10, [229, 229, 229], [0, 0, 0]);
            self::assertSame($before[$row][$column][1], $after[$row][$column][2]);
            self::assertSame($before[$row][$column][2], $after[$row][$column][1]);
            $lines = implode('', $view->getRoot()->render(new RenderContext(60, 10)));
            self::assertSame(1, substr_count($lines, AnsiUtils::CURSOR_MARKER_PREFIX));
            self::assertSame('invert(1)', $session->render()->getComputedStyle($links[0])['filter'] ?? null);
            $tui->handleInput("\t");
            self::assertSame($links[1], $session->getFocusedElement());
            $tui->handleInput("\x1b[Z");
            self::assertSame($links[0], $session->getFocusedElement());
            $tui->setFocus(null);
            self::assertNull($session->getFocusedElement());
            $tui->processRender();
            self::assertStringNotContainsString(AnsiUtils::CURSOR_MARKER_PREFIX, implode('', $view->getRoot()->render(new RenderContext(60, 10))));
            self::assertNotSame('invert(1)', $session->render()->getComputedStyle($links[0])['filter'] ?? null);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testDefaultLinkFocusKeepsTheCaretWithoutOverridingAuthoredColors(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount(self::HTML, $density, $scale);
        try {
            $session = $view->getSession();
            $link = $view->querySelector('#nav a');
            $before = $session->render()->getComputedStyle($link);
            $tui->setFocus($view->getRoot());
            $tui->processRender();
            $after = $session->render()->getComputedStyle($link);
            self::assertSame($link, $session->getFocusedElement());
            self::assertSame($before['color'], $after['color']);
            self::assertSame($before['background-color'] ?? null, $after['background-color'] ?? null);
            self::assertSame(1, substr_count(implode('', $view->getRoot()->render(new RenderContext(60, 10))), AnsiUtils::CURSOR_MARKER_PREFIX));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testForwardAndBackwardNavigationUseIndividualLinkStops(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount('<button id="before">Before</button>'.self::HTML.'<button id="after">After</button>', $density, $scale);
        try {
            $session = $view->getSession();
            $links = $view->querySelectorAll('#nav a');
            $tui->setFocus($view->getRoot());
            $session->focus($view->getById('after'));
            $tui->handleInput("\x1b[17;2~");
            self::assertSame($links[1], $session->getFocusedElement());
            $session->focus($view->getById('before'));
            $tui->handleInput("\x1b[17~");
            self::assertSame($links[0], $session->getFocusedElement());
            $session->focus($links[1]);
            $tui->setFocus(null);
            $tui->setFocus($view->getRoot());
            self::assertSame($links[1], $session->getFocusedElement());
            self::assertSame($view->getRoot(), $tui->getFocus());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testOnlyDocumentLinksWrapWithoutLeavingStaleDirectionState(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount(self::HTML, $density, $scale);
        try {
            $session = $view->getSession();
            $links = $view->querySelectorAll('#nav a');
            $tui->setFocus($view->getRoot());
            $tui->handleInput("\x1b[17;2~");
            self::assertSame($links[1], $session->getFocusedElement());
            $session->focus($links[0]);
            $tui->setFocus(null);
            $tui->setFocus($view->getRoot());
            self::assertSame($links[0], $session->getFocusedElement());
            $tui->handleInput("\t");
            self::assertSame($links[1], $session->getFocusedElement());
            $tui->handleInput("\t");
            self::assertSame($links[0], $session->getFocusedElement());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testEnterDispatchesLinksAndNavigatesDocumentFragments(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount(self::HTML, $density, $scale);
        try {
            $session = $view->getSession();
            $followed = [];
            $session->on('click', static function (DocumentEvent $event) use (&$followed): void { $followed[] = $event->target->closest('a')->getAttribute('href'); }, $view->getById('nav'));
            $tui->setFocus($view->getRoot());
            $tui->handleInput("\r");
            self::assertSame(['https://symfony.com'], $followed);
            self::assertNull($session->getTarget());
            $tui->handleInput("\t");
            $tui->handleInput("\r");
            self::assertSame(['https://symfony.com', '#end'], $followed);
            self::assertSame($view->getById('end'), $session->getTarget());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testPreventingTheDefaultActionCancelsFragmentNavigation(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount(self::HTML, $density, $scale);
        try {
            $session = $view->getSession();
            $session->on('click', static fn (DocumentEvent $event) => $event->preventDefault(), $view->getById('nav'));
            $tui->setFocus($view->getRoot());
            $tui->handleInput("\t");
            $tui->handleInput("\r");
            self::assertNull($session->getTarget());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testStoppingPropagationDoesNotCancelTheDefaultFragmentAction(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount(self::HTML, $density, $scale);
        try {
            $session = $view->getSession();
            $session->on('click', static fn (DocumentEvent $event) => $event->stopPropagation(), $view->getById('nav'));
            $tui->setFocus($view->getRoot());
            $tui->handleInput("\t");
            $tui->handleInput("\r");
            self::assertSame($view->getById('end'), $session->getTarget());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testAClippedSkipLinkIsInitiallyHiddenAndBecomesVisibleOnFocus(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount('<style>.skip { position: absolute; clip: rect(0 0 0 0) } .skip:focus { clip: unset } button { display: none }</style><p><a class="skip" href="#main">Skip to main content</a></p><button>Menu</button><p id="main">Main</p>', $density, $scale);
        try {
            self::assertNull($tui->getFocus());
            self::assertStringNotContainsString('Skip', $terminal->consumeOutput());
            $tui->setFocus($view->getRoot());
            $tui->processRender();
            self::assertSame($view->querySelector('a'), $view->getSession()->getFocusedElement());
            self::assertStringContainsString('Skip', AnsiUtils::stripAnsiCodes($terminal->consumeOutput()));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('profiles')]
    public function testABlockLinkIsOneFocusStopAndItsDescendantsShareActivation(Density $density, int $scale)
    {
        [$tui, $terminal, $view] = $this->mount('<a id="card" href="#end"><div><h3 id="title">Title</h3><p id="text">Text</p></div>Caption</a><p id="after"><a href="#end">after</a></p><h2 id="end">End</h2>', $density, $scale);
        try {
            $session = $view->getSession();
            $card = $view->getById('card');
            self::assertSame($card, $view->getById('title')->closest('a'));
            self::assertSame($card, $view->getById('text')->closest('a'));
            self::assertSame('#end', $card->getAttribute('href'));
            $tui->setFocus($view->getRoot());
            self::assertSame($card, $session->getFocusedElement());
            $tui->handleInput("\t");
            self::assertSame($view->querySelector('#after a'), $session->getFocusedElement());
            $followed = [];
            $session->on('click', static function (DocumentEvent $event) use (&$followed): void { $followed[] = $event->target->closest('a')->getAttribute('href'); }, $card);
            $session->focus($card);
            $tui->handleInput("\r");
            self::assertSame(['#end'], $followed);
            self::assertSame($view->getById('end'), $session->getTarget());
            $session->activate($view->getById('text'));
            self::assertSame(['#end', '#end'], $followed);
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
        $terminal = new VirtualTerminal(60, 10);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(60, 10)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $view->mount($tui);
        $tui->start();
        $tui->processRender();

        return [$tui, $terminal, $view];
    }
}
