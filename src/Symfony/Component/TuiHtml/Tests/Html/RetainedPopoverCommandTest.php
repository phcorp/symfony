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
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedPopoverCommandTest extends TestCase
{
    #[DataProvider('devices')]
    public function testInvokerPointerActivationTogglesItsPopoverOnce(Density $density, int $scale)
    {
        $this->withDocument($density, $scale, function (Tui $tui, HtmlView $view, VirtualTerminal $terminal, ScreenBuffer $buffer): void {
            $menu = $view->getById('menu');
            $this->assertPopover($view, $menu, false);
            $view->getSession()->activate($view->getById('t'));
            $this->assertPopover($view, $menu, true);
            self::assertStringContainsString('Open', $this->frame($tui, $terminal, $buffer));
            $this->clickElement($tui, $view, $view->getById('t'));
            $this->assertPopover($view, $menu, false);
            self::assertStringNotContainsString('Open', $this->frame($tui, $terminal, $buffer));
        });
    }

    #[DataProvider('devices')]
    public function testCommandsKeepTheirNativeTargetsAndSeparateCancellationFromPropagation(Density $density, int $scale)
    {
        $this->withDocument($density, $scale, function (Tui $tui, HtmlView $view, VirtualTerminal $terminal, ScreenBuffer $buffer): void {
            $session = $view->getSession();
            $events = [];
            $session->on('command', static function (DocumentEvent $event) use (&$events): void {
                $events[] = [$event->target->id, $event->data['command'], $event->data['source']->id];
            }, $view->getById('pager'));
            $session->activate($view->getById('n'));
            $session->activate($view->getById('bad'));
            self::assertSame([['pager', '--Next', 'n']], $events);
            $dialog = $view->getById('d');
            $cancel = $session->on('command', static fn (DocumentEvent $event) => $event->preventDefault(), $dialog);
            $session->activate($view->getById('o'));
            self::assertFalse($dialog->hasAttribute('open'));
            self::assertSame('no', $session->render()->getComputedStyle($dialog)['--retained-modal']);
            $cancel();
            $session->on('command', static fn (DocumentEvent $event) => $event->stopPropagation(), $dialog);
            $session->activate($view->getById('o'));
            self::assertTrue($dialog->hasAttribute('open'));
            self::assertSame('yes', $session->render()->getComputedStyle($dialog)['--retained-modal']);
            self::assertStringContainsString('Cancel', $this->frame($tui, $terminal, $buffer));
            $session->activate($view->getById('x'));
            self::assertFalse($dialog->hasAttribute('open'));
        });
    }

    #[DataProvider('devices')]
    public function testCanceledOpeningAndAutomaticClosingKeepToggleEventOrder(Density $density, int $scale)
    {
        $this->withDocument($density, $scale, function (Tui $tui, HtmlView $view): void {
            $session = $view->getSession();
            $menu = $view->getById('menu');
            $events = [];
            $session->on('beforetoggle', static function (DocumentEvent $event) use (&$events): void {
                $events[] = 'before:'.$event->data['newState'];
            }, $menu);
            $cancel = $session->on('beforetoggle', static function (DocumentEvent $event): void {
                if ('open' === $event->data['newState']) {
                    $event->preventDefault();
                }
            }, $menu);
            $session->on('toggle', static function (DocumentEvent $event) use (&$events): void {
                $events[] = $event->data['oldState'].'>'.$event->data['newState'];
            }, $menu);
            $session->showPopover($menu);
            $this->assertPopover($view, $menu, false);
            $cancel();
            $session->showPopover($menu);
            $session->activate($view->getById('s'));
            self::assertSame(['before:open', 'before:open', 'closed>open', 'before:closed', 'open>closed'], $events);
            $this->assertPopover($view, $menu, false);
            $this->assertPopover($view, $view->getById('sub'), true);
        });
    }

    #[DataProvider('devices')]
    public function testEscapeOutsidePointerAndAnotherAutoPopoverDismissTheCurrentOne(Density $density, int $scale)
    {
        $this->withDocument($density, $scale, function (Tui $tui, HtmlView $view, VirtualTerminal $terminal, ScreenBuffer $buffer): void {
            $session = $view->getSession();
            $menu = $view->getById('menu');
            $session->showPopover($menu);
            $tui->handleInput("\x1b");
            $this->assertPopover($view, $menu, false);
            $session->showPopover($menu);
            $this->frame($tui, $terminal, $buffer);
            $page = $view->querySelector('body > p');
            self::assertSame('page', $page->textContent);
            $this->clickElement($tui, $view, $page);
            $this->assertPopover($view, $menu, false);
            $session->showPopover($menu);
            $this->frame($tui, $terminal, $buffer);
            $this->clickAt($tui, $view, 2, 1);
            $this->assertPopover($view, $menu, false);
            if ($view->getById('d')->hasAttribute('open')) {
                $session->activate($view->getById('x'));
            }
            self::assertFalse($view->getById('d')->hasAttribute('open'));
            $session->showPopover($menu);
            $session->activate($view->getById('s'));
            $this->assertPopover($view, $menu, false);
            $this->assertPopover($view, $view->getById('sub'), true);
        });
    }

    #[DataProvider('devices')]
    public function testManualPopoversStayOpenAndDialogCommandsKeepTheirState(Density $density, int $scale)
    {
        $this->withDocument($density, $scale, function (Tui $tui, HtmlView $view, VirtualTerminal $terminal, ScreenBuffer $buffer): void {
            $session = $view->getSession();
            $toast = $view->getById('toast');
            $session->showPopover($toast);
            $tui->handleInput("\x1b");
            $this->assertPopover($view, $toast, true);
            self::assertStringContainsString('Saved', $this->frame($tui, $terminal, $buffer));
            $page = $view->querySelector('body > p');
            self::assertSame('page', $page->textContent);
            $this->clickElement($tui, $view, $page);
            $this->assertPopover($view, $toast, true);
            $this->frame($tui, $terminal, $buffer);
            $this->clickAt($tui, $view, 2, 1);
            $this->assertPopover($view, $toast, true);
            if ($view->getById('d')->hasAttribute('open')) {
                $session->activate($view->getById('x'));
            }
            self::assertFalse($view->getById('d')->hasAttribute('open'));
            $session->hidePopover($toast);
            $this->assertPopover($view, $toast, false);
            $session->activate($view->getById('o'));
            self::assertSame('yes', $session->render()->getComputedStyle($view->getById('d'))['--retained-modal']);
            self::assertStringContainsString('Cancel', $this->frame($tui, $terminal, $buffer));
            $session->activate($view->getById('x'));
            self::assertFalse($view->getById('d')->hasAttribute('open'));
        });
    }

    public static function devices(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }

    private function withDocument(Density $density, int $scale, \Closure $run): void
    {
        $terminal = new VirtualTerminal(30, 12);
        $tui = new Tui(null, $terminal);
        $view = new HtmlBuilder()->build(file_get_contents(__DIR__.'/../Fixtures/OriginalPopover.html'));
        $document = $view->getDocument();
        $probe = $document->createElement('style');
        $probe->textContent = '[popover]{--retained-open:no}[popover]:popover-open{--retained-open:yes}dialog{--retained-modal:no}dialog:modal{--retained-modal:yes}';
        $document->head->appendChild($probe);
        $elements = iterator_to_array($document->querySelectorAll('[id]'));
        $source = $document->saveHtml();
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $view->mount($tui);
        $buffer = new ScreenBuffer(30, 12);
        try {
            $tui->start();
            $this->frame($tui, $terminal, $buffer);
            $run($tui, $view, $terminal, $buffer);
            foreach ($elements as $element) {
                $this->assertSame($element, $view->getById($element->id));
            }
            $this->assertSame($source, $document->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    private function assertPopover(HtmlView $view, \Dom\Element $element, bool $open): void
    {
        $result = $view->getSession()->render();
        $this->assertSame($open ? 'yes' : 'no', $result->getComputedStyle($element)['--retained-open']);
        $this->assertSame($open, [] !== $result->getBounds($element));
        $this->assertSame($view->getDocument(), $result->getDocument());
    }

    private function frame(Tui $tui, VirtualTerminal $terminal, ScreenBuffer $buffer): string
    {
        $tui->processRender();
        $buffer->write($terminal->consumeOutput());

        return $buffer->getScreen();
    }

    private function clickElement(Tui $tui, HtmlView $view, \Dom\Element $element): void
    {
        for ($row = 0; $row < 12; ++$row) {
            for ($column = 0; $column < 30; ++$column) {
                $target = $view->getElementAt($row, $column);
                if ($target === $element || null !== $target && $element->contains($target)) {
                    $this->clickAt($tui, $view, $row, $column);

                    return;
                }
            }
        }
        $this->fail('The invoker has no visible terminal input cell.');
    }

    private function clickAt(Tui $tui, HtmlView $view, int $row, int $column): void
    {
        $rect = $tui->getWidgetRect($view->getRoot());
        $this->assertNotNull($rect);
        $this->assertTrue($rect->contains($row, $column));
        $point = $rect->toRelative($row, $column);
        $view->getRoot()->handlePointerAt($point['row'], $point['col'], true);
    }
}
