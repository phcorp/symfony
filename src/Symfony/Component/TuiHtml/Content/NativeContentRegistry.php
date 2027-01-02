<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Content;

use Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Render\RendererInterface;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\Figlet\FontRegistry;
use Symfony\Component\Tui\Widget\FocusableInterface;
use Symfony\Component\Tui\Widget\LoaderWidget;
use Symfony\Component\Tui\Widget\MarkdownWidget;
use Symfony\Component\Tui\Widget\ParentInterface;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\Tui\Widget\Util\StringUtils;
use Symfony\Component\Tui\Widget\WidgetContext;
use Symfony\Component\TuiHtml\Exception\InvalidArgumentException;
use Symfony\Component\TuiHtml\Exception\LogicException;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\MediaContext;

/**
 * Native leaf-widget interoperability. Prepare explicit registrations before rendering the document.
 *
 * @experimental
 */
final class NativeContentRegistry
{
    private \SplObjectStorage $widgets;
    /** @var \SplObjectStorage<\Dom\Element, array{text: string, stopped: bool}> */
    private \SplObjectStorage $automatic;
    private \WeakMap $prepared;
    private bool $changed = false;
    private ?WidgetContext $context = null;
    private ?\WeakReference $parent = null;
    private \SplObjectStorage $attached;
    private ?AbstractWidget $focused = null;
    /** @var (\Closure(AbstractWidget): void)|null */
    private ?\Closure $wireChild = null;
    /** @var (\Closure(AbstractWidget): void)|null */
    private ?\Closure $releaseChild = null;
    private ?RendererInterface $fallbackRenderer = null;

    public function __construct(private TerminalTextMeasurer $metrics = new TerminalTextMeasurer(), private readonly FontRegistry $fonts = new FontRegistry(), private MediaContext $media = new MediaContext())
    {
        $this->widgets = new \SplObjectStorage();
        $this->automatic = new \SplObjectStorage();
        $this->attached = new \SplObjectStorage();
        $this->prepared = new \WeakMap();
    }

    public function register(\Dom\Element $element, AbstractWidget $widget): void
    {
        if (($this->widgets[$element] ?? null) === $widget) {
            unset($this->automatic[$element]);

            return;
        }
        if ($widget instanceof ParentInterface) {
            throw new InvalidArgumentException('Only native leaf widgets are supported by this content adapter.');
        }
        if (null !== $widget->getParent() || null !== $widget->getContext()) {
            throw new InvalidArgumentException('Native content must not belong to another widget tree.');
        }
        foreach ($this->widgets as $registered) {
            if ($registered !== $element && $this->widgets[$registered] === $widget) {
                throw new InvalidArgumentException('A native widget can replace only one element.');
            }
        }
        $previous = $this->getWidget($element);
        unset($this->prepared[$element], $this->automatic[$element]);
        $this->widgets[$element] = $widget;
        $this->markChanged();
        try {
            if (null !== $previous) {
                $this->detachWidget($previous);
            }
            if ($widget === $this->getWidget($element)) {
                $this->attachWidget($widget);
            }
        } catch (\Throwable $error) {
            if ($widget === $this->getWidget($element)) {
                $this->unregister($element);
            }
            throw $error;
        }
    }

    public function unregister(\Dom\Element $element): void
    {
        if (null !== $widget = $this->getWidget($element)) {
            unset($this->widgets[$element], $this->prepared[$element], $this->automatic[$element]);
            $this->markChanged();
            $this->detachWidget($widget);
        }
    }

    /**
     * @param \Closure(AbstractWidget): void $wireChild    Wires a native widget as a child of the parent, with the protected attachChild() of the parent
     * @param \Closure(AbstractWidget): void $releaseChild Releases it, with the protected detachChild() of the parent
     *
     * @internal
     */
    public function attach(AbstractWidget $parent, WidgetContext $context, \Closure $wireChild, \Closure $releaseChild): void
    {
        if (null !== $this->context && ($this->context !== $context || $this->parent?->get() !== $parent)) {
            throw new LogicException('A native content registry can be mounted in only one document widget.');
        }
        $this->parent = \WeakReference::create($parent);
        $this->context = $context;
        $this->wireChild = $wireChild;
        $this->releaseChild = $releaseChild;
        $this->prepared = new \WeakMap();
        $this->markChanged();
        try {
            foreach ($this->widgets as $element) {
                $this->attachWidget($this->widgets[$element]);
            }
        } catch (\Throwable $error) {
            $this->detach();
            throw $error;
        }
    }

