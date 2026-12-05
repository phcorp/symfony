<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Widget;

use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\Event\WheelEvent;
use Symfony\Component\HtmlRenderer\Exception\LogicException;
use Symfony\Component\HtmlRenderer\FormSubmission;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Paint\Filter;
use Symfony\Component\HtmlRenderer\Paint\PaintOrder;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\HtmlRenderer\RenderSession;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Ansi\Bidi;
use Symfony\Component\Tui\Event\InputEvent;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\RendererDecoratorInterface;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\BracketedPasteTrait;
use Symfony\Component\Tui\Widget\FocusableInterface;
use Symfony\Component\Tui\Widget\KeybindingsTrait;
use Symfony\Component\Tui\Widget\ScheduledTickTrait;
use Symfony\Component\Tui\Widget\Util\StringUtils;
use Symfony\Component\Tui\Widget\WidgetContext;
use Symfony\Component\TuiHtml\Content\NativeContentRegistry;
use Symfony\Component\TuiHtml\Event\FormSubmitEvent;
use Symfony\Component\TuiHtml\Html\Element\PathCompleter;
use Symfony\Component\TuiHtml\Internal\ControlStyles;
use Symfony\Component\TuiHtml\Internal\TerminalColor;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalColorPalette;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

/**
 * @experimental
 */
final class DocumentWidget extends AbstractWidget implements FocusableInterface
{
    use BracketedPasteTrait;
    use KeybindingsTrait;
    use ScheduledTickTrait;
    private const CURSORS = ['default', 'none', 'context-menu', 'help', 'pointer', 'progress', 'wait', 'cell', 'crosshair', 'text', 'vertical-text', 'alias', 'copy', 'move', 'no-drop', 'not-allowed', 'grab', 'grabbing', 'all-scroll', 'col-resize', 'row-resize', 'n-resize', 'e-resize', 's-resize', 'w-resize', 'ne-resize', 'nw-resize', 'se-resize', 'sw-resize', 'ew-resize', 'ns-resize', 'nesw-resize', 'nwse-resize', 'zoom-in', 'zoom-out'];
    private ?\Symfony\Component\TuiHtml\Internal\BackgroundImageCache $backgroundImages = null;

    private bool $focused = false;
    private Density $density = Density::Regular;
    private ?MediaContext $mediaContext = null;
    private ?\Closure $inputListener = null;
    private ?\Closure $unsubscribeInvalidation = null;
    private ?\Closure $unsubscribeCompletion = null;
    /** @var array<int, array{RenderSession, \Closure, ?RenderSession, ?\Dom\Element}> */
    private array $liveRegionSubscriptions = [];
    private ?array $viewport = null;
    private ?\Dom\Element $lastFocused = null;
    private array $lastEmbeddedFocus = [];
    private \Closure $clock;
    private ?float $lastAnimationTick = null;
    private ?string $generatedUserAgentStylesheet = null;
    private string $baseUserAgentStylesheet = '';
    private bool $terminalUserAgentStylesheet = false;
    private ?ControlStyles $controlStyles = null;
    private \WeakMap $embeddedControlStyles;
    private ?RenderingContext $renderingContext = null;
    private ?array $callerColors = null;
    private ?string $observedForeground = null;
    private ?MediaContext $renderingMedia = null;
    private array $callerMediaFeatures = [];
    /** @var \WeakReference<RenderingResult>|null */
    private ?\WeakReference $paintedResult = null;
    private ?DisplayList $paintedDisplayList = null;
    private ?MediaContext $paintedMedia = null;
    private ?bool $paintedBidi = null;
    private array $paintedLines = [];
    private int $paintedRows = 0;
    /** @var array{int, int}|null */
    private ?array $paintedViewport = null;
    private TerminalTextMeasurer $textMetrics;
    private ?TerminalLayoutMetrics $terminalLayoutMetrics = null;
    private readonly ?\Closure $nativeContentResolver;
    private ?\Closure $composedContentResolver = null;
    private array $nativeFocusSubscriptions = [];
    private bool $nativeAttached = false;

    public function __construct(private readonly RenderSession $session, private readonly TerminalTextMeasurer $metrics = new TerminalTextMeasurer(), private readonly ?NativeContentRegistry $nativeContent = null)
    {
        $this->nativeContentResolver = null === $nativeContent ? null : $nativeContent->resolve(...);
        $this->clock = static fn (): float => hrtime(true) / 1e9;
        $this->textMetrics = clone $this->metrics;
        $this->embeddedControlStyles = new \WeakMap();
        $context = $session->getContext();
        $stylesheet = $this->userAgentStylesheet($context->userAgentStylesheet, 'dark' === ($context->mediaFeatures['prefers-color-scheme'] ?? 'light') ? 'dark' : 'light');
        $contentResolver = $this->contentResolver($context->replacedContentResolver);
        if ($stylesheet !== $context->userAgentStylesheet || $contentResolver !== $context->replacedContentResolver) {
            $session->setContext(new RenderingContext($context->width, $context->height, $context->textMeasurer, $context->resourceLoader, $context->layoutMetrics, $context->defaultFont, $context->mediaFeatures, $stylesheet, $context->colors, $context->hyphenator, $contentResolver, $context->colorLookup, true, $context->stableMeasurements));
        }
    }

    /**
     * Lets the widget replace the terminal layout metrics of the current context when the terminal changes.
     *
     * @internal
     */
    public function adoptLayoutMetrics(): void
    {
        if (($layoutMetrics = $this->session->getContext()->layoutMetrics) instanceof TerminalLayoutMetrics) {
            $this->terminalLayoutMetrics = $layoutMetrics;
        }
    }

    public function setDensity(Density $density): static
    {
        if ($density !== $this->density) {
            $this->density = $density;
            $this->invalidate();
            $this->getContext()?->requestRender();
        }

        return $this;
    }

