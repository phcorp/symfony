<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Html;

use Symfony\Component\Gui\Event\FormSubmitEvent;
use Symfony\Component\Gui\Event\LinkEvent;
use Symfony\Component\Gui\Exception\LogicException;
use Symfony\Component\Gui\Mapper\HostEvent;
use Symfony\Component\Gui\Mapper\Node;
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\Event\WheelEvent;
use Symfony\Component\HtmlRenderer\FormSubmission;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Event\InputEvent;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\BracketedPasteTrait;
use Symfony\Component\Tui\Widget\FocusableInterface;
use Symfony\Component\Tui\Widget\KeybindingsTrait;
use Symfony\Component\Tui\Widget\ScheduledTickTrait;
use Symfony\Component\Tui\Widget\Util\StringUtils;
use Symfony\Component\Tui\Widget\WidgetContext;

/**
 * An HTML document, laid out by the HtmlRenderer component and drawn by the
 * window with its own text, graphics and controls.
 *
 *     $page = HtmlWidget::fromString('<h1>Hello</h1><form>...</form>');
 *     $page->on(FormSubmitEvent::class, static fn (FormSubmitEvent $event) => save($event->getValues()));
 *     $app->getTui()->add($page);
 *
 * It fills the room it has, and scrolls the document in it. It only draws in
 * a window: a terminal has no pixels.
 *
 * @experimental
 */
final class HtmlWidget extends AbstractWidget implements FocusableInterface
{
    use BracketedPasteTrait;
    use KeybindingsTrait;
    use ScheduledTickTrait;

    private const CURSORS = ['default' => true, 'none' => true, 'context-menu' => true, 'help' => true, 'pointer' => true, 'progress' => true, 'wait' => true, 'cell' => true, 'crosshair' => true, 'text' => true, 'vertical-text' => true, 'alias' => true, 'copy' => true, 'move' => true, 'no-drop' => true, 'not-allowed' => true, 'grab' => true, 'grabbing' => true, 'all-scroll' => true, 'col-resize' => true, 'row-resize' => true, 'n-resize' => true, 'e-resize' => true, 's-resize' => true, 'w-resize' => true, 'ne-resize' => true, 'nw-resize' => true, 'se-resize' => true, 'sw-resize' => true, 'ew-resize' => true, 'ns-resize' => true, 'nesw-resize' => true, 'nwse-resize' => true, 'zoom-in' => true, 'zoom-out' => true];
    private const FRAME_INTERVAL = 1 / 60;

    private bool $focused = false;
    /** Whether an element takes the focus at the next frame, unless one gets it before */
    private bool $focusesElement = false;
    /** @var \WeakReference<\Dom\Element>|null The element that had the focus when the widget lost it */
    private ?\WeakReference $lastFocused = null;
    /** @var array{float, float}|null The size the host gives the document, in pixels */
    private ?array $size = null;
    private ?SurfaceHost $host = null;
    private ?SurfaceControls $controls = null;
    private ?DisplayListEncoder $encoder = null;
    /** @var 'light'|'dark'|null */
    private ?string $appearance = null;
    /** The context the widget gave the session: another one is from the application */
    private ?RenderingContext $context = null;
    private ?RenderingContext $callerContext = null;
    private ?DisplayList $encoded = null;
    /** @var 'light'|'dark' */
    private string $encodedScheme = 'light';
    /** @var list<array<string, mixed>> */
    private array $ops = [];
    /** @var array{float, float, \Closure(string): void}|null The last move of the pointer, not given to the document yet */
    private ?array $move = null;
    /** @var list<\Closure(): void> */
    private array $subscriptions = [];
    private ?\Closure $inputListener = null;
    private ?float $lastAnimationTick = null;

    public function __construct(
        private readonly RenderSession $session,
    ) {
    }

