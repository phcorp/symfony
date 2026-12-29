<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Layout;

use Symfony\Component\HtmlRenderer\Css\ComputedValues;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Form\ControlState;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Html\Namespaces;

/**
 * @internal
 */
final class LineMetrics
{
    public function __construct(private readonly LayoutUnits $units, private readonly ?LayoutMetricsInterface $layoutMetrics, private readonly PlacementMemo $placements = new PlacementMemo())
    {
    }

    public static function textBaseline(FontStyle $font, TextMetrics $metrics): float
    {
        if (null !== $metrics->lineBaseline) {
            return $metrics->lineBaseline;
        }
        // Preserve the old subtraction order when the provider omits preferred normal metrics.
        $leading = null === $metrics->normalLineHeight ? $font->lineHeight - $metrics->ascent - $metrics->descent : $font->lineHeight - $metrics->normalLineHeight;

        return $leading / 2 + $metrics->ascent;
    }

    /**
     * The ascent and descent of the items aligned on the baseline, and the height of the tallest one aligned with the top
     * or the bottom of the line, with whether it is aligned with the bottom: like Chrome, the first of the tallest decides
     * from which end of the line the others extend it.
     *
     * @param array{0: float, 1: float, 2: float, 3?: bool}                         $state
     * @param array{float, float, float, string, float, float, float, float, float} $item
     *
     * @return array{0: float, 1: float, 2: float, 3?: bool}
     */
    public static function extendLineMetrics(array $state, array $item): array
    {
        if (\in_array($item[3], ['top', 'bottom'], true)) {
            if ($item[4] + $item[7] + $item[8] > $state[2]) {
                $state[2] = $item[4] + $item[7] + $item[8];
                $state[3] = 'bottom' === $item[3];
            }
        } else {
            $state[0] = max($state[0], $item[0] + $item[2] + $item[7]);
            $state[1] = max($state[1], $item[4] - $item[0] - $item[2] + $item[8]);
        }

        return $state;
    }

    /**
     * The baseline of an inline-level fragment, from its top: that of its last line, or without one, as for a replaced
     * element, its bottom margin edge, below the bottom margin given or recorded on its line (CSS 2.1 section 10.8.1).
     */
    public static function inlineBaselineOffset(Fragment $fragment, ?float $marginBottom = null, ?PlacementMemo $placements = null): float
    {
        $marginEdge = $fragment->bounds->height + ($marginBottom ?? (float) ($fragment->style['-renderer-margin-bottom'] ?? 0));

        return '1' === ($fragment->style['-renderer-replaced'] ?? null) ? $marginEdge : self::lineBaselineOffset($fragment, $placements) ?? $marginEdge;
    }

    /**
     * The baseline of the last line in an inline-level fragment, from its top, or null when it has none: the baseline of
     * an atomic inline without in-flow lines is then its bottom margin edge. A form control without lines such as a
     * checkbox takes the bottom of its border box.
     *
     * The placements of the layout, when given, keep it, so that it is found once per fragment.
     */
    private static function lineBaselineOffset(Fragment $fragment, ?PlacementMemo $placements = null): ?float
    {
        return null === $placements ? self::findLineBaselineOffset($fragment) : $placements->lineBaseline($fragment, static fn (Fragment $fragment, int|false|null &$via): ?float => self::findLineBaselineOffset($fragment, $placements, $via));
    }