    public function setMediaContext(?MediaContext $mediaContext): static
    {
        if ($mediaContext != $this->mediaContext || (null !== $mediaContext && $mediaContext->density !== $this->density)) {
            $this->mediaContext = $mediaContext;
            if (null !== $mediaContext) {
                $this->density = $mediaContext->density;
            }
            $this->invalidate();
            $this->getContext()?->requestRender();
        }

        return $this;
    }

    public function isFocused(): bool
    {
        return $this->focused;
    }

    public function setFocused(bool $focused): static
    {
        if ($this->focused !== $focused) {
            $this->focused = $focused;
            if ($focused) {
                if ((null === $this->nativeContent || $this->nativeAttached) && null === $this->session->getFocusedElement()) {
                    $this->session->render();
                    $this->focusDocument(true);
                }
            } else {
                $this->lastFocused = $this->session->getFocusedElement();
                $this->rememberEmbeddedFocus();
                $this->session->focus(null);
            }
            $this->invalidate();
        }

        $this->synchronizeNativeFocus();

        return $this;
    }

    private function rememberEmbeddedFocus(): void
    {
        $this->lastEmbeddedFocus = [];
        $owner = $this->session;
        for ($depth = 0; $depth < 3; ++$depth) {
            $host = $owner->getFocusedElement();
            if (null === $host || 'iframe' !== $host->localName) {
                break;
            }
            $child = $owner->getEmbeddedSession($host);
            $target = $child?->getFocusedElement();
            if (null === $target) {
                break;
            }
            $this->lastEmbeddedFocus[] = [\WeakReference::create($owner), \WeakReference::create($host), \WeakReference::create($child), \WeakReference::create($target)];
            $owner = $child;
        }
    }

    private function restoreEmbeddedFocus(): void
    {
        $owner = $this->session;
        foreach ($this->lastEmbeddedFocus as [$savedOwner, $savedHost, $savedChild, $savedTarget]) {
            $host = $savedHost->get();
            $child = $savedChild->get();
            $target = $savedTarget->get();
            if ($savedOwner->get() !== $owner || !$host instanceof \Dom\Element || !$child instanceof RenderSession || !$target instanceof \Dom\Element || !$owner->containsElement($host) || $host->ownerDocument !== $owner->getDocument() || $host !== $owner->getFocusedElement() || $child !== $owner->getEmbeddedSession($host) || !$child->containsElement($target) || $target->ownerDocument !== $child->getDocument()) {
                break;
            }
            try {
                $child->focus($target, true);
            } catch (\InvalidArgumentException) {
                break;
            }
            if ($child->getFocusedElement() !== $target) {
                break;
            }
            $owner = $child;
        }
        $this->lastEmbeddedFocus = [];
        $active = $this->session->getFocusedSession();
        if ($active !== $this->session && null === $active->getFocusedElement()) {
            $active->focusNext();
        }
    }

    public function beforeRender(): void
    {
        $native = $this->getContext();
        $color = null === $native ? $this->getStyle()?->getColor() : $native->resolveStyle($this)->getColor();
        $foreground = $this->nativeForeground($color);
        if ($foreground !== $this->observedForeground) {
            $this->observedForeground = $foreground;
            $this->invalidate();
        }
    }