    /**
     * @param ResourceLoader|null $resourceLoader What the document may load; without one, only data: URLs
     */
    public static function fromString(string $html, ?ResourceLoader $resourceLoader = null): self
    {
        return new self(new RenderSession(\Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR, 'UTF-8'), new RenderingContext(800, 600, resourceLoader: $resourceLoader)));
    }

    /**
     * The document and its state: what it shows changes with its DOM, after {@see RenderSession::invalidate()}, and
     * with its methods.
     */
    public function getSession(): RenderSession
    {
        return $this->session;
    }

    public function isFocused(): bool
    {
        return $this->focused;
    }

    public function setFocused(bool $focused): static
    {
        if ($this->focused === $focused) {
            return $this;
        }
        $this->focused = $focused;
        if ($focused) {
            $this->focusesElement = null === $this->session->getFocusedElement();
        } else {
            $this->focusesElement = false;
            $element = $this->session->getFocusedElement();
            $this->lastFocused = null === $element ? null : \WeakReference::create($element);
            $this->session->focus(null);
        }
        $this->invalidate();

        return $this;
    }

    public function render(RenderContext $context): array
    {
        throw new LogicException(\sprintf('"%s" draws in the window of a native host, not in a terminal: check "Application::isNative()" before adding one.', self::class));
    }

    public function handleInput(string $data): void
    {
        if ($this->hasState(self::STATE_DISABLED) || null !== $this->onInput && ($this->onInput)($data)) {
            return;
        }
        $this->focusElement();
        if (null !== $paste = $this->processBracketedPaste($data)) {
            $paste = str_replace(["\r\n", "\r"], "\n", StringUtils::decodeCtrlLetterKeys($paste));
            $this->submit($this->session->key(new KeyboardEvent('Unidentified', StringUtils::stripControlBytes(AnsiUtils::stripAnsiCodes(StringUtils::sanitizeUtf8($paste))))));
        }
        if ('' !== $data && null !== $key = $this->keyboardEvent($data)) {
            $this->submit($this->session->key($key));
        }
        $this->update();
    }

    /**
     * The element drawn at a position of the surface, in pixels.
     */
    public function getElementAt(float $x, float $y): ?\Dom\Element
    {
        return null === $this->size ? null : $this->session->render()->hitTest($x, $y);
    }

    /**
     * The size the host gives the surface.
     *
     * @internal
     */
    public function resize(float $width, float $height): void
    {
        $size = $width > 0 && $height > 0 ? [$width, $height] : null;
        if ($size === $this->size) {
            return;
        }
        $this->size = $size;
        $this->update();
    }

    /**
     * @return array{list<array<string, mixed>>, list<Node>} What to draw, and the native controls over it
     *
     * @internal
     */
    public function draw(SurfaceHost $host): array
    {
        if ($host !== $this->host) {
            $this->host = $host;
            $this->controls = new SurfaceControls($this->session, $host->hasCapability(...));
            $this->encoder = $this->encoded = null;
            $this->context = null;
        }
        // The host tells the size of the surface once it has one
        if (null === $this->size) {
            return [[], []];
        }
        [$width, $height] = $this->size;

        $host->textMeasurer->prepare($this->session->getDocument());
        $revealFocus = $this->prepareContext($host, $width, $height) && $host->touch;
        $this->focusElement();
        $this->flushMove();
        if ($revealFocus && null !== $element = $this->session->getFocusedElement()) {
            // The keyboard on screen took some of the room
            $this->session->scrollIntoView($element, true);
        }

        $result = $this->session->render();
        $scheme = DocumentStyle::usedScheme($result->getComputedStyle($this->session->getDocument()->documentElement)['color-scheme'] ?? '', $this->appearance ?? 'light');
        $result = $this->controls->synchronize($result, $width, $height, $scheme);
        $list = $result->getDisplayList();
        if ($list !== $this->encoded || $scheme !== $this->encodedScheme) {
            $this->encoder ??= new DisplayListEncoder($host->scale, $host->hasCapability('svg'), $this->colorLookup());
            $this->ops = [
                DisplayListEncoder::background($width, $height, DocumentStyle::canvas($scheme)),
                ...$this->encoder->encode($list, $width, $height, $scheme),
            ];
            $this->encoded = $list;
            $this->encodedScheme = $scheme;
            $host->useImages($this, $this->encoder->getImages());
        }
        $this->updateAnimationTick();

        return [$this->ops, $this->controls->nodes($result, $width, $height, $this->hasState(self::STATE_DISABLED))];
    }

    /**
     * The key of the native control that has the focus, if one does.
     *
     * @internal
     */
    public function getFocusedControl(): ?string
    {
        $element = $this->focused ? $this->session->getFocusedElement() : null;

        return null === $element ? null : $this->controls?->getKey($element);
    }

    /**
     * Focuses the document without one of its elements, like a click on none.
     *
     * @internal
     */
    public function keepFocus(): void
    {
        $this->focusesElement = false;
    }

    /**
     * What the user does on a native control.
     *
     * @internal
     */
    public function handleControl(string $key, HostEvent $event): void
    {
        if (null === ($element = $this->controls?->getElement($key)) || !$this->session->containsElement($element)) {
            return;
        }
        $this->focusesElement = false;
        $value = $event->value;
        match ($event->name) {
            'focus' => $this->focusControl($element),
            'change' => $this->changeValue($element, $value),
            'submit' => $this->pressEnter($element, $value),
            'cancel' => $this->submit($this->session->key(new KeyboardEvent('Escape'))),
            'toggle' => \is_bool($value) && $value !== $this->session->isChecked($element) ? $this->submit($this->session->activate($element)) : null,
            'press' => $this->submit($this->session->activate($element)),
            'select' => $this->select($element, \is_int($value) ? [$value] : (array) $value),
            default => null,
        };
        $this->update();
    }

    /**
     * What the pointer does on the surface, at a position in pixels.
     *
     * @param 'press'|'release'|'move'|'leave'|'wheel' $action
     * @param 'left'|'middle'|'right'|null             $button
     * @param \Closure(string): void                   $setCursor Told the CSS cursor of what is under the pointer
     *
     * @internal
     */
    public function handlePointer(string $action, float $x, float $y, ?string $button, bool $shift, float $dx, float $dy, \Closure $setCursor): void
    {
        if (null === $this->size || 'wheel' !== $action && $this->hasState(self::STATE_DISABLED)) {
            return;
        }
        if ('move' === $action) {
            // Only where the pointer is at the next frame matters
            $this->move = [$x, $y, $setCursor];
            $this->update();

            return;
        }
        if ('leave' === $action) {
            $this->move = null;
            $this->session->handlePointer(new PointerEvent('move', -1, -1));
            $this->update();

            return;
        }
        $this->flushMove();
        if ('wheel' === $action) {
            if ($shift && 0.0 === $dx) {
                [$dx, $dy] = [$dy, 0.0];
            }
            $this->session->handleWheel(new WheelEvent($x, $y, $dx, $dy));
            // What came under the pointer is hovered
            $this->move = [$x, $y, $setCursor];
        } else {
            $button = match ($button) {
                'middle' => 1,
                'right' => 2,
                default => 0,
            };
            if ('press' === $action) {
                $this->focusesElement = false;
                $this->getContext()?->getFocusManager()->setFocus($this);
                $this->focusesElement = false;
            }
            $this->submit($this->session->handlePointer(new PointerEvent('press' === $action ? 'down' : 'up', $x, $y, $button, $shift)));
        }
        $this->update();
    }

    /**
     * Follows a link, or does what a click on an element does.
     *
     * @internal
     */
    public function activate(\Dom\Element $element): void
    {
        if ($this->session->containsElement($element)) {
            $this->submit($this->session->activate($element));
            $this->update();
        }
    }

    protected function onAttach(WidgetContext $context): void
    {
        $this->subscriptions = [
            $this->session->onInvalidation($this->update(...)),
            $this->session->on('link', function (DocumentEvent $event): void {
                if (\is_string($href = $event->data['href'] ?? null)) {
                    $this->dispatch(new LinkEvent($this, self::cleanUrl($href), $event->target));
                }
            }),
            // A script of the application may focus an element
            $this->session->on('focus', function (): void {
                $this->focusesElement = false;
                $manager = $this->getContext()?->getFocusManager();
                if ($this !== $manager?->getFocus()) {
                    $manager?->setFocus($this);
                }
            }),
        ];
        $this->inputListener = $this->onInputEvent(...);
        $context->getEventDispatcher()->addListener(InputEvent::class, $this->inputListener);
        $this->updateAnimationTick();
    }

    protected function onDetach(): void
    {
        foreach ($this->subscriptions as $unsubscribe) {
            $unsubscribe();
        }
        $this->subscriptions = [];
        if (null !== $this->inputListener) {
            $this->getContext()?->getEventDispatcher()->removeListener(InputEvent::class, $this->inputListener);
            $this->inputListener = null;
        }
        $this->inPaste = false;
        $this->pasteOverflowed = false;
        $this->pasteBuffer = $this->pasteEndMarkerBuffer = '';
        $this->clearScheduledTick();
        $this->lastAnimationTick = null;
        $this->move = null;
        // The node it is added back with has no size yet
        $this->size = null;
        $this->setFocused(false);
    }

    protected function resolveScheduledTickContext(): ?WidgetContext
    {
        return $this->getContext();
    }

    protected function onScheduledTick(): void
    {
        $now = hrtime(true) / 1e9;
        $elapsed = max(0.0, $now - ($this->lastAnimationTick ?? $now));
        $this->lastAnimationTick = $now;
        if ($elapsed > 0) {
            $this->session->advance($elapsed);
            $this->update();
        }
        $this->updateAnimationTick();
    }

    /**
     * The focus goes from an element to the next one, then out of the document; an access key gives it to its element.
     */
    private function onInputEvent(InputEvent $event): void
    {
        if ($this->isBufferingPaste()) {
            return;
        }
        $manager = $this->getContext()?->getFocusManager();
        if (null === $manager || null === ($key = $this->keyboardEvent($event->getData())) || 'up' === $key->phase) {
            return;
        }
        if (!$this->focused) {
            if ($key->alt && !$key->control && !$key->meta && \in_array($this, $manager->getCycle(), true) && $this->session->focusAccessKey($key->key)) {
                $event->stopPropagation();
            }

            return;
        }
        $tab = 'Tab' === $key->key && !$key->control && !$key->alt && !$key->meta;
        $next = $manager->getKeybindings()->matches($event->getData(), 'focus_next');
        $previous = $manager->getKeybindings()->matches($event->getData(), 'focus_previous');
        if (!$tab && !$next && !$previous) {
            return;
        }
        $event->stopPropagation();
        if (null !== $this->onInput && ($this->onInput)($event->getData())) {
            return;
        }
        $this->focusesElement = false;
        $backward = $tab ? $key->shift : !$next;
        if (!($tab ? $this->session->tab($backward, false) : $this->session->focusNext($backward, false))) {
            $backward ? $manager->focusPrevious() : $manager->focusNext();
            if ($this === $manager->getFocus()) {
                // Nothing else takes the focus: it goes around the document
                $this->session->focusNext($backward);
            }
        }
        $this->update();
    }

    private function focusElement(): void
    {
        if (!$this->focusesElement || null === $this->size) {
            return;
        }
        $this->focusesElement = false;
        $element = $this->lastFocused?->get();
        $this->lastFocused = null;
        try {
            if (null !== $element && $this->session->containsElement($element)) {
                $this->session->focus($element, true);

                return;
            }
        } catch (\InvalidArgumentException) {
            // It cannot take the focus anymore
        }
        $this->session->focusNext();
    }

    private function focusControl(\Dom\Element $element): void
    {
        if ($element === $this->session->getFocusedElement()) {
            return;
        }
        try {
            $this->session->focus($element);
        } catch (\InvalidArgumentException) {
            // The document disabled it meanwhile: the next frame takes the focus back
        }
    }

    private function changeValue(\Dom\Element $element, mixed $value): void
    {
        if ((\is_string($value) || \is_int($value) || \is_float($value)) && (string) $value !== $this->session->getValue($element)) {
            $this->session->setValue($element, (string) $value, true);
        }
    }

    private function pressEnter(\Dom\Element $element, mixed $value): void
    {
        $this->focusControl($element);
        $this->changeValue($element, $value);
        if ($this->session->containsElement($element) && $element === $this->session->getFocusedElement()) {
            $this->submit($this->session->key(new KeyboardEvent('Enter')));
        }
    }

    /**
     * @param array<mixed> $indexes
     */
    private function select(\Dom\Element $select, array $indexes): void
    {
        $options = SurfaceControls::options($select);
        $values = [];
        foreach ($indexes as $index) {
            if (\is_int($index) && isset($options[$index])) {
                $values[] = SurfaceControls::optionValue($options[$index]);
            }
        }
        if ($values !== $this->session->getSelectedValues($select)) {
            $this->session->select($select, $values);
        }
    }

    private function flushMove(): void
    {
        if (null === $this->move) {
            return;
        }
        [$x, $y, $setCursor] = $this->move;
        $this->move = null;
        $this->submit($this->session->handlePointer(new PointerEvent('move', $x, $y)));
        $result = $this->session->render();
        $element = $result->hitTest($x, $y);
        $cursor = null === $element ? 'auto' : strtolower(trim((string) preg_replace('/^.*,/s', '', $result->getComputedStyle($element)['cursor'] ?? 'auto')));
        if ('auto' === $cursor && null !== $element) {
            $cursor = self::isTextField($element) ? 'text' : 'default';
        }
        $setCursor(isset(self::CURSORS[$cursor]) ? $cursor : 'default');
    }

    /**
     * The address of a link the way browsers read it: one that a document gives may hold lines that a terminal it is
     * pasted in would run.
     *
     * @internal
     */
    public static function cleanUrl(string $url): string
    {
        $url = str_replace(["\t", "\r", "\n"], '', trim($url, "\x00..\x20"));

        return preg_replace_callback('/[\x00-\x20\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\xA8\xA9]/', static fn (array $m): string => rawurlencode($m[0]), $url) ?? '';
    }

    /**
     * @internal
     */
    public static function isTextField(\Dom\Element $element): bool
    {
        return 'textarea' === $element->localName || 'input' === $element->localName && !\in_array(strtolower($element->getAttribute('type') ?? 'text'), ['checkbox', 'radio', 'range', 'submit', 'reset', 'button', 'image', 'color', 'hidden'], true);
    }

    /**
     * Gives the session the fonts, the size and the colors of the window, over the context of the application.
     *
     * @return bool Whether the document has another size
     */
    private function prepareContext(SurfaceHost $host, float $width, float $height): bool
    {
        $current = $this->session->getContext();
        $appearance = $host->isDark() ? 'dark' : 'light';
        if (null === $this->callerContext || $current !== $this->context && null !== $this->context) {
            $this->callerContext = $current;
            $this->context = null;
        }
        $resized = null === $this->context || $width !== $this->context->width || $height !== $this->context->height;
        if (!$resized && $appearance === $this->appearance) {
            return false;
        }
        $this->appearance = $appearance;
        $caller = $this->callerContext;
        $pointer = $host->touch ? ['pointer' => 'coarse', 'any-pointer' => 'coarse', 'hover' => 'none', 'any-hover' => 'none'] : ['pointer' => 'fine', 'any-pointer' => 'fine', 'hover' => 'hover', 'any-hover' => 'hover'];
        $this->session->setContext(new RenderingContext(
            $width, $height, $host->textMeasurer, $caller->resourceLoader, $caller->layoutMetrics ?? $host->layoutMetrics, $caller->defaultFont,
            $caller->mediaFeatures + $pointer + ['type' => ['screen'], 'prefers-color-scheme' => $appearance, 'resolution' => $host->scale, 'color' => 8, 'color-gamut' => 'srgb', 'update' => 'fast', 'grid' => 0],
            $caller->userAgentStylesheet ?? DocumentStyle::getStyleSheet($appearance), $caller->colors, $caller->hyphenator, $caller->replacedContentResolver, $this->colorLookup(),
            $caller->allowUnitlessLengths, true,
        ));
        $this->context = $this->session->getContext();

        return $resized;
    }

    private function colorLookup(): \Closure
    {
        $lookup = $this->callerContext?->colorLookup;

        return null === $lookup ? DocumentStyle::lookUpColor(...) : static fn (string $name, string $scheme): ?array => $lookup($name, $scheme) ?? DocumentStyle::lookUpColor($name, $scheme);
    }

    private function submit(FormSubmission|false|null $submission): void
    {
        if (!$submission instanceof FormSubmission) {
            return;
        }
        $values = [];
        foreach ($submission->values as $name => $submitted) {
            foreach ((array) $submitted as $value) {
                if (str_ends_with((string) $name, '[]')) {
                    $list = $values[substr($name, 0, -2)] ?? [];
                    $values[substr($name, 0, -2)] = [...\is_array($list) ? $list : [$list], $value];
                } else {
                    $values[$name] = $value;
                }
            }
        }
        $this->dispatch(new FormSubmitEvent($this, $submission->form, $values, $submission->submitter, $submission->action, $submission->method));
    }

    private function updateAnimationTick(): void
    {
        if (null !== $this->getContext() && null !== $this->size && $this->session->isAnimating()) {
            $this->lastAnimationTick ??= hrtime(true) / 1e9;
            $this->startScheduledTick(self::FRAME_INTERVAL);
        } else {
            $this->clearScheduledTick();
            $this->lastAnimationTick = null;
        }
    }

    private function update(): void
    {
        $this->invalidate();
        $this->getContext()?->requestRender();
    }

    private function keyboardEvent(string $data): ?KeyboardEvent
    {
        $parser = $this->getKeybindings()->getParser();
        $release = $parser->isKeyRelease($data);
        if ($release && !$parser->isKittyProtocolActive()) {
            return null;
        }
        $parsed = $parser->parse($data);
        $modifiers = $parsed['modifiers'] ?? [];
        $identifier = $parsed['key'] ?? '';
        $name = '+' === $identifier || str_ends_with($identifier, '++') ? '+' : substr($identifier, (false === $offset = strrpos($identifier, '+')) ? 0 : $offset + 1);
        $control = \in_array('ctrl', $modifiers, true);
        $alt = \in_array('alt', $modifiers, true);
        $meta = (bool) array_intersect($modifiers, ['meta', 'super', 'hyper']);
        $text = $parser->decodePrintable($data);
        if (null === $text && !str_contains($data, "\x1b") && !$control && !$alt && !$meta) {
            $text = StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($data));
            $text = '' === $text ? null : $text;
        }

        return new KeyboardEvent(match ($name) {
            '' => 'Unidentified',
            'left' => 'ArrowLeft',
            'right' => 'ArrowRight',
            'up' => 'ArrowUp',
            'down' => 'ArrowDown',
            'page_up' => 'PageUp',
            'page_down' => 'PageDown',
            'home', 'end', 'backspace', 'delete', 'enter', 'space', 'tab', 'escape' => ucfirst($name),
            default => $name,
        }, $text, \in_array('shift', $modifiers, true), $control, $alt, $meta, $parser->isKittyProtocolActive() ? ($release ? 'up' : 'down') : 'press');
    }
}