    /**
     * @param int|false|null $via Set to what the baseline depends on besides the fragment, see PlacementMemo::lineBaseline()
     */
    private static function findLineBaselineOffset(Fragment $fragment, ?PlacementMemo $placements = null, int|false|null &$via = null): ?float
    {
        $via = null;
        if (isset($fragment->style['-renderer-ruby-baseline'])) {
            return (float) $fragment->style['-renderer-ruby-baseline'];
        }
        if (null !== $fragment->text) {
            return (float) ($fragment->style['-renderer-baseline'] ?? $fragment->bounds->height);
        }
        if (isset($fragment->style['-renderer-baseline']) && array_all($fragment->children, static fn (Fragment $child): bool => null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style))) {
            return (float) $fragment->style['-renderer-baseline'];
        }
        $alignsByText = self::alignsByText($fragment);
        if (null !== $offset = self::colorWellBaseline($fragment) ?? self::tableBaseline($fragment)) {
            return $offset;
        }
        $fieldset = $fragment->node instanceof \Dom\Element && 'fieldset' === $fragment->node->localName && Namespaces::HTML === $fragment->node->namespaceURI;
        // Like Chrome, a flex or a grid container takes the baseline of its first item, although it clips its overflow, and a
        // fieldset that of the first item of its anonymous content box, not its legend, or its bottom margin edge without one
        // and so does one in a block container, within its border box when it is a scroll container
        if (!$alignsByText && \in_array($fragment->style['display'] ?? '', ['inline-flex', 'inline-grid', 'flex', 'grid'], true)) {
            $container = $fieldset ? array_find($fragment->children, static fn (Fragment $child): bool => $child->node === $fragment->node) : $fragment;
            if (null !== $container && null !== $offset = self::itemBaseline($container, $fragment)) {
                $via = false;

                return !\in_array(ComputedValues::overflowAxis($fragment->style, true), ['visible', 'clip'], true) ? max(0.0, min($offset, $fragment->bounds->height)) : $offset;
            }
            if ($fieldset) {
                $via = false;

                return null;
            }
        }
        // Like Chrome, a button or a single-line text field keeps the baseline of its text although it clips its overflow: only a
        // block container that does takes its bottom margin edge
        // A fieldset keeps the baseline of the last line of its anonymous content box, its bottom margin edge without one
        // Overflow does not apply to an inline box, which is no block container: like Chrome, it keeps the baseline of its lines
        if ($alignsByText || self::inlineBox($fragment) || \in_array(ComputedValues::overflowAxis($fragment->style, true), ['visible', 'clip'], true)) {
            $block = 'inline' !== ($fragment->style['display'] ?? null);
            $container = $block;
            // and not that of its legend
            $contentBox = $fieldset ? array_find($fragment->children, static fn (Fragment $child): bool => $child->node === $fragment->node) : null;
            // Nor is the baseline of a box of an inline box aligned with the top or bottom of its line, unless no other has one
            $aligned = false;
            for ($pass = 0; $pass < 2 && (0 === $pass || $aligned); ++$pass) {
                for ($index = \count($fragment->children) - 1; $index >= 0; --$index) {
                    $child = $fragment->children[$index];
                    // The baseline of the last line, from which a raised or lowered fragment moved; an empty line is none, nor
                    // are the floats of a block container, nor a block without lines, such as a block-level image
                    // Nor is the box of a forced break, which the box of its line holds, nor, like Chrome, a block-level table
                    if (null !== $contentBox && $child !== $contentBox || null !== $child->topLayer || 'line-break' === ($child->style['display'] ?? null) || Box::isAbsolutelyPositioned($child->style) || $block && self::emptyInline($child) || $container && (self::floatsOnly($child) || self::blockLevelReplaced($child) || !str_starts_with($child->style['display'] ?? 'inline', 'inline') && null !== self::tableGrid($child))) {
                        continue;
                    }
                    if ($block && isset($child->style['-renderer-line-baseline'])) {
                        $via = $index;

                        return ($child->bounds->y - $fragment->bounds->y) + (float) $child->style['-renderer-line-baseline'] - (float) ($child->style['-renderer-relative-y'] ?? 0);
                    }
                    if (!$block && \in_array($child->style['vertical-align'] ?? 'baseline', ['top', 'bottom'], true)) {
                        if (0 === $pass) {
                            $aligned = true;
                            continue;
                        }
                        // but that of the line of the inline box, which it keeps
                        if (isset($child->style['-renderer-line-baseline'])) {
                            $via = $index;

                            return ($child->bounds->y - $fragment->bounds->y) + (float) $child->style['-renderer-line-baseline'] - (float) ($child->style['-renderer-relative-y'] ?? 0);
                        }
                    }
                    if (null !== $offset = $container && ($child === $contentBox || self::blockWithLines($child)) ? self::lineBaselineOffset($child, $placements) : self::inlineBaselineOffset($child, null, $placements)) {
                        $via = $index;

                        return ($child->bounds->y - $fragment->bounds->y) + $offset - (float) ($child->style['-renderer-relative-y'] ?? 0) + (float) ($child->style['-renderer-baseline-applied'] ?? 0);
                    }
                }
            }
            // An inline box that holds only a forced break has the baseline of the break
            for ($index = \count($fragment->children) - 1; !$block && $index >= 0; --$index) {
                if ('line-break' === ($fragment->children[$index]->style['display'] ?? null)) {
                    $via = $index;

                    return $fragment->children[$index]->bounds->y - $fragment->bounds->y + (float) $fragment->children[$index]->style['-renderer-baseline'];
                }
            }
        }
        // Like Chrome, a button without lines takes the bottom of its content box
        if ($alignsByText) {
            return $fragment->bounds->height - (float) ($fragment->style['padding-bottom'] ?? 0) - (\in_array($fragment->style['border-bottom-style'] ?? 'none', ['none', 'hidden'], true) ? 0.0 : (float) ($fragment->style['border-bottom-width'] ?? 0));
        }
        if (null === $fragment->pseudoElement && $fragment->node instanceof \Dom\Element && Namespaces::HTML === $fragment->node->namespaceURI && \in_array($fragment->node->localName, ['input', 'button', 'select', 'textarea', 'meter', 'progress'], true)) {
            // but one without its native look, as a block, its bottom margin edge
            return 'none' === ($fragment->style['appearance'] ?? 'auto') && 'input' === $fragment->node->localName && \in_array(strtolower($fragment->node->getAttribute('type') ?? ''), ['checkbox', 'radio'], true) ? null : $fragment->bounds->height;
        }

