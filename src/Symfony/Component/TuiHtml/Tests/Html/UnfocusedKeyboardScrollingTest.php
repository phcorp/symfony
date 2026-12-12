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
use Symfony\Component\Tui\Event\InputEvent;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class UnfocusedKeyboardScrollingTest extends TestCase
{
    private array $mounted = [];

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$tui, $view]) {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('densities')]
    public function testOriginalPageKeysScrollTheFirstContainerWithoutFocus(Density $density)
    {
        [$tui, $view, $terminal] = $this->mount('<p>Read me</p><div id="box" style="overflow: auto; max-height: 3">'.implode('', array_map(static fn (int $n): string => '<p>line '.$n.'</p>', range(1, 6))).'</div>', $density);
        $source = $view->getDocument()->saveHtml();
        $box = $view->getById('box');
        $fallback = [];
        $tui->getEventDispatcher()->addListener(InputEvent::class, static function (InputEvent $event) use (&$fallback): void { $fallback[] = $event->getData(); }, -100);
        self::assertNull($tui->getFocus());
        self::assertNull($view->getSession()->getFocusedElement());
        $tui->handleInput("\x1b[6~");
        self::assertSame([0.0, 32.0], $view->getSession()->getScroll($box));
        $tui->handleInput('x');
        self::assertSame([0.0, 32.0], $view->getSession()->getScroll($box));
        self::assertSame(['x'], $fallback);
        $tui->processRender();
        $screen = new ScreenBuffer(50, 20);
        $screen->write($terminal->getOutput());
        self::assertSame(['Read me', 'line 3', 'line 4', 'line 5'], array_map(static fn (string $line): string => rtrim($line, ' │┃'), \array_slice(explode("\n", $screen->getScreen()), 0, 4)));
        self::assertSame($source, $view->getDocument()->saveHtml());
        self::assertSame($box, $view->getById('box'));
        self::assertNull($tui->getFocus());
    }

    public static function densities(): iterable
    {
        yield [Density::Regular];
        yield [Density::Condensed];
    }

    public function testAnotherNativeWidgetKeepsItsInputAndFocus()
    {
        [$tui, $view] = $this->mount($this->scroller());
        $native = new class extends InputWidget {
            public array $received = [];

            public function handleInput(string $data): void
            {
                $this->received[] = $data;
            }
        };
        $tui->add($native);
        $tui->setFocus($native);
        $tui->handleInput("\x1b[6~");
        self::assertSame(["\x1b[6~"], $native->received);
        self::assertSame($native, $tui->getFocus());
        self::assertSame([0.0, 0.0], $view->getSession()->getScroll($view->getById('box')));
    }

    #[DataProvider('documentEligibility')]
    public function testTheFirstHandlingDocumentReceivesUnfocusedScrollKeys(string $block)
    {
        $tui = new Tui(null, new VirtualTerminal(50, 20));
        $firstParent = new ContainerWidget();
        $secondParent = new ContainerWidget();
        $tui->add($firstParent)->add($secondParent);
        $first = $this->view('no-room' === $block ? '<p>short</p>' : $this->scroller('boundary-contain' === $block ? 'overscroll-behavior:contain' : ''));
        if ('hidden' === $block) {
            $first->getRoot()->setStyle(new Style()->withHidden());
        }
        if ('ancestor' === $block) {
            $firstParent->setStyle(new Style()->withHidden());
        }
        if ('disabled' === $block) {
            $first->getRoot()->setState(AbstractWidget::STATE_DISABLED);
        }
        $second = $this->view($this->scroller());
        $first->mount($tui, $firstParent);
        $second->mount($tui, $secondParent);
        $this->mounted[] = [$tui, $first];
        $this->mounted[] = [$tui, $second];
        $tui->start();
        $tui->setFocus(null);
        $tui->processRender();
        if (str_starts_with($block, 'boundary-')) {
            $first->getSession()->scroll($first->getById('box'), 0, 48);
            $tui->processRender();
        }
        $tui->handleInput("\x1b[6~");
        $secondExpected = \in_array($block, ['no-room', 'hidden', 'ancestor', 'disabled', 'boundary-auto'], true) ? 32.0 : 0.0;
        self::assertSame([0.0, $secondExpected], $second->getSession()->getScroll($second->getById('box')));
        if ('no-room' !== $block) {
            self::assertSame([0.0, str_starts_with($block, 'boundary-') ? 48.0 : ('none' === $block ? 32.0 : 0.0)], $first->getSession()->getScroll($first->getById('box')));
        }
        self::assertNull($tui->getFocus());
    }

    public static function documentEligibility(): iterable
    {
        foreach (['none', 'no-room', 'hidden', 'ancestor', 'disabled', 'boundary-auto', 'boundary-contain'] as $block) {
            yield [$block];
        }
    }

    public function testUnrelatedModifiedAndPastedKeysRemainAvailableToTheHost()
    {
        [$tui, $view] = $this->mount($this->scroller());
        $keys = ['x', "\x1b[5~", "\x1b[6;5~", "\x1b[6;2~", "\x1b[6;3~", "\x1b[6;9~", "\x1b[200~\x1b[6~\x1b[201~"];
        $fallback = [];
        $tui->getEventDispatcher()->addListener(InputEvent::class, static function (InputEvent $event) use (&$fallback): void { $fallback[] = $event->getData(); }, -100);
        foreach ($keys as $key) {
            $tui->handleInput($key);
        }
        self::assertSame($keys, $fallback);
        self::assertSame([0.0, 0.0], $view->getSession()->getScroll($view->getById('box')));
    }

    #[DataProvider('containment')]
    public function testNoMovementCanBeEitherUnhandledOrOwned(string $containment, bool $consumed)
    {
        [$tui, $view] = $this->mount($this->scroller('overscroll-behavior:'.$containment));
        $session = $view->getSession();
        $box = $view->getById('box');
        $session->scroll($box, 0, 48);
        $tui->processRender();
        $fallback = 0;
        $tui->getEventDispatcher()->addListener(InputEvent::class, static function () use (&$fallback): void { ++$fallback; }, -100);
        $tui->handleInput("\x1b[6~");
        self::assertSame($consumed ? 0 : 1, $fallback);
        self::assertSame([0.0, 48.0], $session->getScroll($box));
    }

    public static function containment(): iterable
    {
        yield ['auto', false];
        yield ['contain', true];
    }

    public function testSmoothRequestsAreOwnedBeforeTheUsedOffsetMoves()
    {
        [$tui, $view] = $this->mount($this->scroller('scroll-behavior:smooth'));
        $fallback = 0;
        $tui->getEventDispatcher()->addListener(InputEvent::class, static function () use (&$fallback): void { ++$fallback; }, -100);
        $tui->handleInput("\x1b[6~");
        self::assertSame(0, $fallback);
        self::assertSame([0.0, 0.0], $view->getSession()->getScroll($view->getById('box')));
        self::assertTrue($view->getSession()->isAnimating());
        $view->getSession()->advance(.125);
        self::assertGreaterThan(0, $view->getSession()->getScroll($view->getById('box'))[1]);
    }

    public function testStoppedScrollEventsCannotHideKeyboardConsumption()
    {
        [$tui, $view] = $this->mount($this->scroller());
        $seen = $fallback = 0;
        $view->getSession()->on('scroll', static fn ($event) => $event->stopPropagation(), $view->getById('box'));
        $view->getSession()->on('scroll', static function () use (&$seen): void { ++$seen; });
        $tui->getEventDispatcher()->addListener(InputEvent::class, static function () use (&$fallback): void { ++$fallback; }, -100);
        $tui->handleInput("\x1b[6~");
        self::assertSame(0, $seen);
        self::assertSame(0, $fallback);
        self::assertSame([0.0, 32.0], $view->getSession()->getScroll($view->getById('box')));
    }

    public function testDetachingDuringTheScrollDoesNotLeaveAnInputListener()
    {
        [$tui, $view] = $this->mount($this->scroller());
        $view->getSession()->on('scroll', static fn () => $view->unmount());
        $tui->handleInput("\x1b[6~");
        self::assertNull($view->getRoot()->getContext());
        self::assertSame([0.0, 32.0], $view->getSession()->getScroll($view->getById('box')));
        $tui->handleInput("\x1b[6~");
        self::assertSame([0.0, 32.0], $view->getSession()->getScroll($view->getById('box')));
    }

    public function testAThrowingScrollListenerDoesNotPoisonTheNextKey()
    {
        [$tui, $view] = $this->mount($this->scroller());
        $off = $view->getSession()->on('scroll', static fn () => throw new \RuntimeException('scroll listener'));
        try {
            $tui->handleInput("\x1b[6~");
            self::fail('The actual scroll callback must run.');
        } catch (\RuntimeException $exception) {
            self::assertSame('scroll listener', $exception->getMessage());
        }
        $off();
        $tui->handleInput("\x1b[6~");
        self::assertSame([0.0, 48.0], $view->getSession()->getScroll($view->getById('box')));
    }

    public function testAReentrantScrollUsesTheCurrentOffsetAndKeepsTheInputOwned()
    {
        [$tui, $view] = $this->mount($this->scroller());
        $calls = 0;
        $view->getSession()->on('scroll', static function () use ($view, &$calls): void {
            if (1 === ++$calls) {
                $view->getSession()->key(new \Symfony\Component\HtmlRenderer\Event\KeyboardEvent('PageDown'));
            }
        });
        $tui->handleInput("\x1b[6~");
        self::assertSame(2, $calls);
        self::assertSame([0.0, 48.0], $view->getSession()->getScroll($view->getById('box')));
    }

    public function testANativeFocusChosenByAScrollCallbackIsPreserved()
    {
        [$tui, $view] = $this->mount($this->scroller());
        $native = new class extends InputWidget {
            public array $received = [];

            public function handleInput(string $data): void
            {
                $this->received[] = $data;
            }
        };
        $tui->add($native);
        $tui->setFocus(null);
        $view->getSession()->on('scroll', static fn () => $tui->setFocus($native));
        $tui->handleInput("\x1b[6~");
        self::assertSame($native, $tui->getFocus());
        self::assertSame([], $native->received, 'The already consumed key is not redelivered to the new focus.');
        $tui->handleInput("\x1b[6~");
        self::assertSame(["\x1b[6~"], $native->received);
        self::assertSame([0.0, 32.0], $view->getSession()->getScroll($view->getById('box')));
    }

    public function testNativeStdinBufferDoesNotTurnChunkedPasteContentsIntoScrollKeys()
    {
        [$tui, $view] = $this->mount($this->scroller());
        $input = new \Symfony\Component\Tui\Input\StdinBuffer();
        $input->onData($tui->handleInput(...));
        $input->onPaste(static fn (string $text) => $tui->handleInput("\x1b[200~".$text."\x1b[201~"));
        foreach (["\x1b[200~", "\x1b[6~", "\x1b[201~"] as $chunk) {
            $input->process($chunk);
        }
        self::assertSame([0.0, 0.0], $view->getSession()->getScroll($view->getById('box')));
        $input->process("\x1b[6~");
        self::assertSame([0.0, 32.0], $view->getSession()->getScroll($view->getById('box')));
    }

    #[DataProvider('policyMutations')]
    public function testFocusPolicyCallbacksCannotDispatchToAnOwnerTheyRevoked(string $mutation)
    {
        [$tui, $view] = $this->mount($this->scroller());
        $native = new class extends InputWidget {
            public array $received = [];

            public function handleInput(string $data): void
            {
                $this->received[] = $data;
            }
        };
        $tui->add($native);
        $tui->setFocus('entry-native-focus' === $mutation ? $native : null);
        $policy = new class($view, $tui, $native, $mutation) implements \Symfony\Component\Tui\Focus\FocusPolicyInterface {
            private bool $called = false;

            public function __construct(private HtmlView $view, private Tui $tui, private InputWidget $native, private string $mutation)
            {
            }

            public function allowsFocus(AbstractWidget $widget): bool
            {
                if (!$this->called && $widget === $this->view->getRoot()) {
                    $this->called = true;
                    if ('focus' === $this->mutation) {
                        $this->tui->setFocus($this->native);
                    } else {
                        $this->view->unmount();
                    }
                }

                return true;
            }

            public function orderFocusCycle(array $widgets): array
            {
                return $widgets;
            }
        };
        $tui->getFocusManager()->setPolicy($policy);
        $tui->handleInput("\x1b[6~");
        self::assertSame([0.0, 0.0], $view->getSession()->getScroll($view->getById('box')));
        if ('entry-native-focus' === $mutation) {
            self::assertNotNull($view->getRoot()->getContext());
            self::assertSame(["\x1b[6~"], $native->received);
        } elseif ('detach' === $mutation) {
            self::assertNull($view->getRoot()->getContext());
        } else {
            self::assertSame($native, $tui->getFocus());
            self::assertSame(["\x1b[6~"], $native->received);
        }
    }

    public static function policyMutations(): iterable
    {
        yield ['detach'];
        yield ['focus'];
        yield ['entry-native-focus'];
    }

    public function testTheFocusedAdapterSeparatesAnUnhandledKeyFromAFormSubmission()
    {
        [$tui, $view] = $this->mount('<form><input name="value" value="x"><button id="go">Go</button></form>');
        $submissions = [];
        $view->getRoot()->on(\Symfony\Component\TuiHtml\Event\FormSubmitEvent::class, static function ($event) use (&$submissions): void { $submissions[] = $event; });
        $view->getSession()->focus($view->getById('go'));
        $tui->processRender();
        $tui->handleInput("\x1b[6~");
        self::assertSame([], $submissions);
        self::assertSame($view->getById('go'), $view->getSession()->getFocusedElement());
        $tui->handleInput("\r");
        self::assertCount(1, $submissions);
        self::assertSame(['value' => 'x'], $submissions[0]->getValues());
    }

    private function mount(string $html, Density $density = Density::Regular): array
    {
        $terminal = new VirtualTerminal(50, 20);
        $tui = new Tui(null, $terminal);
        $view = $this->view($html, $density);
        $view->mount($tui);
        $this->mounted[] = [$tui, $view];
        $tui->start();
        $tui->setFocus(null);
        $tui->processRender();

        return [$tui, $view, $terminal];
    }

    private function view(string $html, Density $density = Density::Regular): HtmlView
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setDensity($density)->setMediaContext(new MediaContext(50, 20, ColorScheme::Dark, $density, false, false, false, new CellSize(8, 16)));

        return $view;
    }

    private function scroller(string $extra = ''): string
    {
        return '<div id="box" style="overflow:auto;max-height:3;'.$extra.'">'.implode('', array_map(static fn (int $n): string => '<p>line '.$n.'</p>', range(1, 6))).'</div>';
    }
}
