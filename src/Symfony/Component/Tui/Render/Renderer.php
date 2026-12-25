<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Render;

use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Ansi\Bidi;
use Symfony\Component\Tui\Exception\RenderException;
use Symfony\Component\Tui\Style\Align;
use Symfony\Component\Tui\Style\DefaultStyleSheet;
use Symfony\Component\Tui\Style\Direction;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\Figlet\FontRegistry;
use Symfony\Component\Tui\Widget\ParentInterface;
use Symfony\Component\Tui\Widget\VisualOrderInterface;

/**
 * Renders the widget tree with style resolution, layout, and chrome.
 *
 * The Renderer:
 * 1. Resolves styles through cascade (* → FQCN → CSS class → state → instance)
 * 2. Computes layout (vertical/horizontal with gap and fill children)
 * 3. Calls widget->render() with enriched context
 * 4. Applies chrome (padding, border, background) around widget content
 *
 * All widget types are rendered through the Renderer: containers via
 * renderContainer(), and leaf widgets by delegating to widget->render().
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class Renderer implements WidgetRendererInterface, RendererInterface
{
    private StyleSheet $styleSheet;
    private FontRegistry $fontRegistry;
    private PositionTracker $positionTracker;
    private LayoutEngine $layoutEngine;
    private ChromeApplier $chromeApplier;

    /** @var array<class-string, bool> */
    private array $postRenderOverridden = [];

    /** Invalidations raised by beforeRender(), which the render that follows takes into account */
    private int $syncRevisions = 0;

    /** @var array<class-string<AbstractWidget>, bool> */
    private array $beforeRenderOverridden = [];

    /** Current terminal columns, set during render() for breakpoint resolution */
    private ?int $currentColumns = null;
    /** Whether the lines of widgets are drawn in visual order, decided once during a frame, null outside of one (see Bidi::isEnabled()) */
    private ?bool $visualOrder = null;
    /**
     * The lines of the widgets rendered by the widget rendering, already in visual order: not reordered again with its
     * own; null when no widget whose lines are reordered is rendering.
     *
     * @var list<LineBufferInterface>|null
     */
    private ?array $childLines = null;
    /**
     * The widget rendering, with its resolved style, the depth of the position stack as it started, whether its
     * position is known (it was pushed for it, by a layout or renderWidgetLinesAt(), or it is measured by a layout)
     * and its width; null outside of one, and in a container whose position is known, as its layout positions its
     * children: see renderWidgetLinesAt().
     *
     * @var array{AbstractWidget, Style, int, bool, int}|null
     */
    private ?array $rendering = null;

    /**
     * Resolved styles for the current frame, keyed on the widget's render
     * revision so that a style changed from beforeRender() is picked up.
     *
     * @var \WeakMap<AbstractWidget, array{int, Style}>
     */
    private \WeakMap $styleCache;

    public function __construct(?StyleSheet $styleSheet = null, ?FontRegistry $fontRegistry = null)
    {
        $this->fontRegistry = $fontRegistry ?? new FontRegistry();
        $this->styleCache = new \WeakMap();
        $this->positionTracker = new PositionTracker();
        $this->layoutEngine = new LayoutEngine($this, $this->positionTracker, $this->fontRegistry);
        $this->chromeApplier = new ChromeApplier($this->resolveStyle(...));

        if (null !== $styleSheet) {
            // Clone the user stylesheet to preserve its runtime type
            // (e.g. TailwindStylesheet) so that its resolve() override
            // is used. Merge the defaults underneath: default rules are
            // added only for selectors the user hasn't already defined.
            $this->styleSheet = clone $styleSheet;
            $this->styleSheet->mergeDefaults(DefaultStyleSheet::create());
        } else {
            $this->styleSheet = DefaultStyleSheet::create();
        }
    }

    public function resolveElement(AbstractWidget $widget, string $element): Style
    {
        return $this->styleSheet->resolveElement($widget, $element);
    }

    /**
     * Add a stylesheet.
     */
    public function addStyleSheet(StyleSheet $styleSheet): void
    {
        $this->styleSheet->merge($styleSheet);
        $this->styleCache = new \WeakMap();
    }

    /**
     * Get the stylesheet.
     *
     * @internal
     */
    public function getStyleSheet(): StyleSheet
    {
        return $this->styleSheet;
    }

    /**
     * Get the tracked position of a widget from the last render pass.
     *
     * Returns null if the widget was not rendered or is not being tracked.
     */
    public function getWidgetRect(AbstractWidget $widget): ?WidgetRect
    {
        return $this->positionTracker->getWidgetRect($widget);
    }

    /**
     * Forget the position of a widget and of its descendants, as they left the widget tree.
     */
    public function removeWidgetRect(AbstractWidget $widget): void
    {
        $this->positionTracker->removeWidgetRect($widget);
    }

    /**
     * Render the widget tree starting from root.
     */
    public function renderFrame(ContainerWidget $root, int $columns, int $rows): LineBufferInterface
    {
        $context = new RenderContext($columns, $rows, null, $this->fontRegistry, fillRows: true);
        $this->currentColumns = $columns;
        $this->styleCache = new \WeakMap();
        $this->visualOrder = Bidi::isEnabled();
        $this->positionTracker->reset();

        try {
            $result = $this->renderWidgetLines($root, $context);
        } finally {
            $this->visualOrder = null;
        }

        $this->positionTracker->setWidgetRect($root, new WidgetRect(0, 0, $columns, \count($result)));

        return $result;
    }

    public function renderWidgetLines(AbstractWidget $widget, RenderContext $context): LineBufferInterface
    {
        $lines = $this->renderChildLines($widget, $context);
        // Asked for by a widget while it renders, or by a container drawn where its position is not known: where the
        // lines are drawn is not known either, so the rects of an earlier frame, where it was, are wrong
        if (null !== $this->rendering && null !== $this->positionTracker->getWidgetRect($widget)) {
            $this->positionTracker->removeWidgetRect($widget);
        }

        return $lines;
    }

    private function renderChildLines(AbstractWidget $widget, RenderContext $context): LineBufferInterface
    {
        $lines = $this->renderLines($widget, $context);
        // Lines asked for by a widget while it renders: not reordered again with its own lines
        if (null !== $this->childLines) {
            $this->childLines[] = $lines;
        }

        return $lines;
    }

    /**
     * Renders a widget that the widget rendering lays out itself, at a row and column of its content area, keeping
     * track of where the widget and its descendants are drawn.
     */
    public function renderWidgetLinesAt(AbstractWidget $widget, RenderContext $context, int $row, int $column): LineBufferInterface
    {
        if (null === $this->rendering) {
            return $this->renderWidgetLines($widget, $context);
        }
        [$parent, $parentStyle, , $positioned, $parentColumns] = $this->rendering;
        $untracked = null;
        if (!$positioned) {
            // Drawn where the widget rendering is not known, like in the lines of a widget that rendered it without a
            // position (see renderWidgetLines()): its rect and those of its descendants would be wrong
            $untracked = $this->positionTracker->suppressStack();
            try {
                $lines = $this->renderWidgetLines($widget, $context);
            } finally {
                $this->positionTracker->restoreStack($untracked);
            }
            $this->positionTracker->removeWidgetRect($widget);

            return $lines;
        }
        if ($this->positionTracker->isActive()) {
            [$parentRow, $parentColumn] = $this->positionTracker->currentOffset();
        } elseif ($parent instanceof ParentInterface) {
            // Positions are not tracked, like while a layout measures its children: tracked from the origin of the
            // widget rendering, they are moved where they are drawn as it is drawn, the widget then rendered from its
            // cache instead of again
            $untracked = $this->positionTracker->suppressStack();
            $this->positionTracker->restoreStack([[$parentRow = 0, $parentColumn = 0]]);
        } else {
            return $this->renderWidgetLines($widget, $context);
        }
        try {
            [$chromeTop, $chromeLeft] = $this->chromeApplier->computeChromeOffset($parentStyle, $parentColumns);
            $row += $parentRow + $chromeTop;
            $column += $parentColumn + $chromeLeft;
            $cached = $widget->getRenderCache($context->getColumns(), $context->getRows());
            $rect = new WidgetRect($row, $column, $context->getColumns(), null === $cached ? 0 : \count($cached));
            if (null !== $cached && $widget instanceof ParentInterface && !$this->positionTracker->moveSubtree($widget, $rect)) {
                $widget->clearRenderCache();
            }
            $this->positionTracker->push($row, $column);
            try {
                $lines = $this->renderChildLines($widget, $context);
            } finally {
                $this->positionTracker->pop();
            }
            $this->positionTracker->setWidgetRect($widget, new WidgetRect($row, $column, $context->getColumns(), \count($lines)));
        } finally {
            if (null !== $untracked) {
                $this->positionTracker->restoreStack($untracked);
            }
        }

        return $lines;
    }

    private function renderLines(AbstractWidget $widget, RenderContext $context): LineBufferInterface
    {
        $this->syncWidget($widget);

        $cacheColumns = $context->getColumns();
        $cacheRows = $context->getRows();
        $cached = $widget->getRenderCache($cacheColumns, $cacheRows);
        if (null !== $cached) {
            return $cached;
        }

        $revision = $widget->getRenderRevision() - $this->syncRevisions;
        $resolvedStyle = $this->resolveStyle($widget);

        if ($resolvedStyle->getHidden()) {
            $lines = new ArrayLineBuffer([]);
            if ($revision === $widget->getRenderRevision() - $this->syncRevisions) {
                $widget->setRenderCache($lines, $cacheColumns, $cacheRows);
            }

            return $lines;
        }

        $maxColumns = $resolvedStyle->getMaxColumns();
        if (null !== $maxColumns && $context->getColumns() > $maxColumns) {
            $context = $context->withColumns($maxColumns);
        }

        $styledContext = $context->withStyle($resolvedStyle);

        if ($widget instanceof ContainerWidget) {
            $outerRendering = $this->rendering;
            $untracked = null;
            if (null === $outerRendering || ($outerRendering[3] && $this->positionTracker->depth() > $outerRendering[2])) {
                // Its layout positions its children, whatever widget rendering
                $this->rendering = null;
            } else {
                // Drawn by a widget where it is not known (see renderWidgetLinesAt()): neither are its children
                $this->rendering = [$widget, $resolvedStyle, 0, false, $styledContext->getColumns()];
                $untracked = $this->positionTracker->suppressStack();
            }
            try {
                $lines = $this->renderContainer($widget, $styledContext, $resolvedStyle);
            } finally {
                $this->rendering = $outerRendering;
                if (null !== $untracked) {
                    $this->positionTracker->restoreStack($untracked);
                }
            }
        } else {
            $innerContext = $this->chromeApplier->computeInnerContext($styledContext, $resolvedStyle);
            // The terminal is told not to reorder bidirectional text (see Terminal): drawn here in visual order, as
            // left-to-right paragraphs like the terminals that reorder by default, unless the widget does it itself
            $visualOrder = !$widget instanceof VisualOrderInterface && ($this->visualOrder ?? Bidi::isEnabled());
            $outerChildLines = $this->childLines;
            $outerRendering = $this->rendering;
            $this->childLines = $visualOrder ? [] : null;
            // Its position is known when it is drawn by a layout, or at the position pushed for it by the widget rendering
            $depth = $this->positionTracker->depth();
            $this->rendering = [$widget, $resolvedStyle, $depth, null === $outerRendering || $outerRendering[3] && $depth > $outerRendering[2], $context->getColumns()];
            try {
                $rendered = array_values($widget->render($innerContext));
                $childLines = $this->childLines;
            } finally {
                $this->childLines = $outerChildLines;
                $this->rendering = $outerRendering;
            }
            // One look at all the lines: most hold nothing to reorder
            if ($visualOrder && Bidi::mayNeedReordering(implode('', $rendered))) {
                $rendered = $this->reorderOwnLines($rendered, $childLines ?? []);
            }
            $lines = $this->chromeApplier->apply(new ArrayLineBuffer($rendered), $context->getColumns(), $resolvedStyle, $widget);
        }

        // Reflection once per class: the hook costs nothing to widgets that
        // do not override it, since only then do the lines need materializing
        if ($this->postRenderOverridden[$widget::class] ??= AbstractWidget::class !== new \ReflectionMethod($widget, 'postRender')->getDeclaringClass()->name) {
            $lines = new ArrayLineBuffer($widget->postRender($lines->toArray(), $context));
        }

        $this->validateLines($widget, $lines, $context->getColumns());
        // Invalidated while it rendered, by itself or a descendant, the widget must be rendered again by the next frame
        if ($revision === $widget->getRenderRevision() - $this->syncRevisions) {
            $widget->setRenderCache($lines, $cacheColumns, $cacheRows);
        }
        $this->positionTracker->markRendered($widget);

        return $lines;
    }

    public function resolveStyle(AbstractWidget $widget): Style
    {
        $revision = $widget->getRenderRevision();
        $cached = $this->styleCache[$widget] ?? null;

        if (null !== $cached && $cached[0] === $revision) {
            return $cached[1];
        }

        $this->styleCache[$widget] = [$revision, $style = $this->styleSheet->resolve($widget, $this->currentColumns)];

        return $style;
    }

    /**
     * @internal
     */
    public function measureIntrinsicWidth(AbstractWidget $widget, int $maxColumns, int $rows): int
    {
        $resolvedStyle = $this->resolveStyle($widget);

        // Apply maxColumns from the widget's own style
        $styleMaxColumns = $resolvedStyle->getMaxColumns();
        if (null !== $styleMaxColumns) {
            $maxColumns = min($maxColumns, $styleMaxColumns);
        }

        // Compute chrome (border + padding)
        [$innerColumns] = $this->chromeApplier->computeInnerDimensions($maxColumns, $rows, $resolvedStyle);

        if ($widget instanceof ContainerWidget) {
            // For containers, render children within inner dimensions and measure
            $children = array_values(array_filter(
                $widget->all(),
                fn (AbstractWidget $child) => !$this->resolveStyle($child)->getHidden(),
            ));

            $direction = $resolvedStyle->getDirection() ?? Direction::Vertical;
            $gap = $resolvedStyle->getGap() ?? 0;

            if (Direction::Horizontal === $direction) {
                // Horizontal container: sum of children's intrinsic widths + gaps
                $totalWidth = $gap * max(0, \count($children) - 1);
                foreach ($children as $child) {
                    $totalWidth += $this->measureIntrinsicWidth($child, $innerColumns, $rows);
                }
                $contentWidth = $totalWidth;
            } else {
                // Vertical container: widest child
                $contentWidth = 0;
                foreach ($children as $child) {
                    $contentWidth = max($contentWidth, $this->measureIntrinsicWidth($child, $innerColumns, $rows));
                }
            }
        } else {
            // For leaf widgets, render content at inner dimensions and measure widest line
            $innerContext = $this->chromeApplier->computeInnerContext(
                new RenderContext($maxColumns, $rows, null, $this->fontRegistry)->withStyle($resolvedStyle),
                $resolvedStyle,
            );
            $this->syncWidget($widget);
            // Not drawn where it is measured: neither are the widgets it renders
            $outerRendering = $this->rendering;
            $this->rendering = [$widget, $resolvedStyle, 0, false, $maxColumns];
            try {
                $contentLines = $widget->render($innerContext);
            } finally {
                $this->rendering = $outerRendering;
            }
            $widget->clearRenderCache();

            $contentWidth = 0;
            foreach ($contentLines as $line) {
                $contentWidth = max($contentWidth, AnsiUtils::visibleWidth($line));
            }
        }

        $chromeWidth = $maxColumns - $innerColumns;

        return min(max(1, $contentWidth + $chromeWidth), $maxColumns);
    }

    private function syncWidget(AbstractWidget $widget): void
    {
        // Reflection once per class: the hook costs nothing to widgets that do not override it
        if (!$this->beforeRenderOverridden[$widget::class] ??= AbstractWidget::class !== new \ReflectionMethod($widget, 'beforeRender')->class) {
            return;
        }

        $parent = $widget->getParent();
        $revision = (int) $parent?->getRenderRevision();
        $syncRevisions = $this->syncRevisions;
        try {
            $widget->beforeRender();
        } finally {
            // The ancestors are rendering and get the same invalidations as the parent. One that the widget leaves must render again
            $this->syncRevisions = $syncRevisions + ($parent === $widget->getParent() ? (int) $parent?->getRenderRevision() - $revision : 0);
        }
    }

    /**
     * Render a container widget with its children.
     */
    private function renderContainer(ContainerWidget $widget, RenderContext $context, Style $resolvedStyle): LineBufferInterface
    {
        $children = [];
        foreach ($widget->all() as $child) {
            if (!$this->resolveStyle($child)->getHidden()) {
                $children[] = $child;
            } elseif ($this->positionTracker->isActive()) {
                $this->positionTracker->removeWidgetRect($child);
            }
        }

        $columns = $context->getColumns();
        $rows = $context->getRows();

        if (!$children) {
            return $this->chromeApplier->apply(new ArrayLineBuffer([]), $columns, $resolvedStyle, $widget);
        }

        [$innerColumns, $innerRows] = $this->chromeApplier->computeInnerDimensions($columns, $rows, $resolvedStyle);

        $direction = $resolvedStyle->getDirection() ?? Direction::Vertical;
        $gap = $resolvedStyle->getGap() ?? 0;

        $gapLine = null;
        if ($gap > 0) {
            $gapContent = str_repeat(' ', max(1, $innerColumns));
            $gapLine = $resolvedStyle->isPlain() ? $gapContent : $resolvedStyle->apply($gapContent);
        }

        if ($this->positionTracker->isActive()) {
            [$parentRow, $parentCol] = $this->positionTracker->currentOffset();
            [$chromeTop, $chromeLeft] = $this->chromeApplier->computeChromeOffset($resolvedStyle, $columns);
            $this->positionTracker->push($parentRow + $chromeTop, $parentCol + $chromeLeft);
        }

        $align = $resolvedStyle->getAlign();
        $hasAlign = null !== $align && Align::Left !== $align;
        $verticalAlign = $resolvedStyle->getVerticalAlign();
        $hasVerticalAlign = null !== $verticalAlign;

        $childLines = $this->layoutEngine->layout(
            $children,
            $innerColumns,
            $innerRows,
            $gap,
            $direction,
            $gapLine,
            Direction::Horizontal === $direction ? $verticalAlign : null,
        );

        $this->positionTracker->pop();

        if ($hasVerticalAlign && \count($childLines) < $innerRows
            && ($context->shouldFillRows() || $widget->isVerticallyExpanded())
        ) {
            if (0 < $verticalOffset = $this->layoutEngine->computeVerticalAlignOffset(\count($childLines), $innerRows, $verticalAlign)) {
                $childLines = new ConcatenatedLineBuffer([
                    new ArrayLineBuffer(array_fill(0, $verticalOffset, '')),
                    $childLines,
                ]);
                $this->positionTracker->shiftContentPositions($children, 0, $verticalOffset);
            }
        }

        $shouldPad = ($widget->isVerticallyExpanded() && !$context->shouldFillRows())
            || ($context->shouldFillRows() && $hasVerticalAlign);
        if ($shouldPad && \count($childLines) < $innerRows) {
            $childLines = new ConcatenatedLineBuffer([
                $childLines,
                new ArrayLineBuffer(array_fill(0, $innerRows - \count($childLines), '')),
            ]);
        }

        if ($hasAlign && 0 < $alignOffset = $this->layoutEngine->computeAlignOffset($childLines, $innerColumns, $align)) {
            $childLines = $this->layoutEngine->shiftLines($childLines, $alignOffset);
            $this->positionTracker->shiftContentPositions($children, $alignOffset);
        }

        if (null !== $textAlign = $resolvedStyle->getTextAlign()) {
            // The lines are shifted when the chrome is applied
            $this->positionTracker->shiftContentPositions($children, $this->chromeApplier->computeTextAlignOffset($textAlign, $childLines->getMaxVisibleWidth(), $innerColumns));
        }

        return $this->chromeApplier->apply($childLines, $columns, $resolvedStyle, $widget);
    }

    private function validateLines(AbstractWidget $widget, LineBufferInterface $lines, int $availableColumns): void
    {
        if ($lines->getMaxVisibleWidth() <= $availableColumns) {
            return;
        }

        foreach ($lines as $i => $line) {
            if ('' === $line || AnsiUtils::containsImage($line)) {
                continue;
            }

            $lineWidth = AnsiUtils::visibleWidth($line);
            if ($lineWidth > $availableColumns) {
                throw new RenderException(\sprintf("Widget \"%s\" rendered line %d with width %d, exceeding the available %d columns.\nLine preview: \"%s\".", $widget::class, $i, $lineWidth, $availableColumns, mb_substr(AnsiUtils::stripAnsiCodes($line), 0, 100)), $i, $lineWidth, $availableColumns);
            }
        }
    }

    /**
     * The lines of a widget in visual order, but for those of the widgets it rendered, which already are: a line is
     * left as is when it is one of them, as many times as they were returned, or when it holds some of them, like
     * indented or within a border, and nothing else to reorder.
     *
     * @param string[]                  $lines
     * @param list<LineBufferInterface> $childLines
     *
     * @return string[]
     */
    private function reorderOwnLines(array $lines, array $childLines): array
    {
        // The lines that reordering again would change, and how many times they were returned
        $children = [];
        foreach ($childLines as $buffer) {
            foreach ($buffer as $line) {
                if (Bidi::needsReordering($line, 0)) {
                    $children[$line] = ($children[$line] ?? 0) + 1;
                }
            }
        }
        $own = [];
        foreach ($lines as $i => $line) {
            if (!Bidi::needsReordering($line, 0)) {
                continue;
            }
            if (0 < ($children[$line] ?? 0)) {
                --$children[$line];
            } else {
                $own[$i] = $line;
            }
        }
        // Those not found as they were returned, drawn inside lines of the widget: a line holds them when nothing else
        // in it needs reordering, the longest looked for first so that the text of a shorter one in them is not
        $children = array_map(static fn (int|string $child): string => rtrim((string) $child), array_keys(array_filter($children)));
        if (1 < \count($children)) {
            usort($children, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));
        }
        foreach ($own as $i => $line) {
            $rest = $line;
            foreach ($children as $child) {
                if (str_contains($rest, $child)) {
                    $rest = str_replace($child, '', $rest);
                }
            }
            if ($rest === $line || Bidi::needsReordering($rest, 0)) {
                $lines[$i] = Bidi::reorderLine($line, 0);
            }
        }

        return $lines;
    }
}
