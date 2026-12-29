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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\RegularCondensedDensitiesTrait;

final class RetainedDialogClosedByTest extends TestCase
{
    use RegularCondensedDensitiesTrait;

    private Density $density;
    private bool $preventDialogAction = true;
    private array $mounted = [];

    private const HTML = '<p id="page">The page under the dialogs</p>
        <dialog id="default"><p>Default</p><button>OK</button></dialog>
        <dialog id="any" closedby="any"><p>Any</p><button>OK</button></dialog>
        <dialog id="none" closedby="none"><p>None</p><button>OK</button></dialog>';

    #[DataProvider('densities')]
    public function testAModalDialogClosesOnEscapeByDefault(Density $density)
    {
        $this->density = $density;
        [$tui, $view] = $this->mount();
        $view->getSession()->showModal($view->getById('default'));
        $tui->processRender();
        $this->click($view, 0, 0);
        $this->assertTrue($this->isModal($view, $view->getById('default')));
        $this->assertTrue($view->getById('default')->hasAttribute('open'), 'closerequest: a click outside does nothing.');
        $tui->handleInput("\x1b");
        $this->assertFalse($view->getById('default')->hasAttribute('open'));
    }

    #[DataProvider('densities')]
    public function testClosedByAnyClosesOnAClickOutside(Density $density)
    {
        $this->density = $density;
        [$tui, $view] = $this->mount();
        $dialog = $view->getById('any');
        $view->getSession()->showModal($dialog);
        $tui->processRender();
        $rect = $view->getSession()->render()->getBounds($dialog)[0];
        $this->click($view, (int) floor($rect->y / 16) + 1, (int) floor($rect->x / 8) + 2);
        $this->assertTrue($dialog->hasAttribute('open'), 'A click inside does not close it.');
        $this->click($view, (int) floor($view->getSession()->render()->getBounds($dialog)[0]->y / 16) - 1, 0);
        $this->assertFalse($dialog->hasAttribute('open'), 'A click outside does.');
    }

    #[DataProvider('densities')]
    public function testClosedByNone(Density $density)
    {
        $this->density = $density;
        [$tui, $view] = $this->mount();
        $view->getSession()->showModal($view->getById('none'));
        $tui->processRender();
        $tui->handleInput("\x1b");
        $this->assertTrue($view->getById('none')->hasAttribute('open'), 'Escape does not close it.');
        $view->getSession()->close($view->getById('none'));
        $this->assertFalse($view->getById('none')->hasAttribute('open'), 'Only the application does.');
    }

    #[DataProvider('densities')]
    public function testShowOpensADialogInThePageAndFocusesIt(Density $density)
    {
        $this->density = $density;
        [$tui, $view] = $this->mount();
        $dialog = $view->getById('default');
        $view->getSession()->show($dialog);
        $this->assertTrue($dialog->hasAttribute('open'));
        $this->assertFalse($this->isModal($view, $dialog), 'Not as a modal: the page stays interactive.');
        $page = $view->getById('page');
        $result = $view->getSession()->render();
        $pageBounds = $result->getBounds($page)[0];
        $this->assertSame($page, $result->getElementAt($pageBounds->x + 4, $pageBounds->y + 8));
        $this->assertSame('OK', $view->getSession()->getFocusedElement()?->textContent);
        $this->assertSame($view->getRoot(), $tui->getFocus());
    }

    #[DataProvider('densities')]
    public function testEscapeDispatchesACancelEventThatCanKeepTheDialogOpen(Density $density)
    {
        $this->density = $density;
        [$tui, $view] = $this->mount();
        $dialog = $view->getById('default');
        $events = [];
        $this->preventDialogAction = true;
        $view->getSession()->on('cancel', function (DocumentEvent $event) use (&$events): void {
            $events[] = 'cancel';
            if ($this->preventDialogAction) {
                $event->preventDefault();
            }
        }, $dialog);
        $view->getSession()->on('close', static function (DocumentEvent $event) use (&$events): void {
            $events[] = 'close:'.$event->data['returnValue'];
        }, $dialog);
        $view->getSession()->showModal($dialog);
        $tui->handleInput("\x1b");
        $this->assertTrue($dialog->hasAttribute('open'), 'Canceled, the cancel event keeps it open.');
        $this->preventDialogAction = false;
        $tui->handleInput("\x1b");
        $this->assertFalse($dialog->hasAttribute('open'));
        $view->getSession()->showModal($dialog);
        $view->getSession()->close($dialog, 'done');
        $view->getSession()->close($dialog, 'again');
        $this->assertSame(['cancel', 'cancel', 'close:', 'close:done'], $events, 'close() does not cancel; a closed dialog does not close again.');
        $this->assertSame('done', $view->getSession()->getReturnValue($dialog));
    }