    public function render(RenderContext $context): array
    {
        $viewport = [$context->getColumns(), $context->getRows()];
        $bidi = Bidi::isAvailable();
        $media = $this->mediaContext ?? MediaContext::fromEnvironment();
        if (null === $this->mediaContext && null !== $native = $this->getContext()) {
            $media = $media->withReducedMotion($native->prefersReducedMotion());
        }
        $media = $media->withDensity($this->density)->withSize(...$viewport);
        if ($media->textSizing && !$this->supportsTextSizing()) {
            $media = $media->withTextSizing(false);
        }
        $cellWidth = $media->cellSize->width ?? $this->metrics->cellWidth;
        $cellHeight = $media->cellSize->height ?? $this->metrics->cellHeight;
        if ($cellWidth != $this->textMetrics->cellWidth || $cellHeight != $this->textMetrics->cellHeight) {
            $this->textMetrics = new TerminalTextMeasurer($cellWidth, $cellHeight, $media->textSizing, $context->getFontRegistry());
        }
        $this->textMetrics = $this->textMetrics->withTextSizing($media->textSizing)->prepareFontRegistry($context->getFontRegistry());
        if ($this->nativeContent?->prepare($this->textMetrics, $media)) {
            $this->session->invalidate();
        }
        $rendering = $this->session->getContext();
        $revealCaret = $bidi !== $this->paintedBidi || $viewport !== $this->viewport || $this->textMetrics !== $rendering->textMeasurer || $rendering !== $this->renderingContext || $media->density !== $this->renderingMedia?->density;
        if (null === $this->callerColors || ($rendering !== $this->renderingContext && !$this->isPreparedColorProfile($rendering->colors))) {
            $this->callerColors = $rendering->colors;
        }
        $colors = $this->callerColors;
        $foreground = $this->nativeForeground($context->getStyle()->getColor());
        $canvasText = null === $foreground || 'default' === $foreground ? ($colors['canvastext'] ?? $colors['default'] ?? TerminalColorPalette::get()['default']) : $foreground;
        $colors = array_replace($colors, ['canvastext' => $canvasText]);
        $colors += TerminalColorPalette::get();
        $colorChanged = !\is_string($canvasText) || !\is_string($rendering->colors['canvastext'] ?? null) || $canvasText !== $rendering->colors['canvastext'];
        if ($rendering !== $this->renderingContext && (null === $this->renderingContext || $rendering->mediaFeatures !== $this->renderingContext->mediaFeatures)) {
            $this->callerMediaFeatures = $rendering->mediaFeatures;
        }
        $userAgentStylesheet = $this->userAgentStylesheet($rendering->userAgentStylesheet, 'dark' === ($this->callerMediaFeatures['prefers-color-scheme'] ?? $media->colorScheme->value) ? 'dark' : 'light');
        if (($colorChanged || $bidi !== $this->paintedBidi || $viewport !== $this->viewport || $rendering !== $this->renderingContext || $this->textMetrics !== $rendering->textMeasurer || $media != $this->renderingMedia || $userAgentStylesheet !== $rendering->userAgentStylesheet) && $viewport[0] > 0 && $viewport[1] > 0) {
            $font = $rendering->defaultFont;
            $features = $this->callerMediaFeatures + [
                'type' => ['screen', 'tty'],
                'color-gamut' => $media->forcedColors ? false : 'srgb',
                'dynamic-range' => 'standard',
                'video-dynamic-range' => 'standard',
                'prefers-reduced-transparency' => 'no-preference',
                'prefers-reduced-data' => 'no-preference',
                'inverted-colors' => 'none',
                'update' => 'fast',
                'horizontal-viewport-segments' => 1,
                'vertical-viewport-segments' => 1,
                'device-posture' => 'continuous',
                'environment-blending' => ['value' => 'opaque'],
                'tui-density' => ['value' => $media->density->value],
                'prefers-color-scheme' => $media->colorScheme->value,
                'prefers-reduced-motion' => $media->reducedMotion ? 'reduce' : 'no-preference',
                'prefers-contrast' => $media->highContrast ? 'more' : 'no-preference',
                'forced-colors' => $media->forcedColors ? 'active' : 'none',
                'pointer' => $media->pointer ? 'fine' : 'none',
                'any-pointer' => $media->pointer ? 'fine' : 'none',
                'hover' => $media->pointer ? 'hover' : 'none',
                'any-hover' => $media->pointer ? 'hover' : 'none',
                'resolution' => $this->textMetrics->cellHeight / 16,
                'color' => $media->forcedColors ? 0 : ($media->colors >= MediaContext::TRUE_COLORS ? 8 : ($media->colors >= 256 ? 2 : 1)),
                'color-index' => $media->colors >= MediaContext::TRUE_COLORS ? 0 : $media->colors,
                'monochrome' => $media->forcedColors ? 1 : 0,
                'grid' => 1,
            ];
            $environment = $features['environment'] ?? [];
            if (\is_array($environment)) {
                $features['environment'] = $environment + array_fill_keys(['safe-area-inset-top', 'safe-area-inset-right', 'safe-area-inset-bottom', 'safe-area-inset-left', 'safe-area-max-inset-top', 'safe-area-max-inset-right', 'safe-area-max-inset-bottom', 'safe-area-max-inset-left', 'keyboard-inset-top', 'keyboard-inset-right', 'keyboard-inset-bottom', 'keyboard-inset-left', 'keyboard-inset-width', 'keyboard-inset-height'], '0px');
            }
            $layoutMetrics = $rendering->layoutMetrics;
            if (null === $layoutMetrics || $layoutMetrics === $this->terminalLayoutMetrics) {
                $layoutMetrics = $this->terminalLayoutMetrics = new TerminalLayoutMetrics($this->textMetrics, $this->terminalUserAgentStylesheet);
            }
            $rendering = new RenderingContext($rendering->width, $rendering->height, $this->textMetrics, $rendering->resourceLoader, $layoutMetrics, $font, $features, $userAgentStylesheet, $colors, $rendering->hyphenator, $this->contentResolver($rendering->replacedContentResolver), $rendering->colorLookup, true, $layoutMetrics instanceof TerminalLayoutMetrics || $rendering->stableMeasurements);
            $this->session->setContext($rendering->withViewport($viewport[0] * $this->textMetrics->cellWidth, $viewport[1] * $this->textMetrics->cellHeight, $this->textMetrics));
            $this->viewport = $viewport;
            $this->renderingContext = $this->session->getContext();
            $this->renderingMedia = $media;
        }

        $nativeOwners = new \SplObjectStorage();
        $activeSessions = [];
        $result = $this->synchronizeDocumentPolicies($this->session, $this->density, $nativeOwners, $activeSessions);
        if ($revealCaret) {
            $focused = $this->session->getFocusedSession();
            if (null !== $element = $focused->getFocusedElement()) {
                $focused->scrollIntoView($element, true);
                $result = $this->session->render();
            }
        }
        foreach ($this->liveRegionSubscriptions as $id => [, $unsubscribe]) {
            if (!isset($activeSessions[$id])) {
                $unsubscribe();
                unset($this->liveRegionSubscriptions[$id]);
            }
        }
        $this->nativeContent?->retainAutomaticOwners($nativeOwners);
        $this->synchronizeNativeFocus();
        $this->updateAnimationTick();

        $displayList = $result->getDisplayList();
        if ($displayList !== $this->paintedDisplayList || $media != $this->paintedMedia || $bidi !== $this->paintedBidi) {
            $renderer = new DisplayListRenderer($this->textMetrics, $media, $this->backgroundImages ??= new \Symfony\Component\TuiHtml\Internal\BackgroundImageCache());
            $lines = null;
            if (null !== $this->paintedDisplayList && $viewport === $this->paintedViewport && $media == $this->paintedMedia && $bidi === $this->paintedBidi) {
                $lines = $renderer->renderChanged($this->paintedDisplayList, $this->paintedLines, $this->paintedRows, $displayList, ...$viewport);
            }
            $this->paintedLines = $lines ?? $renderer->render($displayList, ...$viewport);
            $this->paintedRows = $renderer->getPaintedRows();
            $this->paintedDisplayList = $displayList;
            $this->paintedViewport = $viewport;
            $this->paintedMedia = $media;
            $this->paintedBidi = $bidi;
        }

        $lines = $this->linkCursor($result, $this->paintedLines, $viewport);
        if (!$context->shouldFillRows()) {
            $rows = max($this->paintedRows, (int) ceil($result->getLayout()->bounds->height / $this->textMetrics->cellHeight));
            $lines = \array_slice($lines, 0, min($viewport[1], $rows));
        }

        $this->paintedResult = \WeakReference::create($result);

        return $lines;
    }

