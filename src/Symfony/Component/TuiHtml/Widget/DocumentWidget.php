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
use Symfony\Component\HtmlRenderer\FormSubmission;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\HtmlRenderer\RenderSession;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Ansi\Bidi;
use Symfony\Component\Tui\Event\InputEvent;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\BracketedPasteTrait;
use Symfony\Component\Tui\Widget\FocusableInterface;
use Symfony\Component\Tui\Widget\KeybindingsTrait;
use Symfony\Component\Tui\Widget\ScheduledTickTrait;
use Symfony\Component\Tui\Widget\Util\StringUtils;
use Symfony\Component\Tui\Widget\VisualOrderInterface;
use Symfony\Component\Tui\Widget\WidgetContext;
use Symfony\Component\TuiHtml\Content\NativeContentRegistry;
use Symfony\Component\TuiHtml\Event\FormSubmitEvent;
use Symfony\Component\TuiHtml\Event\LiveRegionChangedEvent;
use Symfony\Component\TuiHtml\Exception\LogicException;
use Symfony\Component\TuiHtml\Html\Element\PathCompleter;
use Symfony\Component\TuiHtml\Internal\BackgroundImageCache;
use Symfony\Component\TuiHtml\Internal\DocumentPolicy;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\ScreenWriter;
use Symfony\Component\TuiHtml\Render\TerminalColorPalette;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

/**
 * @experimental
 */
final class DocumentWidget extends AbstractWidget implements FocusableInterface, VisualOrderInterface
{
    use BracketedPasteTrait;
    use KeybindingsTrait;
    use ScheduledTickTrait;
    private const CURSORS = [
        'default',
        'none',
        'context-menu',
        'help',
        'pointer',
        'progress',
        'wait',
        'cell',
        'crosshair',
        'text',
        'vertical-text',
        'alias',
        'copy',
        'move',
        'no-drop',
        'not-allowed',
        'grab',
        'grabbing',
        'all-scroll',
        'col-resize',
        'row-resize',
        'n-resize',
        'e-resize',
        's-resize',
        'w-resize',
        'ne-resize',
        'nw-resize',
        'se-resize',
        'sw-resize',
        'ew-resize',
        'ns-resize',
        'nesw-resize',
        'nwse-resize',
        'zoom-in',
        'zoom-out',
    ];
    private ?BackgroundImageCache $backgroundImages = null;

    private bool $focused = false;
    private bool $disabled = false;
    /** Whether a press inside the painted cells awaits its release, which may come from outside them */
    private bool $pressedInside = false;
    private ?MediaContext $mediaContext = null;
    private ?\Closure $inputListener = null;
    private ?\Closure $unsubscribeInvalidation = null;
    private ?\Closure $unsubscribeCompletion = null;
    /** @var array<int, array{RenderSession, \Closure, ?RenderSession, ?\Dom\Element}> */
    private array $liveRegionSubscriptions = [];
    private ?array $viewport = null;
    private readonly DocumentFocus $documentFocus;
    private \Closure $clock;
    private ?float $lastAnimationTick = null;
    private ?string $generatedUserAgentStylesheet = null;
    private string $baseUserAgentStylesheet = '';
    private bool $terminalUserAgentStylesheet = false;
    /** @var \WeakMap<RenderSession, DocumentPolicy> */
    private \WeakMap $documentPolicies;
    private ?RenderingContext $renderingContext = null;
    private ?array $callerColors = null;
    private ?string $observedForeground = null;
    private ?MediaContext $renderingMedia = null;
    private array $callerMediaFeatures = [];
    /** @var \WeakReference<RenderingResult>|null */
    private ?\WeakReference $paintedResult = null;
    /** The render revision of the widget when its lines were last rendered */
    private ?int $renderingRevision = null;
    /** @var array{int, list<string>}|null The render revision and the lines of the last frame drawn, chrome included */
    private ?array $drawnLines = null;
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
        $this->documentFocus = new DocumentFocus($session, $nativeContent);
        $this->clock = static fn (): float => hrtime(true) / 1e9;
        $this->textMetrics = clone $this->metrics;
        $this->documentPolicies = new \WeakMap();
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

    public function setMediaContext(?MediaContext $mediaContext): static
    {
        if ($mediaContext != $this->mediaContext) {
            $this->mediaContext = $mediaContext;
            $this->invalidate();
            $this->getContext()?->requestRender();
        }

        return $this;
    }