    /** @internal */
    public function detach(): void
    {
        $this->parent = null;
        foreach (iterator_to_array($this->attached, false) as $widget) {
            $this->detachWidget($widget);
        }
        $this->context = null;
        $this->wireChild = $this->releaseChild = null;
    }

    public function getWidget(\Dom\Element $element): ?AbstractWidget
    {
        return $this->widgets[$element] ?? null;
    }

    /**
     * @param \SplObjectStorage<\Dom\Element, true> $owners
     *
     * @internal
     */
    public function retainAutomaticOwners(\SplObjectStorage $owners): void
    {
        foreach (iterator_to_array($this->automatic, false) as $element) {
            if (!isset($owners[$element])) {
                $this->unregister($element);
            }
        }
    }

    /** @internal */
    public function synchronizeFocus(?\Dom\Element $element): bool
    {
        $widget = null === $element ? null : $this->getWidget($element);
        $widget = $widget instanceof FocusableInterface ? $widget : null;
        if ($widget === $this->focused) {
            return null !== $element && null !== $widget && $this->snapshot($element, $widget);
        }
        $previous = $this->focused;
        $this->focused = $widget;
        if ($previous instanceof FocusableInterface) {
            $previous->setFocused(false);
        }
        if ($widget instanceof FocusableInterface && $this->focused === $widget && null !== $element && $this->getWidget($element) === $widget) {
            $widget->setFocused(true);
        }
        $changed = false;
        foreach ($this->widgets as $registered) {
            $native = $this->widgets[$registered];
            if ($native === $previous || $native === $widget) {
                $changed = $this->snapshot($registered, $native) || $changed;
            }
        }

        return $changed;
    }

    private function markChanged(): void
    {
        $this->changed = true;
        $this->parent?->get()?->invalidate();
        $this->context?->requestRender();
    }

    private function attachWidget(AbstractWidget $widget): void
    {
        $parent = $this->parent?->get();
        if (null === $this->context || null === $parent || isset($this->attached[$widget])) {
            return;
        }
        if (null !== $widget->getParent() || null !== $widget->getContext()) {
            throw new InvalidArgumentException('Native content must not belong to another widget tree.');
        }
        $manager = $this->context->getFocusManager();
        $index = $manager->getTabIndex($widget);
        $manager->setTabIndex($widget, -1);
        $this->attached[$widget] = $index;
        try {
            ($this->wireChild)($widget);
        } catch (\Throwable $error) {
            $this->detachWidget($widget);
            throw $error;
        }
    }

    private function detachWidget(AbstractWidget $widget): void
    {
        if ($this->focused === $widget) {
            $this->focused = null;
            if ($widget instanceof FocusableInterface) {
                $widget->setFocused(false);
            }
        }
        if (!isset($this->attached[$widget])) {
            return;
        }
        $index = $this->attached[$widget];
        unset($this->attached[$widget]);
        $context = $this->context;
        try {
            if (null !== $this->releaseChild) {
                ($this->releaseChild)($widget);
            }
        } finally {
            $context?->getFocusManager()->setTabIndex($widget, $index);
        }
    }

    public function prepare(?TerminalTextMeasurer $metrics = null, ?MediaContext $media = null): bool
    {
        $changed = $this->changed;
        if (null !== $metrics && $metrics != $this->metrics || null !== $media && $media != $this->media) {
            $this->prepared = new \WeakMap();
            $changed = true;
        }
        // The provider of the widget, not an equal copy: its font cache fills as it measures, which is no change
        $this->metrics = $metrics ?? $this->metrics;
        $this->media = $media ?? $this->media;
        $this->changed = false;
        foreach ($this->widgets as $element) {
            $widget = $this->widgets[$element];
            $widget->beforeRender();
            if (($this->widgets[$element] ?? null) !== $widget) {
                throw new LogicException('Native content registration changed during preparation.');
            }
            $changed = $this->snapshot($element, $widget) || $changed;
        }

        return $changed;
    }