    #[DataProvider('densities')]
    public function testOpeningAndClosingDispatchToggleEvents(Density $density)
    {
        $this->density = $density;
        [$tui, $view] = $this->mount();
        $dialog = $view->getById('default');
        $events = [];
        $this->preventDialogAction = true;
        $view->getSession()->on('beforetoggle', function (DocumentEvent $event) use (&$events): void {
            $events[] = 'before:'.$event->data['newState'];
            if ($this->preventDialogAction) {
                $event->preventDefault();
            }
        }, $dialog);
        $view->getSession()->on('toggle', static function (DocumentEvent $event) use (&$events): void {
            $events[] = $event->data['newState'];
        }, $dialog);
        $view->getSession()->showModal($dialog);
        $this->assertFalse($dialog->hasAttribute('open'), 'Canceled, it does not open.');
        $this->preventDialogAction = false;
        $view->getSession()->showModal($dialog);
        $view->getSession()->close($dialog);
        $view->getSession()->show($dialog);
        $this->preventDialogAction = true;
        $view->getSession()->close($dialog);
        $this->assertFalse($dialog->hasAttribute('open'), 'Closing cannot be stopped.');
        $this->assertSame(['before:open', 'before:open', 'open', 'before:closed', 'closed', 'before:open', 'open', 'before:closed', 'closed'], $events);
    }

    #[DataProvider('nonModalSequences')]
    public function testNonModalCloseRequestsUseTheSessionOrder(Density $density, string $mode, bool $anyOpen, bool $defaultOpen, array $expectedEvents)
    {
        $this->density = $density;
        [$tui, $view] = $this->mount();
        $session = $view->getSession();
        $any = $view->getById('any');
        $default = $view->getById('default');
        $events = [];
        foreach (['cancel', 'close'] as $type) {
            $session->on($type, static function (DocumentEvent $event) use (&$events): void {
                $events[] = $event->type.':'.$event->target->id;
            });
        }
        switch ($mode) {
            case 'show-any':
                $session->show($any);
                break;
            case 'attribute-any':
                $any->setAttribute('open', '');
                $session->invalidate();
                $tui->processRender();
                break;
            case 'show-both':
                $session->show($any);
                $session->show($default);
                break;
            case 'show-reverse':
                $session->show($default);
                $session->show($any);
                break;
            case 'nonmodal-after-modal':
                $session->showModal($default);
                $session->show($any);
                break;
            case 'modal-after-nonmodal':
                $session->show($any);
                $session->showModal($default);
                break;
            case 'show-any-canceled':
                $session->on('cancel', static function (DocumentEvent $event): void {
                    $event->preventDefault();
                }, $any);
                $session->show($any);
                break;
        }
        $tui->handleInput("\x1b");
        $this->assertSame($anyOpen, $any->hasAttribute('open'));
        $this->assertSame($defaultOpen, $default->hasAttribute('open'));
        $this->assertSame($expectedEvents, $events);
        $this->assertSame('attribute-any' === $mode ? null : $view->getRoot(), $tui->getFocus());
        if ('nonmodal-after-modal' === $mode) {
            $this->assertTrue($this->isModal($view, $default));
            $this->assertSame($default, $session->getFocusedElement()?->closest('dialog'));
        }
    }