    public function isFocused(): bool
    {
        return $this->focused && !$this->disabled;
    }

    public function isDisabled(): bool
    {
        return $this->disabled;
    }

    public function setDisabled(bool $disabled = true): static
    {
        if ($this->disabled !== $disabled) {
            $this->disabled = $disabled;
            $this->invalidate();
            $this->getContext()?->requestRender();
        }

        return $this;
    }

    public function setFocused(bool $focused): static
    {
        if ($this->focused !== $focused) {
            $this->focused = $focused;
            if ($focused) {
                if ((null === $this->nativeContent || $this->nativeAttached) && null === $this->session->getFocusedElement()) {
                    $this->session->render();
                    $this->documentFocus->focusDocument($this->focused, true);
                }
            } else {
                $this->documentFocus->remember();
                $this->session->focus(null);
            }
            $this->invalidate();
        }

        $this->documentFocus->synchronizeNative($this->focused);

        return $this;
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
        $this->renderingRevision = $this->getRenderRevision();
        $viewport = [$context->getColumns(), $context->getRows()];
        $bidi = Bidi::isEnabled();
        $media = $this->mediaContext ?? MediaContext::fromEnvironment();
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
                $features['environment'] =
                    $environment
                    + array_fill_keys([
                        'safe-area-inset-top',
                        'safe-area-inset-right',
                        'safe-area-inset-bottom',
                        'safe-area-inset-left',
                        'safe-area-max-inset-top',
                        'safe-area-max-inset-right',
                        'safe-area-max-inset-bottom',
                        'safe-area-max-inset-left',
                        'keyboard-inset-top',
                        'keyboard-inset-right',
                        'keyboard-inset-bottom',
                        'keyboard-inset-left',
                        'keyboard-inset-width',
                        'keyboard-inset-height',
                    ], '0px');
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

        /** @var \SplObjectStorage<\Dom\Element, true> $nativeOwners */
        $nativeOwners = new \SplObjectStorage();
        $activeSessions = [];
        $result = $this->synchronizeDocumentPolicies($this->session, $media->density, $nativeOwners, $activeSessions);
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
        $this->documentFocus->synchronizeNative($this->isFocused());
        $this->updateAnimationTick();

        $displayList = $result->getDisplayList();
        if ($displayList !== $this->paintedDisplayList || $viewport !== $this->paintedViewport || $media != $this->paintedMedia || $bidi !== $this->paintedBidi) {
            $renderer = new DisplayListRenderer($this->textMetrics, $media, $this->backgroundImages ??= new BackgroundImageCache());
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

        $lines = DocumentPointer::linkCursor($result, $this->paintedLines, $viewport, $this->isFocused() ? $this->session->getFocusedElement() : null, $this->textMetrics);
        if (!$context->shouldFillRows()) {
            $rows = max($this->paintedRows, (int) ceil($result->getRootBounds()->height / $this->textMetrics->cellHeight));
            $lines = \array_slice($lines, 0, min($viewport[1], $rows));
        }

        $this->paintedResult = \WeakReference::create($result);

        return $lines;
    }

    public function postRender(array $lines, RenderContext $context): array
    {
        if (null !== $this->renderingRevision) {
            $this->drawnLines = [$this->renderingRevision, $lines];
        }

        return $lines;
    }

    /**
     * The lines drawn by the last frame, chrome included, null when the widget changed since or was not drawn.
     *
     * @internal
     *
     * @return list<string>|null
     */
    public function getDrawnLines(): ?array
    {
        return null !== $this->drawnLines && $this->drawnLines[0] === $this->getRenderRevision() ? $this->drawnLines[1] : null;
    }

    /** @internal Terminal pointer keyword from the last painted result, without computing a frame. */
    public function getCursorAt(int $row, int $column): ?string
    {
        if (null === $result = $this->paintedResult?->get()) {
            return null;
        }
        if (!$this->containsCell($row, $column)) {
            return 'default';
        }
        [$x, $y] = DocumentPointer::pointerCoordinates($row, $column, $result, $this->textMetrics);
        $cursor = $result->getCursorAt($x, $y);

        return \in_array($cursor, self::CURSORS, true) ? $cursor : 'default';
    }

    /** @internal Source node in the last painted document viewport, without computing a frame. */
    public function getElementAt(int $row, int $column): ?\Dom\Element
    {
        if (null === ($result = $this->paintedResult?->get()) || !$this->containsCell($row, $column)) {
            return null;
        }

        return DocumentPointer::pointerCoordinates($row, $column, $result, $this->textMetrics)[2];
    }

    public function handleInput(string $data): void
    {
        if (null !== $this->onInput && ($this->onInput)($data)) {
            return;
        }
        $owner = $this->session->getFocusedSession();
        $input = $owner->getFocusedElement();
        $this->documentFocus->synchronizeNative($this->isFocused());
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
                $this->documentFocus->synchronizeNative($this->isFocused());
            }
            $this->invalidate();
            $this->getContext()?->requestRender();

            return;
        }
        $value = null !== $input && 'input' === $input->localName ? $owner->getValue($input) : null;
        if (null !== $paste = $this->processBracketedPaste($data)) {
            $paste = StringUtils::decodeCtrlLetterKeys($paste);
            $paste = str_replace(["\r\n", "\r"], "\n", $paste);
            $paste = StringUtils::stripControlBytes(AnsiUtils::stripAnsiCodes(StringUtils::sanitizeUtf8($paste)));
            $this->dispatchSubmission($this->session->handleKey(new KeyboardEvent('Unidentified', $paste)));
        }
        if ('' !== $data && null !== $key = $this->keyboardEvent($data)) {
            $this->dispatchSubmission($this->session->handleKey($key));
        }
        if ((null === $this->unsubscribeCompletion || $owner !== $this->session) && null !== $value && $owner === $this->session->getFocusedSession() && $input === $owner->getFocusedElement() && $value !== $owner->getValue($input)) {
            $this->updatePathSuggestions($input);
        }
        $this->invalidate();
        $this->getContext()?->requestRender();
    }

    public function handlePointerAt(int $row, int $column, bool $activate = false): ?\Dom\Element
    {
        [, , $element] = DocumentPointer::pointerCoordinates($row, $column, $this->session->render(), $this->textMetrics);
        if ($this->outsidePaintedCells($row, $column)) {
            $element = null;
        }
        if ($activate) {
            $this->handlePointerGesture('down', $row, $column);
            $this->handlePointerGesture('up', $row, $column);
        } else {
            $this->handlePointerGesture('move', $row, $column);
        }

        return $element;
    }

    /** Scrolls the document at widget-local cells; the application captures physical wheel input. */
    public function handleWheelAt(int $row, int $column, int $rows, int $columns = 0): bool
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
        // Outside the painted cells no element is under the pointer, like outside a browser viewport: only the move and
        // the release of a press made inside (a drag) keep their position
        $outside = $this->outsidePaintedCells($row, $column);
        if ($outside && ('down' === $type || !$this->pressedInside)) {
            $row = $column = -1;
        }
        if ('down' === $type) {
            $this->pressedInside = !$outside;
        } elseif ('up' === $type) {
            $this->pressedInside = false;
        }
        [$x, $y] = DocumentPointer::pointerCoordinates($row, $column, $this->session->render(), $this->textMetrics);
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

    protected function onAttach(WidgetContext $context): void
    {
        $this->nativeContent?->attach($this, $context, $this->attachChild(...), $this->detachChild(...));
        if ($this->nativeContent?->prepare()) {
            $this->session->invalidate();
        }
        $this->nativeAttached = true;
        if ($this->isFocused() && null !== $this->nativeContent && null === $this->session->getFocusedElement()) {
            $this->session->render();
            $this->documentFocus->focusDocument($this->isFocused(), false);
            $this->documentFocus->synchronizeNative($this->isFocused());
        }
        foreach (['focus', 'blur'] as $type) {
            $this->nativeFocusSubscriptions[] = $this->session->on($type, function (): void {
                $this->synchronizeDocumentFocus();
                $this->documentFocus->synchronizeNative($this->isFocused());
            });
        }
        $this->synchronizeDocumentFocus();
        $this->documentFocus->synchronizeNative($this->isFocused());
        $this->subscribeLiveRegions($this->session);
        $this->unsubscribeCompletion = $this->session->on('input', function (DocumentEvent $event): void {
            $this->updatePathSuggestions($event->target);
        });
        $this->unsubscribeInvalidation = $this->session->onInvalidation(function (): void {
            $this->invalidate();
            $this->getContext()?->requestRender();
        });
        $this->inputListener = function (InputEvent $event): void {
            if (!$this->isFocused()) {
                $activeWidget = $this->getContext()?->getFocusManager()->getFocus();
                if ($activeWidget instanceof self && $activeWidget !== $this) {
                    return;
                }
            }
            if (!$this->isFocused() && !$this->isBufferingPaste() && null !== ($key = $this->keyboardEvent($event->getData())) && 'up' !== $key->phase) {
                if ($key->alt && !$key->control && !$key->meta && \in_array($this, $this->getContext()?->getFocusManager()->getCycle() ?? [], true) && $this->session->focusAccessKey($key->key)) {
                    $event->stopPropagation();

                    return;
                }
                if (null === $activeWidget && !$key->shift && !$key->control && !$key->alt && !$key->meta && 'Escape' === $key->key && \in_array($this, $this->getContext()?->getFocusManager()->getCycle() ?? [], true)) {
                    if (null !== $this->onInput && ($this->onInput)($event->getData())) {
                        $event->stopPropagation();

                        return;
                    }
                    $submission = $this->session->handleKey($key);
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
            if (!$this->isFocused() || $this->isBufferingPaste()) {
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
            $moved = $tab ? $this->session->handleTab($backward, false) : $this->session->focusNext($backward, false);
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
        $this->inPaste = false;
        $this->pasteOverflowed = false;
        $this->pasteBuffer = '';
        $this->pasteEndMarkerBuffer = '';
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
        if (null === ($context = $this->getContext()) || ($this->mediaContext->reducedMotion ?? false)) {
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

    private function supportsTextSizing(): bool
    {
        $context = $this->getContext();

        return null === $context || $context->getFrameWriter() instanceof ScreenWriter;
    }

    /**
     * @param \SplObjectStorage<\Dom\Element, true> $nativeOwners
     * @param array<int, true>                      $activeSessions
     */
    private function synchronizeDocumentPolicies(RenderSession $session, Density $inheritedDensity, \SplObjectStorage $nativeOwners, array &$activeSessions): RenderingResult
    {
        $activeSessions[spl_object_id($session)] = true;
        $this->subscribeLiveRegions($session);
        $this->subscribePreparedLiveRegions($session);
        if (null === $policy = $this->documentPolicies[$session] ?? null) {
            $this->documentPolicies[$session] = $policy = new DocumentPolicy($inheritedDensity);
            $widget = \WeakReference::create($this);
            $session->onBeforeFrame(static function (RenderSession $session) use ($widget, $policy): void {
                if (null !== $widget = $widget->get()) {
                    $policy->apply($session, $widget->terminalUserAgentStylesheet);
                }
            });
            $session->invalidate();
        } elseif ($inheritedDensity !== $policy->inheritedDensity) {
            $policy->inheritedDensity = $inheritedDensity;
            $session->invalidate();
        }
        $result = $session->render();
        $nativeOwners->addAll($policy->elements);
        $children = $frames = [];
        foreach ($policy->frames as $frame) {
            if (!$session->containsElement($frame)) {
                continue;
            }
            $child = $session->getEmbeddedSession($frame);
            $frames[] = [$frame, $child];
            if (null !== $child) {
                $activeSessions[spl_object_id($child)] = true;
                $this->subscribeLiveRegions($child, $session, $frame);
                $children[] = [$child, $policy->densities[$frame] ?? $inheritedDensity, $child->render()];
            }
        }
        $policy->controls->synchronizeFrames($session, $frames, $this->terminalUserAgentStylesheet);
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
        if (null !== $this->getContext() && !($this->mediaContext->reducedMotion ?? false) && $this->session->isAnimating()) {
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
            $this->dispatch(new LiveRegionChangedEvent($this, StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($previous)), StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($text)), $politeness, $event->target));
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

    /** Whether the cell lies outside the rendered viewport (unknown before the first render: inside). */
    private function outsidePaintedCells(int $row, int $column): bool
    {
        return null !== $this->viewport && !$this->containsCell($row, $column);
    }

    private function containsCell(int $row, int $column): bool
    {
        return null !== $this->viewport && $row >= 0 && $row < $this->viewport[1] && $column >= 0 && $column < $this->viewport[0];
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

        return false !== $this->session->handleKey($key);
    }
}