    private function snapshot(\Dom\Element $element, AbstractWidget $widget): bool
    {
        $revision = $widget->getRenderRevision();
        $renderer = $widget->getContext()?->getRenderer() ?? $this->fallbackRenderer();
        $style = $renderer->resolveStyle($widget);
        $styles = [];
        for ($ancestor = $widget; null !== $ancestor; $ancestor = $ancestor->getParent()) {
            $styles[] = Style::mergeAll([$renderer->resolveStyle($ancestor)]);
        }
        $styleKey = serialize($styles);
        if (($this->prepared[$element]['revision'] ?? null) !== $revision || ($this->prepared[$element]['styleKey'] ?? null) !== $styleKey || ($this->prepared[$element]['renderer'] ?? null) !== $renderer) {
            $this->prepared[$element] = ['reference' => \WeakReference::create($widget), 'revision' => $revision, 'styles' => [], 'styleKey' => $styleKey, 'nativeStyle' => $style, 'renderer' => $renderer];

            return true;
        }

        return false;
    }

    /**
     * The native renderer, for native content drawn outside a TUI: with the default style sheet and the fonts of this registry.
     */
    private function fallbackRenderer(): RendererInterface
    {
        return $this->fallbackRenderer ??= new Renderer(null, $this->fonts);
    }

    public function resolve(\Dom\Element $element, array $computedStyle): ?ReplacedContentInterface
    {
        $this->automaticLeaf($element);
        if (!isset($this->widgets[$element])) {
            return null;
        }
        if (!isset($this->prepared[$element])) {
            throw new LogicException('Prepare native content before computing document styles.');
        }
        $entry = $this->prepared[$element];
        $key = hash('xxh128', serialize($computedStyle));
        $adapter = $entry['styles'][$key] ??= new NativeContentAdapter($entry['reference'], $entry['revision'], $computedStyle, $this->metrics, $this->fonts, $this->media, $entry['nativeStyle'], $entry['renderer']);
        // Only the current style is retained: animations must not grow this cache.
        $entry['styles'] = [$key => $adapter];
        $this->prepared[$element] = $entry;

        return $adapter;
    }

    private function automaticLeaf(\Dom\Element $element): void
    {
        $name = strtolower($element->localName);
        if ('http://www.w3.org/1999/xhtml' !== $element->namespaceURI || !\in_array($name, ['tui-loader', 'tui-markdown'], true) || isset($this->widgets[$element]) && !isset($this->automatic[$element])) {
            return;
        }
        $text = $element->textContent ?? '';
        $text = 'tui-loader' === $name ? preg_replace('/\s+/u', ' ', trim($text)) ?? '' : self::dedent($text);
        $text = StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($text));
        $stopped = 'tui-loader' === $name && $element->hasAttribute('stopped');
        $previous = $this->automatic[$element] ?? null;
        if (null !== $previous && $previous['text'] === $text && $previous['stopped'] === $stopped) {
            return;
        }
        $widget = $this->widgets[$element] ?? null;
        if (null === $widget || null !== $previous && 'tui-loader' === $name && $previous['stopped'] !== $stopped) {
            if ('tui-loader' === $name) {
                $widget = new LoaderWidget($text);
                if (!$stopped) {
                    $widget->start();
                }
            } else {
                $widget = class_exists('League\\CommonMark\\Parser\\MarkdownParser') && class_exists('Tempest\\Highlight\\Highlighter') ? new MarkdownWidget($text) : new TextWidget($text);
            }
            $this->register($element, $widget);
            $widget->beforeRender();
        } elseif ($widget instanceof LoaderWidget) {
            $widget->setMessage($text);
        } elseif ($widget instanceof MarkdownWidget || $widget instanceof TextWidget) {
            $widget->setText($text);
        }
        $this->automatic[$element] = ['text' => $text, 'stopped' => $stopped];
        $this->snapshot($element, $widget);
    }

    private static function dedent(string $text): string
    {
        $lines = explode("\n", trim($text, "\n"));
        $indent = null;
        foreach ($lines as $line) {
            if ('' !== trim($line)) {
                $indent = min($indent ?? \PHP_INT_MAX, \strlen($line) - \strlen(ltrim($line)));
            }
        }

        return implode("\n", \array_map(static fn (string $line): string => substr($line, $indent ?? 0), $lines));
    }
}