    /** @internal Terminal pointer keyword from the last painted result, without computing a frame. */
    public function getCursorAt(int $row, int $column): ?string
    {
        if (null === $result = $this->paintedResult?->get()) {
            return null;
        }
        if ($row < 0 || $column < 0) {
            return 'default';
        }
        [, , $element, $hit] = $this->pointerCoordinates($row, $column, $result);
        if (null === $element) {
            return 'default';
        }
        $cursor = strtolower(trim((string) preg_replace('/^.*,/s', '', $result->getComputedStyle($element)['cursor'] ?? 'auto')));
        if ('auto' === $cursor) {
            return ($hit['text-control'] ?? false) ? 'text' : 'default';
        }

        return \in_array($cursor, self::CURSORS, true) ? $cursor : 'default';
    }

    /** @internal Source node in the last painted document viewport, without computing a frame. */
    public function getElementAt(int $row, int $column): ?\Dom\Element
    {
        if (null === ($result = $this->paintedResult?->get()) || null === $this->viewport || $row < 0 || $column < 0 || $row >= $this->viewport[1] || $column >= $this->viewport[0]) {
            return null;
        }

        return $this->pointerCoordinates($row, $column, $result)[2];
    }

    public function handleInput(string $data): void
    {
        if (null !== $this->onInput && ($this->onInput)($data)) {
            return;
        }
        $owner = $this->session->getFocusedSession();
        $input = $owner->getFocusedElement();
        $this->synchronizeNativeFocus();
        $native = null === $input ? null : $this->nativeContent?->getWidget($input);
        if ($native instanceof FocusableInterface && $owner->containsElement($input)) {
            $key = $this->keyboardEvent($data);
            if (null !== $key) {
                $event = new DocumentEvent('up' === $key->phase ? 'keyup' : 'keydown', $input, ['key' => $key]);
                $owner->dispatch($event);
                if ($event->isDefaultPrevented()) {
                    return;
                }
            }
            if ($owner->containsElement($input) && $owner->getFocusedElement() === $input && $this->nativeContent->getWidget($input) === $native) {
                $native->handleInput($data);
                $this->synchronizeNativeFocus();
            }
            $this->invalidate();
            $this->getContext()?->requestRender();

            return;
        }
        $value = null !== $input && 'input' === $input->localName ? $owner->getValue($input) : null;
        if (null !== $paste = $this->processBracketedPaste($data)) {
            $paste = StringUtils::decodeCtrlLetterKeys($paste);
            $paste = StringUtils::stripControlBytes(AnsiUtils::stripAnsiCodes(StringUtils::sanitizeUtf8($paste)));
            $this->dispatchSubmission($this->session->key(new KeyboardEvent('Unidentified', $paste)));
        }
        if ('' !== $data && null !== $key = $this->keyboardEvent($data)) {
            $this->dispatchSubmission($this->session->key($key));
        }
        if ((null === $this->unsubscribeCompletion || $owner !== $this->session) && null !== $value && $owner === $this->session->getFocusedSession() && $input === $owner->getFocusedElement() && $value !== $owner->getValue($input)) {
            $this->updatePathSuggestions($input);
        }
        $this->invalidate();
        $this->getContext()?->requestRender();
    }

    public function handlePointer(int $row, int $column, bool $activate = false): ?\Dom\Element
    {
        [, , $element] = $this->pointerCoordinates($row, $column);
        if ($activate) {
            $this->handlePointerGesture('down', $row, $column);
            $this->handlePointerGesture('up', $row, $column);
        } else {
            $this->handlePointerGesture('move', $row, $column);
        }

        return $element;
    }

    /** Scrolls the document at widget-local cells; the application captures physical wheel input. */
    public function scrollAt(int $row, int $column, int $rows, int $columns = 0): bool
    {
        $x = $column * $this->textMetrics->cellWidth;
        $y = $row * $this->textMetrics->cellHeight;
        if (0 === $rows && 0 === $columns || $x < 0 || $y < 0 || $x >= $this->session->getContext()->width || $y >= $this->session->getContext()->height) {
            return false;
        }
        $changed = $this->session->handleWheel(new WheelEvent($x, $y, $columns * $this->textMetrics->cellWidth, $rows * $this->textMetrics->cellHeight));
        $this->invalidate();
        $this->getContext()?->requestRender();

        return $changed;
    }

    public function handlePointerGesture(string $type, int $row, int $column, int $button = 0, bool $shift = false): void
    {
        [$x, $y] = $this->pointerCoordinates($row, $column);
        $pointer = new PointerEvent($type, $x, $y, $button, $shift);
        if ('down' === $type) {
            $control = $this->session->render()->getScrollControlAt($pointer->x, $pointer->y);
            if (null === $control || !$this->session->containsElement($control['element'])) {
                $this->getContext()?->getFocusManager()->setFocus($this);
            }
        }
        $this->dispatchSubmission($this->session->handlePointer($pointer));
        $this->invalidate();
        $this->getContext()?->requestRender();
    }

