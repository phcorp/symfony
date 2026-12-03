<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Html;

use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Exception\LogicException;
use Symfony\Component\HtmlRenderer\Html\TreeScope;
use Symfony\Component\HtmlRenderer\RenderSession;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RendererInterface;
use Symfony\Component\Tui\Render\WidgetRect;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\WidgetContainerInterface;
use Symfony\Component\Tui\Widget\WidgetContext;
use Symfony\Component\TuiHtml\Content\NativeContentRegistry;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

/**
 * @experimental
 */
final class HtmlView
{
    /** @var \WeakMap<Tui, list<\WeakReference<self>>>|null */
    private static ?\WeakMap $titles = null;
    /** @var \WeakMap<Tui, array{view: \WeakReference<self>, root: \WeakReference<DocumentWidget>}>|null */
    private static ?\WeakMap $screens = null;
    private readonly DocumentWidget $widget;
    private readonly NativeContentRegistry $nativeContent;
    private ?\WeakReference $host = null;

    public function __construct(private readonly RenderSession $session, TerminalTextMeasurer $metrics = new TerminalTextMeasurer())
    {
        $this->nativeContent = new NativeContentRegistry($metrics);
        $this->widget = new DocumentWidget($session, $metrics, $this->nativeContent);
    }

    public function getSession(): RenderSession
    {
        return $this->session;
    }

    public function getDocument(): \Dom\HTMLDocument
    {
        return $this->session->getDocument();
    }

    public function getRoot(): DocumentWidget
    {
        return $this->widget;
    }

    public function getNativeContentRegistry(): NativeContentRegistry
    {
        return $this->nativeContent;
    }

    public function getById(string $id): \Dom\Element
    {
        return TreeScope::getElementById($this->getDocument(), $id) ?? throw new InvalidArgumentException(\sprintf('No element has id "%s".', $id));
    }

    public function querySelector(string $selector): ?\Dom\Element
    {
        return Selector::queryFirst($this->getDocument(), $selector);
    }

    public function querySelectorAll(string $selector): array
    {
        return iterator_to_array(Selector::queryAll($this->getDocument(), $selector), false);
    }

    /**
     * Returns the hyperlink painted at a terminal cell in the last valid native render.
     */
    public function hrefAt(int $row, int $col): ?string
    {
        if (null === $this->host?->get() || null === $context = $this->widget->getContext()) {
            return null;
        }
        $rect = $context->getRenderer()->getWidgetRect($this->widget);
        if (null === $rect || !$rect->contains($row, $col) || null === $cache = $this->widget->getCurrentRenderCache()) {
            return null;
        }
        $point = $rect->toRelative($row, $col);
        if ($point['row'] < 0 || $point['row'] >= \count($cache) || $point['col'] < 0) {
            return null;
        }
        $href = null;
        foreach (AnsiUtils::walkCells($cache->getLine($point['row'])) as $cell) {
            if (0 === $cell['width']) {
                if (preg_match('/^\x1b\]8;[^;]*;(.*?)(?:\x07|\x1b\\\\)$/s', $cell['text'], $match)) {
                    $href = '' === $match[1] ? null : $match[1];
                }
            } elseif ($point['col'] >= $cell['col'] && $point['col'] < $cell['col'] + $cell['width']) {
                return $href;
            }
        }

        return null;
    }

    /**
     * Returns a terminal pointer keyword without rendering or dispatching input.
     */
    public function cursorAt(int $row, int $col): ?string
    {
        if (null === $this->host?->get() || null === $context = $this->widget->getContext()) {
            return null;
        }
        $renderer = $context->getRenderer();
        $rect = $renderer->getWidgetRect($this->widget);
        if (null === $rect || !$rect->contains($row, $col) || null === $this->widget->getCurrentRenderCache()) {
            return null;
        }
        if (null !== $this->hrefAt($row, $col)) {
            return 'pointer';
        }
        $point = $this->documentPoint($context, $renderer, $rect, $row, $col);

        return null === $point ? null : $this->widget->getCursorAt($point['row'], $point['col']);
    }