    public static function nonModalSequences(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value.' show any' => [$density, 'show-any', false, false, ['cancel:any', 'close:any']];
            yield $density->value.' attribute any' => [$density, 'attribute-any', false, false, ['cancel:any', 'close:any']];
            yield $density->value.' show any then default' => [$density, 'show-both', true, true, []];
            yield $density->value.' show default then any' => [$density, 'show-reverse', false, true, ['cancel:any', 'close:any']];
            yield $density->value.' nonmodal after modal' => [$density, 'nonmodal-after-modal', false, true, ['cancel:any', 'close:any']];
            yield $density->value.' modal after nonmodal' => [$density, 'modal-after-nonmodal', true, false, ['cancel:default', 'close:default']];
            yield $density->value.' canceled any' => [$density, 'show-any-canceled', true, false, ['cancel:any']];
        }
    }

    #[DataProvider('densities')]
    public function testBatchedNativeOpenAttributesUseTheObservedDocumentOrder(Density $density)
    {
        $this->density = $density;
        [$tui, $view] = $this->mount();
        $view->getById('any')->setAttribute('open', '');
        $view->getById('default')->setAttribute('open', '');
        $view->getSession()->invalidate();
        $tui->requestRender();
        $tui->processRender();
        $tui->handleInput("\x1b");
        $this->assertTrue($view->getById('default')->hasAttribute('open'));
        $this->assertFalse($view->getById('any')->hasAttribute('open'));
    }

    #[DataProvider('densities')]
    public function testLightDismissStillDeliversTheNativePointerClick(Density $density)
    {
        $this->density = $density;
        [, $view] = $this->mount();
        $session = $view->getSession();
        $dialog = $view->getById('any');
        $page = $view->getById('page');
        $session->show($dialog);
        $clicks = [];
        $session->on('click', static function (DocumentEvent $event) use (&$clicks): void {
            $clicks[] = $event->target;
        }, $page);
        $bounds = $session->render()->getBounds($page)[0];
        $target = $view->getRoot()->handlePointerAt((int) floor($bounds->y / 16), (int) floor($bounds->x / 8) + 1, true);
        $this->assertSame($page, $target);
        $this->assertFalse($dialog->hasAttribute('open'));
        $this->assertSame([$page], $clicks);
    }

    #[DataProvider('densities')]
    public function testAnUnfocusedDocumentDoesNotTakeEscapeFromANativeWidget(Density $density)
    {
        $this->density = $density;
        [$tui, $view] = $this->mount();
        $input = new \Symfony\Component\Tui\Widget\InputWidget();
        $tui->add($input);
        $tui->setFocus($input);
        $dialog = $view->getById('any');
        $dialog->setAttribute('open', '');
        $view->getSession()->invalidate();
        $tui->processRender();
        $tui->handleInput("\x1b");
        $this->assertTrue($dialog->hasAttribute('open'));
        $this->assertSame($input, $tui->getFocus());
    }

    #[DataProvider('densities')]
    public function testAnUnfocusedHiddenDocumentDoesNotHandleEscape(Density $density)
    {
        $this->density = $density;
        [$tui, $view] = $this->mount();
        $dialog = $view->getById('any');
        $dialog->setAttribute('open', '');
        $view->getSession()->invalidate();
        $view->getRoot()->setStyle(new \Symfony\Component\Tui\Style\Style()->withHidden());
        $tui->processRender();
        $tui->handleInput("\x1b");
        $this->assertTrue($dialog->hasAttribute('open'));
        $this->assertNull($tui->getFocus());
    }

    #[DataProvider('densities')]
    public function testAnUnfocusedDocumentHonorsItsInputOverride(Density $density)
    {
        $this->density = $density;
        [$tui, $view] = $this->mount();
        $dialog = $view->getById('any');
        $dialog->setAttribute('open', '');
        $view->getSession()->invalidate();
        $tui->processRender();
        $inputs = [];
        $view->getRoot()->onInput(static function (string $input) use (&$inputs): bool {
            $inputs[] = $input;

            return true;
        });
        $tui->handleInput("\x1b");
        $this->assertTrue($dialog->hasAttribute('open'));
        $this->assertSame(["\x1b"], $inputs);
        $this->assertNull($tui->getFocus());
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->mounted as [$tui, $view, $document, $source]) {
                $this->assertSame($document, $view->getDocument());
                $copy = $document->cloneNode(true);
                foreach ($copy->querySelectorAll('dialog[open]') as $dialog) {
                    $dialog->removeAttribute('open');
                }
                $this->assertSame($source, $copy->saveHtml());
            }
        } finally {
            foreach ($this->mounted as [$tui, $view]) {
                $view->unmount();
                $tui->stop();
            }
        }
    }

    private function mount(): array
    {
        $tui = new Tui(null, new VirtualTerminal(50, 16));
        $view = (new HtmlBuilder())->build(self::HTML.'<style>dialog:modal{--retained-modal:yes}</style>');
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($this->density));
        $document = $view->getDocument();
        $this->mounted[] = [$tui, $view, $document, $document->saveHtml()];
        $view->mount($tui);
        $tui->start();
        $tui->processRender();

        return [$tui, $view];
    }

    private function click(HtmlView $view, int $row, int $column): void
    {
        $view->getRoot()->handlePointerAt($row, $column, true);
    }

    private function isModal(HtmlView $view, \Dom\Element $dialog): bool
    {
        return 'yes' === ($view->getSession()->render()->getComputedStyle($dialog)['--retained-modal'] ?? null);
    }
}