    private function updatePathSuggestions(?\Dom\Element $input): void
    {
        $owner = $this->session->getFocusedSession();
        if (null === $input || $input->ownerDocument !== $owner->getDocument() || !$owner->containsElement($input) || 'input' !== $input->localName || 'file' !== strtolower($input->getAttribute('type') ?? 'text')) {
            return;
        }
        $completer = new PathCompleter($input->getAttribute('accept'), $input->hasAttribute('multiple'));
        $suggestions = array_values(array_filter($completer->complete($owner->getValue($input)), static fn (string $suggestion): bool => 1 === preg_match('//u', $suggestion)));
        try {
            $owner->setSuggestions($input, $suggestions);
        } catch (\LengthException) {
            // A small document budget may not accommodate the directory's suggestions.
            $owner->setSuggestions($input, []);
        }
    }

    private function synchronizeNativeFocus(): void
    {
        if (null === $this->nativeContent) {
            return;
        }
        $owner = $this->session->getFocusedSession();
        $element = $owner->getFocusedElement();
        if ($this->nativeContent->synchronizeFocus($this->focused && null !== $element && $owner->containsElement($element) ? $element : null)) {
            $this->session->invalidate();
        }
    }

    protected function onAttach(WidgetContext $context): void
    {
        $this->nativeContent?->attach($this, $context);
        if ($this->nativeContent?->prepare()) {
            $this->session->invalidate();
        }
        $this->nativeAttached = true;
        if ($this->focused && null !== $this->nativeContent && null === $this->session->getFocusedElement()) {
            $this->session->render();
            $this->focusDocument(false);
            $this->synchronizeNativeFocus();
        }
        foreach (['focus', 'blur'] as $type) {
            $this->nativeFocusSubscriptions[] = $this->session->on($type, function (): void {
                $this->synchronizeDocumentFocus();
                $this->synchronizeNativeFocus();
            });
        }
        $this->synchronizeDocumentFocus();
        $this->synchronizeNativeFocus();
        $this->subscribeLiveRegions($this->session);
        $this->unsubscribeCompletion = $this->session->on('input', function (DocumentEvent $event): void {
            $this->updatePathSuggestions($event->target);
        });
        $this->unsubscribeInvalidation = $this->session->onInvalidation(function (): void {
            $this->invalidate();
            $this->getContext()?->requestRender();
        });
        $this->inputListener = function (InputEvent $event): void {
            if (!$this->focused) {
                $activeWidget = $this->getContext()?->getFocusManager()->getFocus();
                if ($activeWidget instanceof self && $activeWidget !== $this) {
                    return;
                }
            }
            if (!$this->focused && !$this->isBufferingPaste() && null !== ($key = $this->keyboardEvent($event->getData())) && 'up' !== $key->phase) {
                if ($key->alt && !$key->control && !$key->meta && \in_array($this, $this->getContext()?->getFocusManager()->getCycle() ?? [], true) && $this->session->focusAccessKey($key->key)) {
                    $event->stopPropagation();

                    return;
                }
                if (null === $activeWidget && !$key->shift && !$key->control && !$key->alt && !$key->meta && 'Escape' === $key->key && \in_array($this, $this->getContext()?->getFocusManager()->getCycle() ?? [], true)) {
                    if (null !== $this->onInput && ($this->onInput)($event->getData())) {
                        $event->stopPropagation();

                        return;
                    }
                    $submission = $this->session->key($key);
                    if (false !== $submission) {
                        $this->dispatchSubmission($submission);
                        $event->stopPropagation();

                        return;
                    }
                }
                if (null === $activeWidget && !$key->shift && !$key->control && !$key->alt && !$key->meta && \in_array($key->key, ['PageUp', 'PageDown', 'ArrowLeft', 'ArrowRight'], true) && $this->scrollWithoutFocus($key)) {
                    $event->stopPropagation();

                    return;
                }
            }
            if (!$this->focused || $this->isBufferingPaste()) {
                return;
            }
            $key = $this->keyboardEvent($event->getData());
            $tab = null !== $key && 'up' !== $key->phase && 'Tab' === $key->key && !$key->control && !$key->alt && !$key->meta;
            $focusBindings = $this->getContext()?->getFocusManager()->getKeybindings();
            $nextFocus = $focusBindings?->matches($event->getData(), 'focus_next') ?? false;
            $previousFocus = $focusBindings?->matches($event->getData(), 'focus_previous') ?? false;
            if (!$tab && !$nextFocus && !$previousFocus) {
                return;
            }
            if (null !== $this->onInput && ($this->onInput)($event->getData())) {
                $event->stopPropagation();

                return;
            }
            $backward = $tab ? $key->shift : !$nextFocus && $previousFocus;
            $moved = $tab ? $this->session->tab($backward, false) : $this->session->focusNext($backward, false);
            if (!$moved) {
                $manager = $this->getContext()?->getFocusManager();
                $next = $backward ? $manager?->focusPrevious() : $manager?->focusNext();
                if ($next === $this && $manager?->getFocus() === $this) {
                    $this->session->focusNext($backward);
                }
            }
            $event->stopPropagation();
            $this->invalidate();
            $this->getContext()?->requestRender();
        };
        $context->getEventDispatcher()->addListener(InputEvent::class, $this->inputListener);
        $this->updateAnimationTick();
    }

    protected function onDetach(): void
    {
        $this->paintedResult = null;
        $this->nativeAttached = false;
        foreach ($this->nativeFocusSubscriptions as $unsubscribe) {
            $unsubscribe();
        }
        $this->nativeFocusSubscriptions = [];
        foreach ($this->liveRegionSubscriptions as [, $unsubscribe]) {
            $unsubscribe();
        }
        $this->liveRegionSubscriptions = [];
        ($this->unsubscribeCompletion ?? static function () {})();
        $this->unsubscribeCompletion = null;
        ($this->unsubscribeInvalidation ?? static function () {})();
        $this->unsubscribeInvalidation = null;
        $this->clearScheduledTick();
        $this->lastAnimationTick = null;
        if (null !== $this->inputListener) {
            $this->getContext()?->getEventDispatcher()->removeListener(InputEvent::class, $this->inputListener);
            $this->inputListener = null;
        }
        $this->setFocused(false);
        $this->nativeContent?->detach();
    }