    /**
     * Returns the source element at a terminal cell in the last valid native render.
     */
    public function elementAt(int $row, int $col): ?\Dom\Element
    {
        if (null === $this->host?->get() || null === $context = $this->widget->getContext()) {
            return null;
        }
        $renderer = $context->getRenderer();
        $rect = $renderer->getWidgetRect($this->widget);
        if (null === $rect || !$rect->contains($row, $col) || null === $this->widget->getCurrentRenderCache()) {
            return null;
        }
        $point = $this->documentPoint($context, $renderer, $rect, $row, $col);

        return null === $point ? null : $this->widget->getElementAt($point['row'], $point['col']);
    }

    public function mount(Tui $tui, ?WidgetContainerInterface $parent = null): static
    {
        $host = $parent ?? $tui;
        if (null !== $previous = $this->host?->get()) {
            if ($previous !== $host) {
                throw new LogicException('Unmount the document before mounting it in another container.');
            }
            if (null !== $this->widget->getParent()) {
                return $this;
            }
            $this->unmount();
        }
        if (null === $parent) {
            self::$screens ??= new \WeakMap();
            if (null !== $previous = self::$screens[$tui] ?? null) {
                if (null !== $view = $previous['view']->get()) {
                    $view->unmount();
                } else {
                    if (null !== $root = $previous['root']->get()) {
                        $tui->remove($root);
                    }
                    $this->unmountTitle($tui);
                    unset(self::$screens[$tui]);
                }
            }
        }
        $focus = $tui->getFocusManager();
        $previousTabStart = $focus->isTabStart();
        $focus->setTabStart();
        try {
            $host->add($this->widget);
        } finally {
            $focus->setTabStart($previousTabStart);
        }
        $this->host = \WeakReference::create($host);
        if (null === $parent) {
            self::$screens[$tui] = ['view' => \WeakReference::create($this), 'root' => \WeakReference::create($this->widget)];
        }
        if (null === $parent && '' !== $this->getDocument()->title) {
            self::$titles ??= new \WeakMap();
            $titles = self::$titles[$tui] ?? [];
            if (!$titles) {
                $tui->getTerminal()->pushTitle();
            }
            $titles[] = \WeakReference::create($this);
            self::$titles[$tui] = $titles;
            $tui->getTerminal()->setTitle($this->getDocument()->title);
        }

        return $this;
    }

    public function unmount(): static
    {
        $host = $this->host?->get();
        $this->host = null;
        if ($host instanceof Tui) {
            if (($screen = self::$screens[$host] ?? null) && $screen['root']->get() === $this->widget) {
                unset(self::$screens[$host]);
            }
            $this->unmountTitle($host);
        }
        if ($host instanceof Tui || $host instanceof WidgetContainerInterface) {
            $host->remove($this->widget);
        }

        return $this;
    }

    private function documentPoint(WidgetContext $context, RendererInterface $renderer, WidgetRect $rect, int $row, int $col): ?array
    {
        $style = $context->resolveStyle($this->widget);
        $visited = [];
        while ($renderer instanceof \Symfony\Component\Tui\Render\RendererDecoratorInterface && !$renderer instanceof \Symfony\Component\Tui\Render\WidgetRendererInterface) {
            $id = spl_object_id($renderer);
            if (isset($visited[$id])) {
                return null;
            }
            $visited[$id] = true;
            $renderer = $renderer->getDecoratedRenderer();
        }
        if (!$renderer instanceof \Symfony\Component\Tui\Render\WidgetRendererInterface) {
            return null;
        }
        [$top, $left] = new \Symfony\Component\Tui\Render\ChromeApplier($renderer)->computeChromeOffset($style);
        $point = $rect->toRelative($row, $col);

        return ['row' => $point['row'] - $top, 'col' => $point['col'] - $left];
    }

    private function unmountTitle(Tui $tui): void
    {
        $titles = self::$titles[$tui] ?? [];
        if (!$titles) {
            return;
        }
        $current = $titles[array_key_last($titles)]->get();
        $remaining = array_values(array_filter($titles, fn (\WeakReference $view): bool => null !== $view->get() && $this !== $view->get()));
        if (!$remaining) {
            unset(self::$titles[$tui]);
            $tui->getTerminal()->setTitle('');
            $tui->getTerminal()->popTitle();
        } else {
            self::$titles[$tui] = $remaining;
            $previous = $remaining[array_key_last($remaining)]->get();
            if (($this === $current || null === $current) && null !== $previous) {
                $tui->getTerminal()->setTitle($previous->getDocument()->title);
            }
        }
    }
}