        return null;
    }

    /**
     * Whether a fragment is a non-atomic inline box.
     */
    private static function inlineBox(Fragment $fragment): bool
    {
        return 'inline' === ($fragment->style['display'] ?? null) && null === $fragment->text && !isset($fragment->style['-renderer-atomic-inline']) && !isset($fragment->style['-renderer-replaced']);
    }

    /**
     * Whether a fragment is a block of the flow whose baseline is that of its lines, which it may not have.
     */
    private static function blockWithLines(Fragment $fragment): bool
    {
        return null === $fragment->text && \in_array($fragment->style['display'] ?? 'block', ['block', 'flow-root', 'list-item'], true) && !isset($fragment->style['-renderer-replaced']) && \in_array(ComputedValues::overflowAxis($fragment->style, true), ['visible', 'clip'], true);
    }

    /**
     * Whether a fragment is a replaced element laid out as a block, which has no line.
     */
    private static function blockLevelReplaced(Fragment $fragment): bool
    {
        return '1' === ($fragment->style['-renderer-replaced'] ?? null) && \in_array($fragment->style['display'] ?? 'inline', ['block', 'list-item', 'flex', 'grid', 'table', 'flow-root'], true);
    }

    /**
     * Whether a fragment is a float, or an inline box holding floats alone.
     */
    private static function floatsOnly(Fragment $fragment): bool
    {
        if ('none' !== ($fragment->style['float'] ?? 'none')) {
            return true;
        }

        return 'inline' === ($fragment->style['display'] ?? null) && null === $fragment->text && $fragment->children && array_all($fragment->children, self::floatsOnly(...));
    }

    /**
     * The baseline of the first line in a fragment, from its top, or null when it has no line: the first in-flow text, an
     * inline-level box on that line, or the first baseline of a block in it. Like Chrome, that of a scroll container
     * stays inside its border box.
     */
    public static function firstBaselineOffset(Fragment $fragment): ?float
    {
        if ('1' === ($fragment->style['-renderer-replaced'] ?? null)) {
            return null;
        }
        if (null !== $offset = self::colorWellBaseline($fragment) ?? self::tableBaseline($fragment)) {
            return $offset;
        }
        if (null !== $fragment->text) {
            return (float) ($fragment->style['-renderer-baseline'] ?? $fragment->bounds->height);
        }
        if (!$fragment->children && isset($fragment->style['-renderer-baseline'])) {
            return (float) $fragment->style['-renderer-baseline'];
        }
        // Like Chrome, a flex or grid container takes the baseline of its first item, or the bottom of its border box
        if (\in_array($fragment->style['display'] ?? 'block', ['flex', 'inline-flex', 'grid', 'inline-grid'], true) && null !== $offset = self::itemBaseline($fragment, $fragment)) {
            return !\in_array(ComputedValues::overflowAxis($fragment->style, true), ['visible', 'clip'], true) ? max(0.0, min($offset, $fragment->bounds->height)) : $offset;
        }
        // The lines of a block container hold boxes; those of an inline box are parts of a line around it
        $container = 'inline' !== ($fragment->style['display'] ?? 'block');
        if (null === $first = self::firstChildBaseline($fragment->children, $container, \in_array($fragment->style['display'] ?? 'block', ['flex', 'inline-flex', 'grid', 'inline-grid'], true))) {
            return null;
        }
        $offset = $first[1] - $fragment->bounds->y;

        return $container && !\in_array(ComputedValues::overflowAxis($fragment->style, true), ['visible', 'clip'], true) ? min($offset, $fragment->bounds->height) : $offset;
    }

    /**
     * The first of some fragments that has a first baseline, from the one given, and that baseline on the page, or null
     * when none has: the fragments of a block container hold boxes, and those of an inline box parts of a line. A flex or
     * grid container takes a baseline from the border box of a replaced item.
     *
     * @param list<Fragment> $children
     *
     * @return array{int, float}|null
     */
    public static function firstChildBaseline(array $children, bool $container = true, bool $items = false, int $from = 0): ?array
    {
        for ($index = $from, $count = \count($children); $index < $count; ++$index) {
            $child = $children[$index];
            if (null !== $child->topLayer || 'line-break' === ($child->style['display'] ?? null) || Box::isAbsolutelyPositioned($child->style) || 'none' !== ($child->style['float'] ?? 'none') || $container && self::emptyInline($child)) {
                continue;
            }
            // A box of an inline box aligned with the top or bottom of the line keeps the baseline of the line of the inline box
            if (!$container && isset($child->style['-renderer-line-baseline']) && \in_array($child->style['vertical-align'] ?? 'baseline', ['top', 'bottom'], true)) {
                return [$index, $child->bounds->y + (float) $child->style['-renderer-line-baseline'] - (float) ($child->style['-renderer-relative-y'] ?? 0)];
            }
            $display = $child->style['display'] ?? 'block';
            $offset = match (true) {
                null !== $child->text, 'inline' === $display && '1' !== ($child->style['-renderer-replaced'] ?? null) => self::firstBaselineOffset($child),
                // A block-level replaced element has no line, and an inline one has the baseline of its bottom margin edge
                str_starts_with($display, 'inline') || '1' === ($child->style['-renderer-replaced'] ?? null) => !$items && self::blockLevelReplaced($child) ? null : self::inlineBaselineOffset($child),
                default => self::firstBaselineOffset($child),
            };
            if (null !== $offset) {
                return [$index, $child->bounds->y + $offset - (float) ($child->style['-renderer-relative-y'] ?? 0) + (float) ($child->style['-renderer-baseline-applied'] ?? 0)];
            }
        }

        return null;
    }

    /**
     * The grid of a table, the fragment itself or the one its captions are laid out around, or null for another fragment.
     */
    private static function tableGrid(Fragment $fragment): ?Fragment
    {
        if (\in_array($fragment->style['display'] ?? '', ['table', 'inline-table'], true)) {
            return $fragment;
        }
        foreach (null !== $fragment->text || 'inline' === ($fragment->style['display'] ?? 'inline') ? [] : $fragment->children as $child) {
            if ('table-grid' === $child->pseudoElement) {
                return $child;
            }
        }

        return null;
    }

    /**
     * Like Chrome's, the baseline of a table, from its top: that of its first row, where its cells aligned on the baseline
     * put their first lines, or without one the bottom of the lowest content box of its cells (CSS 2.1 section 17.5.3), or
     * the top of a first row without cells.
     * Null for a fragment that is no table, or a table without rows.
     */
    private static function tableBaseline(Fragment $fragment): ?float
    {
        if (null === $grid = self::tableGrid($fragment)) {
            return null;
        }
        // The first row: a part of the grid that is a row or has cells, or the first such part of a group of rows; anonymous
        // ones have no display of their own
        $isRow = static fn (Fragment $part): bool => 'table-row' === ($part->style['display'] ?? null) || array_any($part->children, static fn (Fragment $child): bool => 'table-cell' === ($child->style['display'] ?? null));
        $row = null;
        foreach ($grid->children as $part) {
            if (null !== $row = $isRow($part) ? $part : array_find($part->children, $isRow)) {
                break;
            }
        }
        $baseline = null;
        $bottom = null;
        foreach ($row->children ?? [] as $cell) {
            if ('table-cell' !== ($cell->style['display'] ?? null)) {
                continue;
            }
            $contentBottom = $cell->bounds->y + $cell->bounds->height - (float) ($cell->style['padding-bottom'] ?? 0) - (\in_array($cell->style['border-bottom-style'] ?? 'none', ['none', 'hidden'], true) ? 0.0 : (float) ($cell->style['border-bottom-width'] ?? 0));
            $bottom = max($bottom ?? $contentBottom, $contentBottom);
            if (null === $baseline && !\in_array($cell->style['vertical-align'] ?? 'baseline', ['top', 'middle', 'bottom'], true)) {
                $baseline = $cell->bounds->y + (self::firstBaselineOffset($cell) ?? $contentBottom - $cell->bounds->y);
            }
        }

        if (null === $bottom) {
            return null === $row ? null : $row->bounds->y - $fragment->bounds->y;
        }

        return ($baseline ?? $bottom) - $fragment->bounds->y;
    }

    /**
     * Whether a fragment is an inline box with nothing in it, which alone leaves its line empty.
     */
    private static function emptyInline(Fragment $fragment): bool
    {
        // Like Chrome, generated content without characters makes no line either
        return 'inline' === ($fragment->style['display'] ?? null) && null === $fragment->text && null === $fragment->image && null === $fragment->content && 0.0 === $fragment->bounds->width && !isset($fragment->style['-renderer-replaced']) && !isset($fragment->style['-renderer-atomic-inline']) && array_all($fragment->children, static fn (Fragment $child): bool => null !== $fragment->pseudoElement && '' === $child->text || self::emptyInline($child));
    }

    /**
     * The baseline of a flex or a grid container, from the top of the fragment given: that of the item firstItem() picks,
     * or the bottom of the border box of that item, or null without items.
     */
    private static function itemBaseline(Fragment $container, Fragment $fragment): ?float
    {
        if (null === $item = self::firstItem($container)) {
            return null;
        }

        return ($item->bounds->y - $fragment->bounds->y) + (('1' === ($item->style['-renderer-replaced'] ?? null) ? null : self::firstBaselineOffset($item)) ?? $item->bounds->height) - (float) ($item->style['-renderer-relative-y'] ?? 0) + (float) ($item->style['-renderer-baseline-applied'] ?? 0);
    }

    /**
     * The item of a flex or a grid container whose baseline is its own, as Chrome picks it: on the topmost line or row, the
     * first that aligns by its baseline, else the one at the start of the line, after a reversed direction or an order too.
     * An item with no baseline takes the bottom of its border box.
     */
    private static function firstItem(Fragment $fragment): ?Fragment
    {
        $items = [];
        $lineBottom = \INF;
        $top = \INF;
        foreach ($fragment->children as $child) {
            // A grid marks the item it takes its baseline from
            if (isset($child->style['-renderer-first-item'])) {
                return $child;
            }
            if (null === $child->topLayer && !Box::isAbsolutelyPositioned($child->style)) {
                $items[] = $child;
                $lineBottom = min($lineBottom, $child->bounds->y + $child->bounds->height);
                $top = min($top, $child->bounds->y);
            }
        }
        $rtl = 'rtl' === ($fragment->style['direction'] ?? 'ltr');
        $alignItems = $fragment->style['align-items'] ?? 'normal';
        $first = null;
        $firstKey = null;
        foreach ($items as $item) {
            // An item starts below the bottom of every item on the first line or row
            if ($item->bounds->y >= $lineBottom && $item->bounds->y > $top) {
                continue;
            }
            $align = $item->style['align-self'] ?? 'auto';
            $key = [\in_array('auto' === $align ? $alignItems : $align, ['baseline', 'first baseline'], true) ? 0 : 1, $rtl ? -($item->bounds->x + $item->bounds->width) : $item->bounds->x];
            if (null === $firstKey || $key < $firstKey) {
                $first = $item;
                $firstKey = $key;
            }
        }

        return $first;
    }

    /**
     * Like Chrome's, the baseline of a color well, which has no lines, is the bottom of its swatch, inside the paddings of
     * its swatch wrapper, 4px by default, in its content box.
     */
    private static function colorWellBaseline(Fragment $fragment): ?float
    {
        // The well itself, not the inline box and the text of its value inside
        if (null !== $fragment->pseudoElement || null !== $fragment->text || 'inline' === ($fragment->style['display'] ?? 'inline') || !$fragment->node instanceof \Dom\Element || 'input' !== $fragment->node->localName || Namespaces::HTML !== $fragment->node->namespaceURI || 'color' !== strtolower($fragment->node->getAttribute('type') ?? '')) {
            return null;
        }

        // whose swatch only the HTML user agent style sheet gives
        $style = $fragment->style;
        if (!isset($style['-renderer-swatch-insets'])) {
            return null;
        }
        $border = static fn (string $side): float => \in_array($style['border-'.$side.'-style'] ?? 'none', ['none', 'hidden'], true) ? 0.0 : (float) ($style['border-'.$side.'-width'] ?? 0);
        $top = $border('top') + (float) ($style['padding-top'] ?? 0);
        $bottom = $fragment->bounds->height - $border('bottom') - (float) ($style['padding-bottom'] ?? 0);
        $width = max(0.0, $fragment->bounds->width - $border('left') - $border('right') - (float) ($style['padding-left'] ?? 0) - (float) ($style['padding-right'] ?? 0));
        [$insetTop, $insetBottom] = \array_map(static fn (string $inset): float => str_ends_with($inset, '%') ? (float) $inset * $width / 100 : (float) $inset, explode(' ', $style['-renderer-swatch-insets']) + [1 => '4']);

        // The swatch takes what the paddings leave, if any
        return $top + $insetTop + max(0.0, $bottom - $top - $insetTop - $insetBottom);
    }

    private static function alignsByText(Fragment $fragment): bool
    {
        if (null !== $fragment->pseudoElement || !$fragment->node instanceof \Dom\Element || Namespaces::HTML !== $fragment->node->namespaceURI) {
            return false;
        }

        return ControlState::isButton($fragment->node) || 'input' === $fragment->node->localName && ControlState::isTextControl($fragment->node, strtolower($fragment->node->getAttribute('type') ?? 'text'));
    }

    /** @return array{float, float, TextMetrics} */
    public function lineStrut(FontStyle $font): array
    {
        $metrics = $this->units->measureText('', $font);
        $ascent = self::textBaseline($font, $metrics);

        return [$ascent, $font->lineHeight - $ascent, $metrics];
    }

    /**
     * @param array{float, float} $margins
     *
     * @return array{float, float, float, string, float, float, float, float, float}
     */
    public function inlineVerticalMetrics(Fragment $fragment, FontStyle $font, TextMetrics $metrics, array $style, array $margins = [0.0, 0.0], bool $emptyStrut = false): array
    {
        $align = $fragment->style['vertical-align'] ?? 'baseline';
        [$marginTop, $marginBottom] = $margins;
        $baseline = $marginTop + self::inlineBaselineOffset($fragment, 0.0 !== $marginBottom ? $marginBottom : null, $this->placements);
        $height = $marginTop + $fragment->bounds->height + $marginBottom;
        $childFont = $this->units->font($fragment->style, $style);
        if ($emptyStrut) {
            [$ascent, $descent, $childMetrics] = $this->lineStrut($childFont);
            $state = [$ascent, $descent, 0.0];
            // Those aligned with the top or bottom of the line that the fragment passes on to it are no part of its line
            $passesAligned = LineAlignment::passesAligned($fragment->style, $fragment->style['display'] ?? 'inline');
            foreach ($fragment->children as $child) {
                if (null === $child->topLayer && !Box::isAbsolutelyPositioned($child->style) && 'none' === ($child->style['float'] ?? 'none') && !($passesAligned && \in_array($child->style['vertical-align'] ?? 'baseline', ['top', 'bottom'], true))) {
                    $state = self::extendLineMetrics($state, $this->inlineVerticalMetrics($child, $childFont, $childMetrics, $fragment->style, [0.0, 0.0], true));
                }
            }
            $baseline = $marginTop + self::lineAscent($state);
            $height = $marginTop + $this->lineBoxHeight($state) + $marginBottom;
        }
        $before = -(float) ($fragment->style['-renderer-decoration-before'] ?? 0.0);
        $after = -(float) ($fragment->style['-renderer-decoration-after'] ?? 0.0);
        // The vertical padding and borders of an inline box overflow its line, as the decorated parts of a start-aligned
        // line do
        if (!isset($fragment->style['-renderer-decoration-before']) && null === $fragment->text && $fragment->children && 'inline' === ($fragment->style['display'] ?? null) && '1' !== ($fragment->style['-renderer-replaced'] ?? null)) {
            $before -= self::verticalDecoration($fragment, 'top');
            $after -= self::verticalDecoration($fragment, 'bottom');
        }

        $shift = match ($align) {
            // As browsers do: a third of the parent's font size plus one pixel up, a fifth plus one down, in 1/64 pixel units
            'super' => floor($font->size * 64 / 3) / 64 + 1,
            'sub' => -(floor($font->size * 64 / 5) / 64 + 1),
            // The midpoint of the box at half the parent's x-height above its baseline, an x-height of half the font size without one;
            // that of an inline box is the midpoint of its line height, without the padding and borders that overflow it
            // Like Chrome, in layout units: half the box's ascent less its descent truncated, half the x-height rounded
            'middle' => null === $this->layoutMetrics ? LayoutUnits::roundedUnit(($metrics->xHeight ?? $font->size / 2) / 2) - LayoutUnits::truncatedUnit(($baseline + $before - ($height + $after - $baseline)) / 2) : ($height - $before + $after) / 2 + ($metrics->xHeight ?? $font->size / 2) / 2 - $baseline,
            'text-top' => $metrics->ascent - $baseline,
            'text-bottom' => $height - $metrics->descent - $baseline,
            default => $this->units->length($align, $childFont->lineHeight, $childFont, 'vertical-align', true, false) ?? 0.0,
        };
        $applied = $this->layoutMetrics?->constrainLength($shift, 'vertical-align-'.$align, true) ?? $shift;

        return [$baseline, $shift, $applied, $align, $height, $marginTop, $marginBottom, $emptyStrut ? 0.0 : $before, $emptyStrut ? 0.0 : $after];
    }

    /**
     * Like Chrome's client rects, the box of a text run, a forced break or an inline box on a line spans the ascent and
     * descent of its font, and the vertical padding and borders of the box, not its line height: the box that the
     * background and outline of an inline box are painted over.
     *
     * @param bool $overLines Whether the box can be laid out over several lines as one fragment, as in a composed tree
     */
    public static function contentArea(Fragment $fragment, Rect $rect, bool $overLines = false): Rect
    {
        if (null !== $fragment->text || 'line-break' === ($fragment->style['display'] ?? null)) {
            return isset($fragment->style['-renderer-text-hit-top'], $fragment->style['-renderer-text-hit-height']) ? new Rect($rect->x, $rect->y + (float) $fragment->style['-renderer-text-hit-top'], $rect->width, (float) $fragment->style['-renderer-text-hit-height']) : $rect;
        }
        // The parts of a box cut on lines span it already, as does the area of a box holding only what it passes on to its line
        if (!$fragment->node instanceof \Dom\Element || !isset($fragment->style['-renderer-content-area']) || isset($fragment->style['-renderer-decoration-before']) || isset($fragment->style['-renderer-held-area'])) {
            return $rect;
        }
        // Laid out over several lines as one fragment, it spans them
        if ($overLines && self::spansLines($fragment)) {
            return $rect;
        }
        [$ascent, $descent, $snap] = \array_map(\floatval(...), explode(' ', $fragment->style['-renderer-content-area'])) + [2 => 0.0];
        $top = self::verticalDecoration($fragment, 'top');
        $baseline = self::inlineBaselineOffset($fragment);

        return new Rect($rect->x, $rect->y + ($baseline - $ascent + $snap - $top), $rect->width, $ascent + $descent + $top + self::verticalDecoration($fragment, 'bottom'));
    }

    /**
     * Whether the content of an inline fragment lies on more than one line: its last leaf on a line, a text, an atomic
     * inline or an empty box, starts below its first.
     */
    private static function spansLines(Fragment $fragment): bool
    {
        $first = $last = $fragment;
        while (self::holdsLeaves($first)) {
            $first = $first->children[0];
        }
        while (self::holdsLeaves($last)) {
            $last = $last->children[\count($last->children) - 1];
        }

        return $first !== $last && $last->bounds->y >= $first->bounds->y + $first->bounds->height;
    }

    /**
     * Whether a fragment is an inline box with fragments on its lines inside.
     */
    private static function holdsLeaves(Fragment $fragment): bool
    {
        return null === $fragment->text && $fragment->children && 'inline' === ($fragment->style['display'] ?? null);
    }

    /**
     * The vertical padding and borders of a fragment.
     */
    public static function verticalDecorations(Fragment $fragment): float
    {
        return self::verticalDecoration($fragment, 'top') + self::verticalDecoration($fragment, 'bottom');
    }

    public static function verticalDecoration(Fragment $fragment, string $side): float
    {
        return (float) ($fragment->style['padding-'.$side] ?? 0) + (\in_array($fragment->style['border-'.$side.'-style'] ?? 'none', ['none', 'hidden'], true) ? 0.0 : (float) ($fragment->style['border-'.$side.'-width'] ?? 0));
    }

    /**
     * The baseline of a line from its top: below the room that the tallest box aligned with its bottom adds above the
     * items aligned on the baseline.
     *
     * @param array{0: float, 1: float, 2: float, 3?: bool} $state
     */
    public static function lineAscent(array $state): float
    {
        return $state[0] + (($state[3] ?? false) ? max(0.0, $state[2] - $state[0] - $state[1]) : 0.0);
    }

    /** @param array{0: float, 1: float, 2: float, 3?: bool} $state */
    public function lineBoxHeight(array $state): float
    {
        $required = max(0.0, $state[0] + $state[1], $state[2]);

        return $this->layoutMetrics?->constrainLength($required, 'line-box-height', true) ?? $required;
    }
}