    protected function resolveScheduledTickContext(): ?WidgetContext
    {
        return $this->getContext();
    }

    protected function onScheduledTick(): void
    {
        if (null === $context = $this->getContext()) {
            $this->clearScheduledTick();
            $this->lastAnimationTick = null;

            return;
        }
        if ($context->prefersReducedMotion() || ($this->mediaContext->reducedMotion ?? false)) {
            $this->clearScheduledTick();
            $this->lastAnimationTick = null;

            return;
        }
        $now = ($this->clock)();
        $elapsed = max(0.0, $now - ($this->lastAnimationTick ?? $now));
        $this->lastAnimationTick = $now;
        if ($elapsed > 0) {
            $this->session->advance($elapsed);
            $this->invalidate();
            $context->requestRender();
        }
        if (!$this->session->isAnimating()) {
            $this->clearScheduledTick();
            $this->lastAnimationTick = null;
        }
    }

    private function supportsTextSizing(): bool
    {
        $renderer = $this->getContext()?->getRenderer();
        if (null === $renderer) {
            return true;
        }
        $visited = [];
        while (!isset($visited[spl_object_id($renderer)])) {
            if ($renderer instanceof TerminalRenderer) {
                return true;
            }
            if (!$renderer instanceof RendererDecoratorInterface) {
                break;
            }
            $visited[spl_object_id($renderer)] = true;
            $renderer = $renderer->getDecoratedRenderer();
        }

        return false;
    }

    /** @param array<int, true> $activeSessions */
    private function synchronizeDocumentPolicies(RenderSession $session, Density $inheritedDensity, \SplObjectStorage $nativeOwners, array &$activeSessions): RenderingResult
    {
        $activeSessions[spl_object_id($session)] = true;
        $this->subscribeLiveRegions($session);
        $this->subscribePreparedLiveRegions($session);
        $controls = $session === $this->session ? $this->controlStyles ??= new ControlStyles() : $this->embeddedControlStyles[$session] ??= new ControlStyles();
        $elements = iterator_to_array($session->getComposedElements(), false);
        $controls->synchronize($session, $this->terminalUserAgentStylesheet, $elements);
        $densities = new \SplObjectStorage();
        foreach ($elements as [$element, $parent]) {
            if (!$session->containsElement($element)) {
                continue;
            }
            $nativeOwners[$element] = true;
            $inherited = null === $parent ? $inheritedDensity : ($densities[$parent] ?? $inheritedDensity);
            $density = Density::tryFrom($element->getAttribute('data-density') ?? '') ?? $inherited;
            $densities[$element] = $density;
            $session->setState($element, 'condensed', Density::Condensed === $density);
            if ($session->containsElement($element)) {
                $session->setState($element, 'regular', Density::Regular === $density);
            }
        }
        $result = $session->render();
        $children = $frames = [];
        foreach ($elements as [$frame]) {
            if ('iframe' !== $frame->localName || !$session->containsElement($frame)) {
                continue;
            }
            $child = $session->getEmbeddedSession($frame);
            $frames[] = [$frame, $child];
            if (null !== $child) {
                $activeSessions[spl_object_id($child)] = true;
                $this->subscribeLiveRegions($child, $session, $frame);
                $children[] = [$child, $densities[$frame] ?? $inheritedDensity, $child->render()];
            }
        }
        $controls->synchronizeFrames($session, $frames, $this->terminalUserAgentStylesheet);
        $changed = false;
        foreach ($children as [$child, $density, $before]) {
            if ($before !== $this->synchronizeDocumentPolicies($child, $density, $nativeOwners, $activeSessions)) {
                $changed = true;
            }
        }

        return $changed || $frames ? $session->render() : $result;
    }

    private function userAgentStylesheet(?string $provided, string $scheme): string
    {
        if (null === $provided || $provided !== $this->generatedUserAgentStylesheet) {
            $this->terminalUserAgentStylesheet = null === $provided || '' === $provided;
            $this->baseUserAgentStylesheet = $provided ?: self::terminalStylesheet();
        }

        return $this->generatedUserAgentStylesheet = $this->terminalUserAgentStylesheet ? 'html { color-scheme: '.$scheme." }\n".$this->baseUserAgentStylesheet : $this->baseUserAgentStylesheet;
    }

    private static function terminalStylesheet(): string
    {
        static $stylesheet;
        if (null === $stylesheet) {
            $directory = \dirname(__DIR__).'/Html/Resources/';
            $stylesheet = "* { box-sizing: border-box }\n";
            foreach (['ua.css', 'default.css'] as $file) {
                $stylesheet .= (file_get_contents($directory.$file) ?: throw new LogicException('The terminal user agent stylesheet cannot be read.'))."\n";
            }
        }

        return $stylesheet;
    }

    private function updateAnimationTick(): void
    {
        if (null !== ($context = $this->getContext()) && !$context->prefersReducedMotion() && !($this->mediaContext->reducedMotion ?? false) && $this->session->isAnimating()) {
            $this->lastAnimationTick ??= ($this->clock)();
            $this->startScheduledTick(1 / 30);
        } else {
            $this->clearScheduledTick();
            $this->lastAnimationTick = null;
        }
    }

