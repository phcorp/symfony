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

use Symfony\Component\HtmlRenderer\Content\AtomicContent;
use Symfony\Component\HtmlRenderer\Content\FragmentableContentInterface;
use Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Exception\UnexpectedValueException;
use Symfony\Component\HtmlRenderer\Text\LineBreaks;

/** @internal */
final class InlineFormatting
{
    /**
     * Breaks undecorated inline descendants at the same text opportunities used
     * by line layout. Repeated ancestor boxes retain their document identity.
     *
     * @return list<Box>|null
     */
    public static function split(Box $box, bool $emergency = false, ?int &$remaining = null): ?array
    {
        if (isset($box->style['-renderer-decorated-continuation'])) {
            return null;
        }
        if ($box->replacedContent instanceof FragmentableContentInterface) {
            if (!\in_array($box->display, ['inline', 'inline-block'], true) || 'static' !== ($box->style['position'] ?? 'static') || 'none' !== ($box->style['float'] ?? 'none') || 'none' !== ($box->style['transform'] ?? 'none') || null !== $box->selection || null !== $box->topLayer || !\in_array($box->style['white-space'] ?? 'normal', ['normal', 'pre-line'], true) || !self::undecorated($box)) {
                return null;
            }
            if (!\in_array($box->style['outline-style'] ?? 'none', ['none', 'hidden'], true) && !\in_array($box->style['outline-width'] ?? 'medium', ['0', '0px'], true)) {
                return null;
            }
            foreach (['width', 'height', 'inline-size', 'block-size', 'aspect-ratio'] as $property) {
                if ('auto' !== ($box->style[$property] ?? 'auto')) {
                    return null;
                }
            }
            foreach (['min-width', 'min-height', 'min-inline-size', 'min-block-size'] as $property) {
                if (!\in_array($box->style[$property] ?? 'auto', ['auto', '0', '0px', '0%'], true)) {
                    return null;
                }
            }
            foreach (['max-width', 'max-height', 'max-inline-size', 'max-block-size'] as $property) {
                if ('none' !== ($box->style[$property] ?? 'none')) {
                    return null;
                }
            }
            if ('break-all' !== ($box->style['word-break'] ?? 'normal') && !($emergency && \in_array($box->style['overflow-wrap'] ?? '', ['anywhere', 'break-word'], true))) {
                return [$box];
            }
            $providers = $box->replacedContent->getInlineFragments();
            if (null === $providers) {
                return [$box];
            }
            if (!array_is_list($providers) || !$providers) {
                throw new UnexpectedValueException('Inline fragments must be a non-empty list of content providers.');
            }
            $remaining ??= 100000;
            if (\count($providers) > min($remaining, LayoutBudget::RUN)) {
                throw new LengthException('Inline fragmentation exceeds the box count limit.');
            }
            foreach ($providers as $provider) {
                if (!$provider instanceof ReplacedContentInterface) {
                    throw new UnexpectedValueException('Inline fragments must contain content providers.');
                }
            }
            $remaining -= \count($providers);

            return array_map(static fn ($provider): Box => new Box($box->node, 'inline-block', $box->style, [], null, null, null, $box->pseudoElement, null, null, null, new AtomicContent($provider)), $providers);
        }
        // Preserved spaces wrap too: their text is cut after them, unless a tab or a line break would need its line
        $preserved = \in_array($box->style['white-space'] ?? 'normal', ['pre-wrap', 'break-spaces'], true);
        if (!\in_array($box->display, ['inline', 'ruby'], true) || null !== $box->replacedContent || null !== $box->image || null !== $box->selection || null !== $box->topLayer || 'static' !== ($box->style['position'] ?? 'static') || 'none' !== ($box->style['transform'] ?? 'none') || !$preserved && !\in_array($box->style['white-space'] ?? 'normal', ['normal', 'pre-line'], true)) {
            return null;
        }
        if (!self::undecorated($box, true)) {
            return null;
        }
        if ($emergency && \in_array($box->style['overflow-wrap'] ?? '', ['anywhere', 'break-word'], true)) {
            $style = $box->style;
            $style['-renderer-emergency-break'] = '1';
        } else {
            $style = $box->style;
        }
        $parts = [];
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : null);
        if (null !== $text) {
            if ($preserved && strpbrk($text, "\t\r\n\f")) {
                return null;
            }
            $text = $preserved ? $text : (string) preg_replace('/[\t\r\n\f ]+/', ' ', $text);
            $tokens = LineBreaks::tokens($text, $box->style['word-break'] ?? 'normal');
            if ('break-spaces' === ($box->style['white-space'] ?? 'normal')) {
                $tokens = LineBreaks::breakSpaces($tokens);
            }
            if (isset($style['-renderer-emergency-break'])) {
                preg_match_all('/\\X/u', $text, $graphemes);
                $tokens = $graphemes[0];
            }
            if (!$box->children && 'break-all' !== ($box->style['word-break'] ?? 'normal') && 'none' !== ($box->style['hyphens'] ?? 'manual') && str_contains($text, "\u{00AD}")) {
                $remaining ??= 100000;
                $remaining -= \count($tokens);
                if ($remaining < 0) {
                    throw new LengthException('Inline fragmentation exceeds the box count limit.');
                }

                return [$box];
            }
            // Letter spacing goes on between the parts of one run: each part but the last knows the character after it
            $spaced = !preg_match('/^(?:normal|[+-]?0*\.?0*[a-z%]*)$/i', trim($style['letter-spacing'] ?? 'normal'));
            foreach ($tokens as $index => $token) {
                $remaining ??= 100000;
                if (--$remaining < 0) {
                    throw new LengthException('Inline fragmentation exceeds the box count limit.');
                }
                $next = $spaced && isset($tokens[$index + 1]) && preg_match('/^\X/u', $tokens[$index + 1], $grapheme) ? $grapheme[0] : null;
                $parts[] = new Box($box->node, $box->display, null !== $next ? $style + ['-renderer-letter-gap-next' => $next] : $style, [], $token, null, null, $box->pseudoElement);
            }
        }
        foreach ($box->children as $child) {
            $atomic = (null !== $child->image || null !== $child->replacedContent || \in_array($child->display, ['inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby-pair'], true)) && 'static' === ($child->style['position'] ?? 'static') && 'none' === ($child->style['float'] ?? 'none') && null === $child->topLayer;
            $children = $atomic && !$child->replacedContent instanceof FragmentableContentInterface ? [$child] : self::split($child, $emergency, $remaining);
            if (null === $children) {
                return null;
            }
            foreach ($children as $part) {
                $remaining ??= 100000;
                if (--$remaining < 0) {
                    throw new LengthException('Inline fragmentation exceeds the box count limit.');
                }
                $parts[] = new Box($box->node, $box->display, $style, [$part], null, null, null, $box->pseudoElement);
            }
        }

