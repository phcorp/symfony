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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

final class HtmlViewFocusLifecycleTest extends TestCase
{
    public function testMountLeavesFocusToTheFirstExplicitNavigation()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $previous = $tui->getFocusManager()->isTabStart();
        $view = (new HtmlBuilder())->build('<input id="field"><button id="save">Save</button>')->mount($tui);
        $this->assertSame($previous, $tui->getFocusManager()->isTabStart());
        $this->assertTrue(null === $tui->getFocus(), 'No implicit native focus.');
        $this->assertNull($view->getSession()->getFocusedElement());
        $tui->start();
        try {
            $tui->processRender();
            $this->assertTrue(null === $tui->getFocus(), 'No implicit native focus.');
            $tui->handleInput("\x1b[17~");
            $this->assertSame($view->getRoot(), $tui->getFocus());
            $this->assertSame($view->getById('field'), $view->getSession()->getFocusedElement());
            $tui->handleInput("\t");
            $this->assertSame($view->getById('save'), $view->getSession()->getFocusedElement());
        } finally {
            $tui->stop();
            $view->unmount();
        }
    }

    public function testProgrammaticCoreFocusBringsTheDocumentWrapperIntoFocus()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $native = new InputWidget();
        $tui->add($native);
        $view = (new HtmlBuilder())->build('<input id="field"><button id="save">Save</button>')->mount($tui);
        $this->assertSame($native, $tui->getFocus());
        $view->getSession()->focus($view->getById('save'));
        $this->assertSame($view->getRoot(), $tui->getFocus());
        $this->assertSame($view->getById('save'), $view->getSession()->getFocusedElement());
        $view->unmount();
    }

    public function testAutofocusPullsInTheMountedWrapperAfterTheFirstFrame()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view = (new HtmlBuilder())->build('<input id="a"><input id="b" autofocus><input id="c" autofocus>')->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $this->assertSame($view->getById('b'), $view->getSession()->getFocusedElement());
            $this->assertSame($view->getRoot(), $tui->getFocus());
        } finally {
            $tui->stop();
            $view->unmount();
        }
    }

    public function testUnfocusedAccessKeyConsumesOnlyAMatch()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $native = new class extends InputWidget {
            public array $received = [];

            public function handleInput(string $data): void
            {
                $this->received[] = $data;
                parent::handleInput($data);
            }
        };
        $tui->add($native);
        $view = (new HtmlBuilder())->build('<input id="a"><input id="b" accesskey="S">')->mount($tui);
        $this->assertSame($native, $tui->getFocus());
        $tui->handleInput("\x1bx");
        $this->assertSame(["\x1bx"], $native->received);
        $this->assertNull($view->getSession()->getFocusedElement());
        $tui->handleInput("\x1bs");
        $this->assertSame($view->getRoot(), $tui->getFocus());
        $this->assertSame($view->getById('b'), $view->getSession()->getFocusedElement());
        $this->assertSame('', $view->getSession()->getValue($view->getById('b')));
        $this->assertSame(["\x1bx"], $native->received);
        $view->unmount();
    }

    public function testStandaloneDocumentWidgetSynchronizesProgrammaticFocus()
    {
        $s = (new HtmlRenderer())->createSession('<input id="a"><input id="b" autofocus>', new RenderingContext(320, 160));
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $native = new InputWidget();
        $tui->add($native);
        $widget = new DocumentWidget($s);
        $tui->add($widget);
        $s->focus($s->getDocument()->querySelector('#a'));
        $this->assertSame($widget, $tui->getFocus());
    }

    #[DataProvider('provideTabStartPolicy')]
    public function testMountRestoresTheNativeFocusPolicy(bool $tabStart)
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $tui->getFocusManager()->setTabStart($tabStart);
        $view = (new HtmlBuilder())->build('<input>')->mount($tui);
        $this->assertSame($tabStart, $tui->getFocusManager()->isTabStart());
        $native = new InputWidget();
        $tui->add($native);
        $this->assertSame($tabStart ? null : $native, $tui->getFocus());
        $view->unmount();
    }

    public static function provideTabStartPolicy(): iterable
    {
        yield 'default auto focus' => [false];
        yield 'caller tab start' => [true];
    }

    public function testFailedAttachmentAlsoRestoresTheNativeFocusPolicy()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $parent = new class extends ContainerWidget {
            public function add(AbstractWidget $widget): static
            {
                throw new \RuntimeException('Attachment rejected.');
            }
        };
        $view = (new HtmlBuilder())->build('<input>');
        try {
            $view->mount($tui, $parent);
            $this->fail('Attachment must fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Attachment rejected.', $e->getMessage());
        }
        $this->assertFalse($tui->getFocusManager()->isTabStart());
    }

    public function testAnExistingCoreTargetIsAdoptedOnAttachment()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view = (new HtmlBuilder())->build('<input id="a" autofocus><input id="b">');
        $view->getSession()->focus($view->getById('b'));
        $view->mount($tui);
        $this->assertSame($view->getRoot(), $tui->getFocus());
        $this->assertSame($view->getById('b'), $view->getSession()->getFocusedElement());
        $view->unmount();
    }

    public function testEnteringBeforeTheFirstPaintKeepsTheAutofocusTarget()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view = (new HtmlBuilder())->build('<input id="a"><input id="b" autofocus><input id="c">')->mount($tui);
        $tui->handleInput("\x1b[17~");
        $this->assertSame($view->getById('b'), $view->getSession()->getFocusedElement());
        $view->unmount();
    }

    public function testTabWrapsInsideTheOnlyDocumentWithoutLosingTheBoundary()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view = (new HtmlBuilder())->build('<input id="a"><input id="b">')->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $tui->handleInput("\x1b[17~");
            $this->assertSame('a', $view->getSession()->getFocusedElement()->id);
            $tui->handleInput("\t");
            $this->assertSame('b', $view->getSession()->getFocusedElement()->id);
            $tui->handleInput("\t");
            $this->assertSame('a', $view->getSession()->getFocusedElement()->id);
        } finally {
            $tui->stop();
            $view->unmount();
        }
    }

    public function testDocumentBoundariesStillMoveToOtherNativeWidgets()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $before = new InputWidget();
        $after = new InputWidget();
        $tui->add($before);
        $view = (new HtmlBuilder())->build('<input id="a"><input id="b">')->mount($tui);
        $tui->add($after);
        $tui->start();
        try {
            $tui->processRender();
            $tui->setFocus($view->getRoot());
            $tui->handleInput("\t");
            $this->assertSame('b', $view->getSession()->getFocusedElement()->id);
            $tui->handleInput("\t");
            $this->assertSame($after, $tui->getFocus());
            $this->assertNull($view->getSession()->getFocusedElement());
            $tui->setFocus($view->getRoot());
            $view->getSession()->focus($view->getById('a'));
            $tui->handleInput("\x1b[Z");
            $this->assertSame($before, $tui->getFocus());
        } finally {
            $tui->stop();
            $view->unmount();
        }
    }

    public function testAutofocusCallbackCanReturnPhysicalFocusToANativeWidget()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $native = new InputWidget();
        $tui->add($native);
        $view = (new HtmlBuilder())->build('<input id="a"><input id="b" autofocus>');
        $events = [];
        $view->getSession()->on('focus', static function (\Symfony\Component\HtmlRenderer\Event\DocumentEvent $event) use ($tui, $native, &$events): void {
            $events[] = $event->target->id;
            $tui->setFocus($native);
        });
        $view->mount($tui);
        $tui->setFocus($view->getRoot());
        $this->assertSame(['b'], $events);
        $this->assertSame($native, $tui->getFocus());
        $this->assertFalse($view->getRoot()->isFocused());
        $this->assertNull($view->getSession()->getFocusedElement());
        $view->unmount();
    }

    #[DataProvider('provideNativeShortcutBlocks')]
    public function testAnUnfocusedHiddenNativeDocumentDoesNotClaimAccessKeys(string $block)
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $native = new class extends InputWidget {
            public array $received = [];

            public function handleInput(string $data): void
            {
                $this->received[] = $data;
                parent::handleInput($data);
            }
        };
        $tui->add($native);
        $view = (new HtmlBuilder())->build('<input id="target" accesskey="s">');
        if ('ancestor' === $block) {
            $parent = new ContainerWidget()->setStyle(new Style()->withHidden());
            $tui->add($parent);
            $view->mount($tui, $parent);
        } else {
            if ('hidden' === $block) {
                $view->getRoot()->setStyle(new Style()->withHidden());
            } else {
                $view->getRoot()->setState(AbstractWidget::STATE_DISABLED);
            }
            $view->mount($tui);
        }
        $tui->handleInput("\x1bs");
        $this->assertSame($native, $tui->getFocus());
        $this->assertSame(["\x1bs"], $native->received);
        $this->assertNull($view->getSession()->getFocusedElement());
        $view->unmount();
    }

    public static function provideNativeShortcutBlocks(): iterable
    {
        yield 'own hidden style' => ['hidden'];
        yield 'hidden native parent' => ['ancestor'];
        yield 'native disabled state' => ['disabled'];
    }

    public function testTheOriginalHiddenContentFocusOrderUsesTheCoreDocument()
    {
        $html = <<<'HTML'
            <style>.skipped { content-visibility: hidden; border: 1px solid }</style>
            <div class="skipped"><input id="a" aria-label="a"></div>
            <input id="b" aria-label="b">
            <input id="c" aria-label="c">
            HTML;
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view = (new HtmlBuilder())->build($html)->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $this->assertTrue(null === $tui->getFocus());
            $tui->handleInput("\x1b[17~");
            $order = [$view->getSession()->getFocusedElement()->id];
            for ($i = 0; $i < 2; ++$i) {
                $tui->handleInput("\t");
                $order[] = $view->getSession()->getFocusedElement()->id;
            }
            $this->assertSame(['b', 'c', 'b'], $order);
        } finally {
            $tui->stop();
            $view->unmount();
        }
    }

    public function testTheFirstDocumentFocusSkipsWhatCssHides()
    {
        $html = <<<'HTML'
            <style>.gone { display: none } .invisible { visibility: hidden }</style>
            <input id="a" aria-label="a" class="gone">
            <div class="invisible"><input id="b" aria-label="b"></div>
            <input id="c" aria-label="c">
            HTML;
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view = (new HtmlBuilder())->build($html)->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $tui->handleInput("\x1b[17~");
            $this->assertSame('c', $view->getSession()->getFocusedElement()->id);
        } finally {
            $tui->stop();
            $view->unmount();
        }
    }

    public function testUnmountRemovesTheDocumentFocusAndAccessKeyListeners()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $native = new InputWidget();
        $tui->add($native);
        $view = (new HtmlBuilder())->build('<input id="field" accesskey="s">')->mount($tui);
        $view->unmount();
        $view->getSession()->focus($view->getById('field'));
        $this->assertSame($native, $tui->getFocus());
        $view->getSession()->focus(null);
        $tui->handleInput("\x1bs");
        $this->assertNull($view->getSession()->getFocusedElement());
        $this->assertSame($native, $tui->getFocus());
    }

    #[DataProvider('provideConfiguredFocusActions')]
    public function testConfiguredNativeFocusActionsNavigateTheDocument(?Keybindings $bindings, string $next, string $previous)
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10), $bindings);
        $view = (new HtmlBuilder())->build('<input id="a"><input id="b">')->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $tui->handleInput($next);
            $this->assertSame('a', $view->getSession()->getFocusedElement()->id);
            $tui->handleInput($next);
            $this->assertSame('b', $view->getSession()->getFocusedElement()->id);
            $tui->handleInput($previous);
            $this->assertSame('a', $view->getSession()->getFocusedElement()->id);
        } finally {
            $tui->stop();
            $view->unmount();
        }
    }

    public static function provideConfiguredFocusActions(): iterable
    {
        yield 'native defaults' => [null, "\x1b[17~", "\x1b[17;2~"];
        yield 'remapped native actions' => [new Keybindings(['focus_next' => ['ctrl+n'], 'focus_previous' => ['ctrl+p']]), "\x0e", "\x10"];
    }

    #[DataProvider('provideOriginalNativeSelectCycles')]
    public function testTheOriginalSelectFocusCyclesUseNativeFocusActions(string $select, array $order)
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view = (new HtmlBuilder())->build('<form><input id="a" aria-label="a">'.$select.'<input id="c" aria-label="c"></form>')->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            foreach ($order as $id) {
                $tui->handleInput("\x1b[17~");
                $this->assertSame($view->getById($id), $view->getSession()->getFocusedElement());
                $this->assertSame($view->getRoot(), $tui->getFocus());
            }
            foreach ([...\array_slice(array_reverse($order), 1), $order[\count($order) - 1]] as $id) {
                $tui->handleInput("\x1b[17;2~");
                $this->assertSame($view->getById($id), $view->getSession()->getFocusedElement());
            }
        } finally {
            $tui->stop();
            $view->unmount();
        }
    }

    public static function provideOriginalNativeSelectCycles(): iterable
    {
        $options = '<option>x</option><option>y</option>';
        yield 'dropdown' => ['<select id="b" name="b">'.$options.'</select>', ['a', 'b', 'c']];
        yield 'multiple' => ['<select id="b" name="b" multiple>'.$options.'</select>', ['a', 'b', 'c']];
        yield 'list box' => ['<select id="b" name="b" size="4">'.$options.'</select>', ['a', 'b', 'c']];
        yield 'disabled' => ['<select id="b" name="b" disabled>'.$options.'</select>', ['a', 'c']];
        yield 'in a disabled fieldset' => ['<fieldset disabled><select id="b" name="b">'.$options.'</select></fieldset>', ['a', 'c']];
    }

    #[DataProvider('provideConfiguredFocusActions')]
    public function testConfiguredFocusActionsHandOffToOutsideNativeWidgets(?Keybindings $bindings, string $next, string $previous)
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10), $bindings);
        $before = new InputWidget();
        $after = new InputWidget();
        $tui->add($before);
        $view = (new HtmlBuilder())->build('<input id="a"><input id="b">')->mount($tui);
        $tui->add($after);
        $tui->start();
        try {
            $tui->processRender();
            $tui->setFocus($view->getRoot());
            $tui->handleInput($next);
            $this->assertSame('b', $view->getSession()->getFocusedElement()->id);
            $tui->handleInput($next);
            $this->assertSame($after, $tui->getFocus());
            $tui->handleInput($previous);
            $this->assertSame($view->getRoot(), $tui->getFocus());
            $tui->handleInput($previous);
            $this->assertSame('a', $view->getSession()->getFocusedElement()->id);
            $tui->handleInput($previous);
            $this->assertSame($before, $tui->getFocus());
        } finally {
            $tui->stop();
            $view->unmount();
        }
    }

    public function testNativeFocusActionsDoNotInventDomTabEvents()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view = (new HtmlBuilder())->build('<input id="a"><input id="b">')->mount($tui);
        $keys = [];
        $view->getSession()->on('keydown', static function (\Symfony\Component\HtmlRenderer\Event\DocumentEvent $event) use (&$keys): void { $keys[] = $event->data['key']->key; });
        $tui->start();
        try {
            $tui->processRender();
            $tui->handleInput("\x1b[17~");
            $tui->handleInput("\x1b[17~");
            $this->assertSame([], $keys);
            $tui->handleInput("\t");
            $this->assertSame(['Tab'], $keys);
        } finally {
            $tui->stop();
            $view->unmount();
        }
    }

    public function testAPreselectedWrapperAdoptsAutofocusWhenItIsAttached()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view = (new HtmlBuilder())->build('<input id="a"><input id="b" autofocus><input id="c">');
        $view->getRoot()->setFocused(true);
        $view->mount($tui);
        $this->assertSame('b', $view->getSession()->getFocusedElement()->id);
        $this->assertSame($view->getRoot(), $tui->getFocus());
        $view->unmount();
    }

    public function testAFocusCallbackCanWithdrawThePreselectedWrapperDuringAttachment()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view = (new HtmlBuilder())->build('<input id="a"><input id="b" autofocus>');
        $view->getRoot()->setFocused(true);
        $events = [];
        $view->getSession()->on('focus', static function (\Symfony\Component\HtmlRenderer\Event\DocumentEvent $event) use ($view, &$events): void {
            $events[] = $event->target->id;
            $view->getRoot()->setFocused(false);
        });
        $view->mount($tui);
        $this->assertSame(['b'], $events);
        $this->assertFalse($view->getRoot()->isFocused());
        $this->assertNull($view->getSession()->getFocusedElement());
        $this->assertTrue(null === $tui->getFocus());
        $view->unmount();
    }

    public function testOnlyTheRealTabPathDispatchesItsCancelableKeydown()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $view = (new HtmlBuilder())->build('<input id="a"><input id="b">')->mount($tui);
        $count = 0;
        $view->getSession()->on('keydown', static function (\Symfony\Component\HtmlRenderer\Event\DocumentEvent $event) use (&$count): void {
            if ('Tab' === $event->data['key']->key) {
                ++$count;
                $event->preventDefault();
            }
        });
        $tui->start();
        try {
            $tui->processRender();
            $tui->handleInput("\x1b[17~");
            $tui->handleInput("\t");
            $this->assertSame('a', $view->getSession()->getFocusedElement()->id);
            $this->assertSame(1, $count);
            $tui->handleInput("\x1b[17~");
            $this->assertSame('b', $view->getSession()->getFocusedElement()->id);
            $this->assertSame(1, $count);
        } finally {
            $tui->stop();
            $view->unmount();
        }
    }

    #[DataProvider('provideActiveDocumentAccessKeys')]
    public function testAccessKeysRemainInThePhysicallyFocusedDocument(string $html, bool $preventDefault)
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $first = (new HtmlBuilder())->build('<input id="first" accesskey="s">')->mount($tui);
        $second = (new HtmlBuilder())->build($html)->mount($tui);
        $keys = [];
        $second->getSession()->on('keydown', static function (\Symfony\Component\HtmlRenderer\Event\DocumentEvent $event) use (&$keys, $preventDefault): void {
            $keys[] = $event->data['key']->key;
            if ($preventDefault) {
                $event->preventDefault();
            }
        });
        $tui->setFocus($second->getRoot());
        $tui->handleInput("\x1bs");
        $this->assertSame($second->getRoot(), $tui->getFocus());
        $this->assertSame($second->getById('second'), $second->getSession()->getFocusedElement());
        $this->assertSame(['s'], $keys);
        $this->assertNull($first->getSession()->getFocusedElement());
        $second->unmount();
        $first->unmount();
    }

    public static function provideActiveDocumentAccessKeys(): iterable
    {
        yield 'duplicate key' => ['<input id="second" accesskey="s">', false];
        yield 'unmatched active document' => ['<input id="second" accesskey="x">', false];
        yield 'active document prevents default' => ['<input id="second"><input id="shortcut" accesskey="s">', true];
    }
}