    private function dispatchSubmission(FormSubmission|false|null $submission): void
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
        $this->dispatch(new FormSubmitEvent($this, $values, $submission->submitter, $submission->action, $submission->method));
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
        $key = match ($name) {
            'left' => 'ArrowLeft',
            'right' => 'ArrowRight',
            'up' => 'ArrowUp',
            'down' => 'ArrowDown',
            'home' => 'Home',
            'end' => 'End',
            'backspace' => 'Backspace',
            'delete' => 'Delete',
            'enter' => 'Enter',
            'space' => 'Space',
            'tab' => 'Tab',
            'escape' => 'Escape',
            'page_up' => 'PageUp',
            'page_down' => 'PageDown',
            default => '' === $name ? 'Unidentified' : $name,
        };
        $control = \in_array('ctrl', $modifiers, true);
        $alt = \in_array('alt', $modifiers, true);
        $meta = (bool) array_intersect($modifiers, ['meta', 'super', 'hyper']);
        $text = $parser->decodePrintable($data);
        if (null === $text && !str_contains($data, "\x1b") && !$control && !$alt && !$meta) {
            $text = StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($data));
            $text = '' === $text ? null : $text;
        }

        return new KeyboardEvent($key, $text, \in_array('shift', $modifiers, true), $control, $alt, $meta, $parser->isKittyProtocolActive() ? ($release ? 'up' : 'down') : 'press');
    }

    private function contentResolver(?\Closure $provided): ?\Closure
    {
        if (null === $this->nativeContentResolver || (null !== $this->composedContentResolver && $provided === $this->composedContentResolver)) {
            return $provided;
        }
        $native = $this->nativeContentResolver;

        return $this->composedContentResolver = null === $provided ? $native : static fn (\Dom\Element $element, array $style) => $native($element, $style) ?? $provided($element, $style);
    }

    private function linkCursor(RenderingResult $result, array $lines, array $viewport): array
    {
        $focused = $this->session->getFocusedElement();
        if ($this->focused && $focused instanceof \Dom\Element && 'area' === $focused->localName && $focused->hasAttribute('href') && !str_contains(implode('', $lines), AnsiUtils::CURSOR_MARKER_PREFIX)) {
            return $this->imageMapCursor($result, $lines, $focused);
        }
        if (!$this->focused || !$focused instanceof \Dom\Element || 'a' !== strtolower($focused->localName) || !$focused->hasAttribute('href') || str_contains(implode('', $lines), AnsiUtils::CURSOR_MARKER_PREFIX)) {
            return $lines;
        }
        $eligible = new \SplObjectStorage();
        $stack = [[$result->getLayout(), false, true]];
        while ($stack) {
            [$fragment, $inside, $visible] = array_pop($stack);
            $inside = $inside || $fragment->node === $focused;
            $visible = $visible && (float) ($fragment->style['opacity'] ?? 1) > 0;
            if ($visible && isset($fragment->style['filter'])) {
                [$filter] = Filter::split($fragment->style['filter']);
                $filter = null !== $filter ? Filter::parse($filter) : null;
                if (null !== $filter && array_any($filter->functions, static fn (array $function): bool => 'opacity' === $function[0] && $function[1] <= 0)) {
                    $visible = false;
                }
            }
            $color = $fragment->style['color'] ?? 'black';
            $fill = $fragment->style['-webkit-text-fill-color'] ?? $color;
            if ('currentcolor' === strtolower($fill)) {
                $fill = $color;
            }
            if ($inside && $visible && !PaintOrder::isHidden($fragment) && null !== $fragment->text && '' !== trim($fragment->text) && TerminalColor::color($fill, $this->renderingMedia ?? new MediaContext()) instanceof Color) {
                $eligible[$fragment] = true;
            }
            foreach ($fragment->children as $child) {
                $stack[] = [$child, $inside, $visible];
            }
        }
        foreach (PaintOrder::build($result->getLayout()) as $step) {
            $fragment = $step['fragment'];
            if ('content' !== $step['type'] || !isset($eligible[$fragment])) {
                continue;
            }
            $matrix = $step['matrix'];
            // The terminal backend paints translations; other transforms have no matching cell geometry.
            if (abs($matrix[0] - 1) > 1e-9 || abs($matrix[1]) > 1e-9 || abs($matrix[2]) > 1e-9 || abs($matrix[3] - 1) > 1e-9) {
                continue;
            }
            $bounds = $fragment->bounds;
            $left = max(0, (int) floor(($bounds->x + $matrix[4]) / $this->textMetrics->cellWidth));
            $top = max(0, (int) floor(($bounds->y + $matrix[5]) / $this->textMetrics->cellHeight));
            $right = min($viewport[0], (int) ceil(($bounds->x + $bounds->width + $matrix[4]) / $this->textMetrics->cellWidth));
            $bottom = min($viewport[1], (int) ceil(($bounds->y + $bounds->height + $matrix[5]) / $this->textMetrics->cellHeight));
            for ($row = $top; $row < $bottom; ++$row) {
                for ($column = $left; $column < $right; ++$column) {
                    $x = min($bounds->x + $bounds->width + $matrix[4] - 1e-9, max($bounds->x + $matrix[4], ($column + .5) * $this->textMetrics->cellWidth));
                    $y = min($bounds->y + $bounds->height + $matrix[5] - 1e-9, max($bounds->y + $matrix[5], ($row + .5) * $this->textMetrics->cellHeight));
                    if (null === PaintOrder::point($step, $x, $y)) {
                        continue;
                    }
                    [$before, $after] = AnsiUtils::splitAround($lines[$row] ?? '', $column, 0);
                    $cell = AnsiUtils::sliceByColumn($after, 0, 1);
                    if ('' === trim(AnsiUtils::stripAnsiCodes($cell))) {
                        continue;
                    }
                    $lines[$row] = $before.AnsiUtils::cursorMarker().$after;

                    return $lines;
                }
            }
        }

        return $lines;
    }

    private function synchronizeDocumentFocus(): void
    {
        if (null !== $context = $this->getContext()) {
            if (null !== $this->session->getFocusedElement() && $context->getFocusManager()->getFocus() !== $this) {
                $context->getFocusManager()->setFocus($this);
            }
        }
    }

    private function subscribePreparedLiveRegions(RenderSession $session): void
    {
        foreach ($session->getEmbeddedSessions() as [$frame, $child]) {
            $this->subscribeLiveRegions($child, $session, $frame);
            $this->subscribePreparedLiveRegions($child);
        }
    }

    private function subscribeLiveRegions(RenderSession $session, ?RenderSession $parent = null, ?\Dom\Element $frame = null): void
    {
        $id = spl_object_id($session);
        if (!$this->nativeAttached || isset($this->liveRegionSubscriptions[$id])) {
            return;
        }
        $unsubscribe = $session->on('liveregionchange', function (DocumentEvent $event) use ($id): void {
            if (!$this->liveSessionCurrent($id)) {
                return;
            }
            $previous = $event->data['previousText'] ?? null;
            $text = $event->data['text'] ?? null;
            $politeness = $event->data['politeness'] ?? null;
            if (!\is_string($previous) || !\is_string($text) || !\in_array($politeness, ['polite', 'assertive'], true)) {
                return;
            }
            $this->dispatch(new \Symfony\Component\TuiHtml\Event\LiveRegionChangedEvent($this, StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($previous)), StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($text)), $politeness, $event->target));
        });
        $this->liveRegionSubscriptions[$id] = [$session, $unsubscribe, $parent, $frame];
    }

    private function liveSessionCurrent(int $id): bool
    {
        if (!$this->nativeAttached) {
            return false;
        }
        $chain = [];
        while (isset($this->liveRegionSubscriptions[$id])) {
            [$session, , $parent, $frame] = $this->liveRegionSubscriptions[$id];
            if (null === $parent) {
                if ($session !== $this->session) {
                    return false;
                }
                foreach (array_reverse($chain) as [$child, $owner, $host]) {
                    if (!$owner->containsElement($host) || $owner->getEmbeddedSession($host) !== $child) {
                        return false;
                    }
                }

                return true;
            }
            $chain[] = [$session, $parent, $frame];
            $id = spl_object_id($parent);
        }

        return false;
    }

    private function focusDocument(bool $restoreRemembered): void
    {
        if (!$this->focused || null !== $this->session->getFocusedElement()) {
            return;
        }
        if (!$restoreRemembered) {
            $this->session->focusNext();

            return;
        }
        try {
            if (null !== $this->lastFocused && $this->session->containsElement($this->lastFocused)) {
                $this->session->focus($this->lastFocused, true);
                $this->restoreEmbeddedFocus();
            } else {
                $this->session->focusNext();
            }
        } catch (\InvalidArgumentException) {
            $this->session->focusNext();
        }
    }

    private function nativeForeground(?Color $color): ?string
    {
        if (null !== $color) {
            return $color->toForegroundCode() === Color::named('default')->toForegroundCode() ? 'default' : $color->toHex();
        }
        $native = $this->getContext();
        for ($parent = $this->getParent(); null !== $parent; $parent = $parent->getParent()) {
            $color = null === $native ? $parent->getStyle()?->getColor() : $native->resolveStyle($parent)->getColor();
            if (null !== $color) {
                return $color->toHex();
            }
        }

        return null;
    }

    private function isPreparedColorProfile(array $colors): bool
    {
        if (null === $this->renderingContext) {
            return false;
        }
        foreach ([$colors, $this->renderingContext->colors] as $profile) {
            foreach ($profile as $color) {
                if (!\is_string($color)) {
                    return false;
                }
            }
        }

        return $colors === $this->renderingContext->colors;
    }

    private function pointerCoordinates(int $row, int $column, ?RenderingResult $result = null): array
    {
        $x = $column * $this->textMetrics->cellWidth;
        $y = $row * $this->textMetrics->cellHeight;
        $result ??= $this->session->render();
        $hit = $result->getHitWitness($x, $y);
        $element = $hit['element'] ?? null;
        if (null !== $element && ('area' === $element->localName || 'img' === $element->localName && $element->hasAttribute('usemap'))) {
            $x += $this->textMetrics->cellWidth / 2;
            $y += $this->textMetrics->cellHeight / 2;
            $hit = $result->getHitWitness($x, $y);
            $element = $hit['element'] ?? null;
        }

        return [$x, $y, $element, $hit];
    }

    private function imageMapCursor(RenderingResult $result, array $lines, \Dom\Element $focused): array
    {
        $href = \Symfony\Component\HtmlRenderer\Resource\UrlResolver::resolve($focused->getAttribute('href'), \Symfony\Component\HtmlRenderer\Resource\UrlResolver::baseOf($focused));
        $cursor = false;
        foreach ($lines as $row => $line) {
            $currentHref = null;
            $marked = '';
            foreach (AnsiUtils::walkCells($line) as $cell) {
                if (preg_match('/^\x1b\]8;[^;]*;([^\x07]*)\x07$/', $cell['text'], $match)) {
                    $currentHref = $match[1];
                }
                if ($cell['width'] > 0 && $href === $currentHref && $focused === $result->hitTest(($cell['col'] + 0.5) * $this->textMetrics->cellWidth, ($row + 0.5) * $this->textMetrics->cellHeight)) {
                    if (!$cursor) {
                        $marked .= AnsiUtils::cursorMarker();
                        $cursor = true;
                    }
                    $marked .= "\x1b[7m".$cell['text']."\x1b[27m";
                } else {
                    $marked .= $cell['text'];
                }
            }
            $lines[$row] = $marked;
        }

        return $lines;
    }

    private function scrollWithoutFocus(KeyboardEvent $key): bool
    {
        $context = $this->getContext();
        if (null === $context) {
            return false;
        }
        $manager = $context->getFocusManager();
        if (!\in_array($this, $manager->getCycle(), true) || null !== $this->session->getFocusedElement()) {
            return false;
        }
        if ($this->getContext() !== $context || null !== $manager->getFocus()) {
            return false;
        }

        return false !== $this->session->key($key);
    }
}