        return $parts ?: [$box];
    }

    /**
     * Whether two parts of a split box hold consecutive texts of the same text box, in the same wrappers.
     */
    public static function continues(Box $previous, Box $next): bool
    {
        while ($previous->node === $next->node && $previous->display === $next->display && $previous->pseudoElement === $next->pseudoElement && $previous->style === $next->style) {
            if (null !== $previous->text) {
                return null !== $next->text && !isset($previous->style['-renderer-emergency-break']) && !isset($previous->style['-renderer-letter-gap-next']);
            }
            if (null !== $next->text || 1 !== \count($previous->children) || 1 !== \count($next->children) || $previous->hasUnretainableParts() || $next->hasUnretainableParts()) {
                return false;
            }
            $previous = $previous->children[0];
            $next = $next->children[0];
        }

        return false;
    }

    /**
     * Whether the lines of a box hold no text that is put in another order than that of the source.
     *
     * Only the inline content of the box is on its lines, so the content of the blocks and atomic inlines in it is not looked at.
     */
    public static function keepsSourceOrder(Box $box, string $direction): bool
    {
        if ('rtl' === $direction) {
            return false;
        }
        $pending = [$box];
        while ($pending) {
            $part = array_pop($pending);
            $text = $part->text ?? ($part->node instanceof \Dom\Text ? $part->node->textContent : '');
            // The right-to-left scripts and the directional controls
            if ('rtl' === ($part->style['direction'] ?? 'ltr') || preg_match('/[\x{590}-\x{8FF}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFC}\x{10800}-\x{10FFF}\x{1E800}-\x{1EFFF}]/u', $text)) {
                return false;
            }
            // Blocks and atomic inlines lay out their own lines
            if ($part === $box || \in_array($part->display, ['inline', 'ruby'], true)) {
                array_push($pending, ...$part->children);
            }
        }

        return true;
    }

    /**
     * Puts the texts of parts that continue each other back in one part.
     *
     * @param list<Box> $parts At least one
     */
    public static function merge(array $parts): Box
    {
        $part = $parts[0];
        if (null !== $part->text) {
            return new Box($part->node, $part->display, $part->style, [], implode('', array_map(static fn (Box $part): string => $part->text, $parts)), null, null, $part->pseudoElement);
        }

        return new Box($part->node, $part->display, $part->style, [self::merge(array_map(static fn (Box $part): Box => $part->children[0], $parts))], null, null, null, $part->pseudoElement);
    }

    /**
     * Lifts preserved text breaks to the same formatting context without losing native wrappers.
     * The builder flag prevents a second search through ordinary text-only subtrees.
     *
     * @return list<Box>|null
     */
    public static function splitPreserved(Box $box, int &$remaining, \Closure $textPart): ?array
    {
        if (!isset($box->style['-renderer-preserved-breaks']) || 'inline' !== $box->display || null !== $box->image || null !== $box->replacedContent || null !== $box->topLayer || 'static' !== ($box->style['position'] ?? 'static') || 'none' !== ($box->style['float'] ?? 'none') || 'none' !== ($box->style['transform'] ?? 'none') || !self::undecorated($box, true)) {
            return null;
        }
        $style = $box->style;
        unset($style['-renderer-preserved-breaks']);
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : null);
        if (null !== $text && false !== strpbrk($text, "\t\r\n")) {
            $collapse = $style['white-space-collapse'] ?? 'preserve';
            $pattern = 'preserve-breaks' === $collapse ? '/(\r\n|[\r\n]|[ \t\f]+)/' : '/(\r\n|[\t\r\n])/';
            $count = preg_match_all('preserve-breaks' === $collapse ? '/\r\n|[\r\n]|[ \t\f]+|[^ \t\f\r\n]+/' : '/\r\n|[\t\r\n]|[^\t\r\n]+/', $text);
            if ($count > min($remaining, LayoutBudget::RUN)) {
                throw new LengthException('Preserved text exceeds the inline fragment limit.');
            }
            $tokens = preg_split($pattern, $text, -1, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY) ?: [];
            $parts = [];
            $offset = 0;
            $editable = null !== $box->selection || $box->node instanceof \Dom\Element && 'textarea' === $box->node->localName;
            foreach ($tokens as $index => $token) {
                $break = 'preserve-spaces' !== $collapse && \in_array($token, ["\n", "\r", "\r\n"], true);
                $emptyBefore = $editable && $break && (0 === $index || \in_array($tokens[$index - 1], ["\n", "\r", "\r\n"], true));
                $emptyAfter = $editable && $break && $index === \count($tokens) - 1;
                $remaining -= 1 + (int) $emptyBefore + (int) $emptyAfter;
                if ($remaining < 0) {
                    throw new LengthException('Preserved text exceeds the inline fragment limit.');
                }
                $length = LineBreaks::graphemeCount($token);
                if ($break) {
                    if ($emptyBefore) {
                        $parts[] = $textPart($box, $style, '', $offset, $offset, true);
                    }
                    $parts[] = new Box($box->node, 'line-break', $style);
                    if ($emptyAfter) {
                        $parts[] = $textPart($box, $style, '', $offset + $length, $offset + $length, true);
                    }
                } else {
                    $display = 'preserve-spaces' === $collapse && false !== strpbrk($token, "\t\r\n") || 'preserve-breaks' === $collapse && strspn($token, " \t\f") === \strlen($token) ? ' ' : $token;
                    if ($index > 0) {
                        unset($style['-renderer-collapse-leading-space']);
                    }
                    $partStyle = $style;
                    if ("\t" === $display) {
                        $partStyle['-renderer-tab-gap'] = '1';
                    }
                    $next = $tokens[$index + 1] ?? null;
                    $parts[] = $textPart($box, $partStyle, $display, $offset, $offset + $length, null === $next || \in_array($next, ["\n", "\r", "\r\n"], true));
                }
                $offset += $length;
            }

            return $parts;
        }
        $children = [];
        $split = false;
        foreach ($box->children as $child) {
            $parts = self::splitPreserved($child, $remaining, $textPart);
            $split = $split || null !== $parts;
            foreach ($parts ?? [$child] as $part) {
                $children[] = $part;
            }
        }
        if (!$split) {
            return null;
        }
        if (\count($children) > min($remaining, LayoutBudget::RUN)) {
            throw new LengthException('Preserved wrappers exceed the inline fragment limit.');
        }
        $remaining -= \count($children);
        $result = [];
        foreach ($children as $part) {
            $result[] = 'line-break' === $part->display ? new Box($box->node, 'line-break', $style) : new Box($box->node, $box->display, isset($part->style['-renderer-tab-gap']) ? array_replace($style, ['-renderer-tab-gap' => '1']) : $style, [$part], null, null, null, $box->pseudoElement, null, $box->borderImage, $box->anchor, null, $box->anchorReferences, $box->positionTries, $box->tableSpans);
        }

        return $result;
    }

    /**
     * Lifts in-flow block descendants out of an undecorated inline's visual box.
     * The semantic ancestry and inherited styles remain those of the native DOM.
     *
     * @return list<Box>|null
     */
    public static function splitBlocks(Box $box, int &$remaining): ?array
    {
        if ('inline' !== $box->display || null !== $box->text || null !== $box->image || null !== $box->replacedContent || null !== $box->selection || null !== $box->topLayer || 'static' !== ($box->style['position'] ?? 'static') || 'none' !== ($box->style['float'] ?? 'none') || 'none' !== ($box->style['transform'] ?? 'none')) {
            return null;
        }
        // Like Chrome, a decorated inline is sliced around its blocks, which take none of its edges
        $decorated = !self::undecorated($box);
        if ($decorated && (null !== $box->pseudoElement || null !== $box->borderImage || array_any(['opacity' => '1', 'filter' => 'none', 'isolation' => 'auto', 'box-shadow' => 'none', 'clip-path' => 'none', 'mask-image' => 'none'], static fn (string $initial, string $property): bool => $initial !== ($box->style[$property] ?? $initial)))) {
            return null;
        }
        $parts = $inline = [];
        $split = false;
        $blocks = false;
        $own = [];
        $flush = static function (array $inline, bool $preserveEmpty = false) use ($box, &$remaining, &$own): ?Box {
            if (!$inline && !$preserveEmpty) {
                return null;
            }
            if (--$remaining < 0) {
                throw new LengthException('Inline fragmentation exceeds the box count limit.');
            }

            return $own[] = new Box($box->node, $box->display, $box->style, $inline, null, null, null, $box->pseudoElement, null, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans);
        };
        foreach ($box->children as $child) {
            foreach (self::splitBlocks($child, $remaining) ?? [$child] as $part) {
                if ('line-break' === $part->display && ($decorated || '1' === ($box->style['-renderer-atomic-inline'] ?? null) || 'normal' !== ($box->style['unicode-bidi'] ?? 'normal'))) {
                    $inline[] = $part;
                    continue;
                }
                if ('initial-letter' === $part->display || !\in_array($part->display, ['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby', 'ruby-pair', 'none'], true) && 'none' === ($part->style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($part->style) && null === $part->topLayer) {
                    if (null !== $flushed = $flush($inline, 'line-break' === $part->display)) {
                        $parts[] = $flushed;
                    }
                    $inline = [];
                    $parts[] = $part;
                    $split = true;
                    $blocks = $blocks || 'line-break' !== $part->display;
                } else {
                    $inline[] = $part;
                }
            }
        }
        if (!$split || $decorated && !$blocks) {
            return null;
        }
        if (null !== $flushed = $flush($inline, $decorated)) {
            $parts[] = $flushed;
        }
        if (!$decorated || 'clone' === strtolower($box->style['box-decoration-break'] ?? $box->style['-webkit-box-decoration-break'] ?? 'slice')) {
            return $parts;
        }
        if (!\in_array($parts[0], $own, true) && null !== $first = $flush([], true)) {
            array_unshift($parts, $first);
        }
        $rtl = 'rtl' === ($box->style['direction'] ?? 'ltr');
        $last = array_key_last($parts);
        $sliced = [];
        foreach ($parts as $index => $part) {
            if (!\in_array($part, $own, true)) {
                $sliced[] = $part;
                continue;
            }
            if (0 !== $index && $last !== $index && !$part->children) {
                continue;
            }
            $style = $part->style;
            if (0 !== $index) {
                $style = self::withoutEdge($style, $rtl ? 'right' : 'left');
            }
            if ($last !== $index) {
                $style = self::withoutEdge($style, $rtl ? 'left' : 'right');
            }
            $sliced[] = new Box($part->node, $part->display, $style, $part->children, null, null, null, $part->pseudoElement, null, $part->borderImage, $part->anchor, $part->replacedContent, $part->anchorReferences, $part->positionTries, $part->tableSpans);
        }

        return $sliced;
    }

    private static function withoutEdge(array $style, string $side): array
    {
        $style['margin-'.$side] = $style['padding-'.$side] = $style['border-'.$side.'-width'] = '0px';

        return $style;
    }

    private static function undecorated(Box $box, bool $allowSolidBackground = false): bool
    {
        $backgroundDefaults = ['background-image' => 'none', 'background-position' => '0% 0%', 'background-size' => 'auto', 'background-repeat' => 'repeat', 'background-origin' => 'padding-box', 'background-clip' => 'border-box', 'background-attachment' => 'scroll'];
        foreach ($box->style as $property => $value) {
            if ($allowSolidBackground && ('background-color' === $property || isset($box->style['background-color']) && 'none' === ($box->style['background-image'] ?? null) && ('background' === $property || ($backgroundDefaults[$property] ?? null) === $value))) {
                continue;
            }
            if (\in_array($property, ['margin-top', 'margin-bottom', 'margin-block', 'margin-block-start', 'margin-block-end'], true)) {
                continue;
            }
            if (preg_match('/^(?:margin|padding|border)(?:-|$)/', $property) && !\in_array($value, ['none', 'hidden', 'currentcolor', 'currentColor'], true) && !preg_match('/^0(?:\.0+)?(?:px|em|rem|ch|lh|%)?(?:\s+0(?:\.0+)?(?:px|em|rem|ch|lh|%)?)*$/', $value) || str_starts_with($property, 'background') && '1' !== ($box->style['-renderer-highlight'] ?? null) && !\in_array($value, ['none', 'transparent'], true) || \in_array($property, ['opacity', 'filter', 'isolation'], true) && !\in_array($value, ['1', 'none', 'auto'], true)) {
                return false;
            }
        }

        return true;
    }

    public static function atomicInline(Box|Fragment $part): bool
    {
        return null !== $part->image || null !== ($part instanceof Box ? $part->replacedContent : $part->content)
            || \in_array($part instanceof Box ? $part->display : ($part->style['display'] ?? 'inline'), ['inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby-pair'], true);
    }

    public static function joins(Box $previous, Box $next): bool
    {
        $left = self::edge($previous, true);
        $right = self::edge($next, false);
        if (null === $left || null === $right || '' === $left[0] || '' === $right[0]) {
            return false;
        }
        foreach ([$left[1], $right[1]] as $style) {
            if (isset($style['-renderer-emergency-break']) || 'break-all' === ($style['word-break'] ?? '')) {
                return false;
            }
        }
        // A line may break after any space that white-space: break-spaces preserves
        if (' ' === $left[0] && 'break-spaces' === ($left[1]['white-space'] ?? null)) {
            return false;
        }

        return 1 === \count(LineBreaks::tokens($left[0].$right[0], $right[1]['word-break'] ?? $left[1]['word-break'] ?? 'normal'));
    }

    private static function edge(Box $box, bool $end): ?array
    {
        if ('inline' !== $box->display || null !== $box->replacedContent || null !== $box->image || 'static' !== ($box->style['position'] ?? 'static')) {
            return null;
        }
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : null);
        if (null !== $text && '' !== $text) {
            preg_match_all('/\\X/u', $text, $matches);

            return [$end ? end($matches[0]) : $matches[0][0], $box->style];
        }
        $children = $end ? array_reverse($box->children) : $box->children;
        foreach ($children as $child) {
            if ('inline' !== $child->display || null !== $child->image) {
                return null;
            }
            if (null !== $edge = self::edge($child, $end)) {
                return $edge;
            }
        }

        return null;
    }

    /** @return list<Box> */
    public static function collapseWhitespace(array $boxes, \Closure $copy, string $whiteSpace = 'normal'): array
    {
        $space = false;
        foreach ($boxes as $index => $box) {
            $boxes[$index] = self::collapseBoxWhitespace($box, $whiteSpace, $space, $copy);
        }

        return $boxes;
    }

    /**
     * A method rather than a closure calling itself: such a closure holds itself, and the layout engine behind $copy, until cycles are collected.
     */
    private static function collapseBoxWhitespace(Box $box, string $whiteSpace, bool &$space, \Closure $copy): Box
    {
        if ('none' === $box->display || null !== $box->topLayer || Box::isAbsolutelyPositioned($box->style) || 'none' !== ($box->style['float'] ?? 'none')) {
            return $box;
        }
        $whiteSpace = 'preserve-breaks' === ($box->style['white-space-collapse'] ?? null) ? 'pre-line' : ($box->style['white-space'] ?? $whiteSpace);
        if ('inline' !== $box->display || null !== $box->image || null !== $box->replacedContent || $box->node instanceof \Dom\Element && 'img' === $box->node->localName || !\in_array($whiteSpace, ['normal', 'nowrap', 'pre-line'], true)) {
            $space = false;

            return $box;
        }
        $style = $box->style;
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : null);
        if (null !== $text && '' !== $text) {
            $characters = 'pre-line' === $whiteSpace ? " \t\r\f" : " \t\r\n\f";
            if ($space && strspn($text, $characters) > 0) {
                $style['-renderer-collapse-leading-space'] = '1';
            }
            $space = strspn(substr($text, -1), $characters) > 0;
        }
        $children = [];
        foreach ($box->children as $child) {
            $children[] = self::collapseBoxWhitespace($child, $whiteSpace, $space, $copy);
        }
        if ($style === $box->style && $children === $box->children) {
            return $box;
        }

        return $copy($box, new Box($box->node, $box->display, $style, $children, $box->text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans));
    }

    public static function collapsibleWhitespace(Box $box, string $whiteSpace = 'normal'): bool
    {
        $whiteSpace = 'preserve-breaks' === ($box->style['white-space-collapse'] ?? null) ? 'pre-line' : ($box->style['white-space'] ?? $whiteSpace);
        if ('inline' !== $box->display || null !== $box->image || null !== $box->replacedContent || null !== $box->selection || !self::undecorated($box) || !\in_array($whiteSpace, ['normal', 'nowrap', 'pre-line'], true)) {
            return false;
        }
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : null);
        if (null !== $text) {
            $characters = 'pre-line' === $whiteSpace ? " \t\f" : " \t\r\n\f";

            return '' !== $text && strspn($text, $characters) === \strlen($text);
        }
        if (!$box->children) {
            return false;
        }
        foreach ($box->children as $child) {
            if (!self::collapsibleWhitespace($child, $whiteSpace)) {
                return false;
            }
        }

        return true;
    }

    public static function hasCollapsibleLeadingSpace(Box $box, string $whiteSpace = 'normal'): bool
    {
        return self::hasCollapsibleBoundarySpace($box, false, $whiteSpace);
    }

    public static function hasCollapsibleTrailingSpace(Box $box, string $whiteSpace = 'normal'): bool
    {
        return self::hasCollapsibleBoundarySpace($box, true, $whiteSpace);
    }

    public static function trimBoundary(Box $box, bool $end, string $whiteSpace = 'normal'): Box
    {
        $whiteSpace = 'preserve-breaks' === ($box->style['white-space-collapse'] ?? null) ? 'pre-line' : ($box->style['white-space'] ?? $whiteSpace);
        if (!\in_array($whiteSpace, ['normal', 'nowrap', 'pre-line'], true)) {
            return $box;
        }
        $characters = 'pre-line' === $whiteSpace ? " \t\f" : " \t\r\n\f";
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : null);
        $children = $box->children;
        if (null !== $text) {
            $text = $end ? rtrim($text, $characters) : ltrim($text, $characters);
        } elseif ($children) {
            $index = $end ? array_key_last($children) : array_key_first($children);
            $children[$index] = self::trimBoundary($children[$index], $end, $whiteSpace);
        }

        return new Box($box->node, $box->display, $box->style, $children, $text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans);
    }

    /**
     * The box without the spaces it ends with when they hang at the end of a line, as with white-space: pre-wrap, or
     * null when it has none.
     */
    public static function withoutHangingSpaces(Box $box): ?Box
    {
        // Spaces inside an atomic inline are on its own lines
        if ('pre-wrap' !== ($box->style['white-space'] ?? null) || 'inline' !== $box->display || null !== $box->image || null !== $box->replacedContent) {
            return null;
        }
        $text = $box->text;
        $children = $box->children;
        if (null !== $text) {
            if ('' === $text || ' ' !== $text[-1]) {
                return null;
            }
            $text = rtrim($text, ' ');
        } elseif ($children && null !== $last = self::withoutHangingSpaces($children[array_key_last($children)])) {
            $children[array_key_last($children)] = $last;
        } else {
            return null;
        }

        return new Box($box->node, $box->display, $box->style, $children, $text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans);
    }

    private static function hasCollapsibleBoundarySpace(Box $box, bool $end, string $whiteSpace): bool
    {
        $whiteSpace = 'preserve-breaks' === ($box->style['white-space-collapse'] ?? null) ? 'pre-line' : ($box->style['white-space'] ?? $whiteSpace);
        if ('inline' !== $box->display || null !== $box->image || null !== $box->replacedContent || !$end && null !== $box->selection || !self::undecorated($box) || null !== $box->topLayer || 'static' !== ($box->style['position'] ?? 'static') || !\in_array($whiteSpace, ['normal', 'nowrap', 'pre-line'], true)) {
            return false;
        }
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->textContent : null);
        if (null !== $text) {
            $characters = 'pre-line' === $whiteSpace ? " \t\f" : " \t\r\n\f";

            return '' !== $text && str_contains($characters, $text[$end ? -1 : 0]);
        }

        return $box->children && self::hasCollapsibleBoundarySpace($box->children[$end ? array_key_last($box->children) : 0], $end, $whiteSpace);
    }
}
