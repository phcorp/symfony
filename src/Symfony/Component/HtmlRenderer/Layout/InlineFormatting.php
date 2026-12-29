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
use Symfony\Component\HtmlRenderer\Css\ValueTokenizer;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Exception\UnexpectedValueException;
use Symfony\Component\HtmlRenderer\Text\LineBreaks;

/** @internal */
final class InlineFormatting
{
    /**
     * The characters of a text read for its first word: a longer word is at least as wide as its first characters.
     */
    private const FIRST_WORD_PREFIX = 64;

    // The sides whose border a property draws: none for a color
    private const BORDER_SIDES = [
        'border' => ['top', 'right', 'bottom', 'left'], 'border-width' => ['top', 'right', 'bottom', 'left'], 'border-style' => ['top', 'right', 'bottom', 'left'], 'border-color' => [],
        'border-top' => ['top'], 'border-top-width' => ['top'], 'border-top-style' => ['top'], 'border-top-color' => [],
        'border-right' => ['right'], 'border-right-width' => ['right'], 'border-right-style' => ['right'], 'border-right-color' => [],
        'border-bottom' => ['bottom'], 'border-bottom-width' => ['bottom'], 'border-bottom-style' => ['bottom'], 'border-bottom-color' => [],
        'border-left' => ['left'], 'border-left-width' => ['left'], 'border-left-style' => ['left'], 'border-left-color' => [],
    ];

    /**
     * The margins of an inline box above and below it, which are no edges of its lines.
     */
    private const BLOCK_MARGINS = ['margin-top' => true, 'margin-bottom' => true, 'margin-block' => true, 'margin-block-start' => true, 'margin-block-end' => true];

    /**
     * Its paddings and borders above and below it, which are no edges of its lines either.
     */
    private const BLOCK_EDGES = ['padding-top' => true, 'padding-bottom' => true, 'padding-block' => true, 'padding-block-start' => true, 'padding-block-end' => true, 'border-top' => true, 'border-top-width' => true, 'border-top-style' => true, 'border-top-color' => true, 'border-bottom' => true, 'border-bottom-width' => true, 'border-bottom-style' => true, 'border-bottom-color' => true, 'border-block' => true, 'border-block-width' => true, 'border-block-style' => true, 'border-block-color' => true, 'border-block-start' => true, 'border-block-start-width' => true, 'border-block-start-style' => true, 'border-block-start-color' => true, 'border-block-end' => true, 'border-block-end-width' => true, 'border-block-end-style' => true, 'border-block-end-color' => true];

    /**
     * The physical radii of a box, by its shorthand and each corner.
     */
    private const RADII = ['border-radius', 'border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius'];

    /**
     * The radii and the background layer properties other than the color and the image, which paint nothing without them.
     */
    private const BACKGROUND_SHAPE = ['border-radius' => true, 'border-top-left-radius' => true, 'border-top-right-radius' => true, 'border-bottom-right-radius' => true, 'border-bottom-left-radius' => true, 'border-start-start-radius' => true, 'border-start-end-radius' => true, 'border-end-start-radius' => true, 'border-end-end-radius' => true, 'background-position' => true, 'background-position-x' => true, 'background-position-y' => true, 'background-size' => true, 'background-repeat' => true, 'background-repeat-x' => true, 'background-repeat-y' => true, 'background-origin' => true, 'background-clip' => true, 'background-attachment' => true, 'background-blend-mode' => true];

    /**
     * The boxes of an atomic inline read for the positioned boxes it holds, past which it is taken to hold one.
     */
    private const ATOMIC_READS = 4096;

    /** The boxes whose texts at their edges decide the breaks around them, see edge() */
    private const TEXT_EDGES = ['inline', 'ruby', 'ruby-pair', 'ruby-base'];

    /**
     * Breaks undecorated inline descendants at the same text opportunities used
     * by line layout. Repeated ancestor boxes retain their document identity.
     *
     * @return list<Box>|null
     */
    public static function split(Box $box, bool $emergency = false, ?int &$remaining = null, ?PlacementMemo $memo = null): ?array
    {
        // The line of each box around a box splits it again: that it cannot be split is found once in a pass
        if ($emergency || null === $memo) {
            return self::splitUncached($box, $emergency, $remaining, $memo);
        }
        if (true === $memo->knownBoxFact('unsplittable', $box)) {
            return null;
        }
        $parts = self::splitUncached($box, false, $remaining, $memo);
        if (null === $parts) {
            $memo->boxFact('unsplittable', $box, static fn (): bool => true);
        }

        return $parts;
    }

    /**
     * @return list<Box>|null
     */
    private static function splitUncached(Box $box, bool $emergency, ?int &$remaining, ?PlacementMemo $memo): ?array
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

            return \array_map(static fn ($provider): Box => new Box($box->node, 'inline-block', $box->style, [], null, null, null, $box->pseudoElement, null, null, null, new AtomicContent($provider)), $providers);
        }
        // Preserved spaces wrap too: their text is cut after them, unless a tab or a line break would need its line
        $preserved = \in_array($box->style['white-space'] ?? 'normal', ['pre-wrap', 'break-spaces'], true);
        // Like Chrome, a <wbr> breaks the lines inside a box that does not wrap, which is cut into parts around it
        $breaksWords = 'nowrap' === ($box->style['white-space'] ?? 'normal') && null !== $memo && self::holdsWordBreak($box, $memo);
        if (!\in_array($box->display, ['inline', 'ruby'], true) || null !== $box->replacedContent || null !== $box->image || null !== $box->selection || null !== $box->topLayer || !\in_array($box->style['position'] ?? 'static', ['static', 'relative'], true) || 'none' !== ($box->style['transform'] ?? 'none') || !$preserved && !$breaksWords && !\in_array($box->style['white-space'] ?? 'normal', ['normal', 'pre-line'], true)) {
            return null;
        }
        // Like Chrome, a relatively positioned box moves each of its parts, and the vertical padding and borders of a box are
        // those of each of its parts, which a box with none at its sides is cut into as one without them is
        if (!self::undecorated($box, true, true, true)) {
            return null;
        }
        if ($emergency && \in_array($box->style['overflow-wrap'] ?? '', ['anywhere', 'break-word'], true)) {
            $style = $box->style;
            $style['-renderer-emergency-break'] = '1';
        } else {
            $style = $box->style;
        }
        $parts = [];
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->data : null);
        if (null !== $text) {
            if ($preserved && strpbrk($text, "\t\r\n\f")) {
                return null;
            }
            $text = $preserved ? $text : (string) preg_replace('/[\t\r\n\f ]+/', ' ', $text);
            $tokens = LineBreaks::tokens($text, $box->style['word-break'] ?? 'normal', $box->style['line-break'] ?? 'auto');
            if ('break-spaces' === ($box->style['white-space'] ?? 'normal')) {
                $tokens = LineBreaks::breakSpaces($tokens);
            }
            if (isset($style['-renderer-emergency-break'])) {
                preg_match_all('/\\X/u', $text, $graphemes);
                $tokens = $graphemes[0];
            }
            $softHyphens = !$box->children && 'break-all' !== ($box->style['word-break'] ?? 'normal') && 'none' !== ($box->style['hyphens'] ?? 'manual') && str_contains($text, "\u{00AD}");
            // Like Chrome, a line may also break after a soft hyphen, which shows a hyphen when it ends a line
            if ($softHyphens && !isset($style['-renderer-emergency-break'])) {
                $tokens = array_merge(...\array_map(static fn (string $token): array => preg_split('/(?<=\x{00AD})(?!$)/u', $token) ?: [$token], $tokens));
            } elseif ($softHyphens) {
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
        // An absolutely positioned box is a part of its own; a relatively positioned box that contains it spans its parts
        // from the first to the last, see LayoutEngine::inlineContainingBlock()
        $holdsOutOfFlow = !Containment::fixed($box->style);
        $group = [];
        foreach ($box->children as $child) {
            $atomic = (null !== $child->image || null !== $child->replacedContent || \in_array($child->display, ['inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby-pair'], true)) && 'static' === ($child->style['position'] ?? 'static') && 'none' === ($child->style['float'] ?? 'none') && null === $child->topLayer
                || $holdsOutOfFlow && Box::isAbsolutelyPositioned($child->style) && null === $child->topLayer;
            $children = $atomic && !$child->replacedContent instanceof FragmentableContentInterface ? [$child] : self::split($child, $emergency, $remaining, $memo);
            // Like Chrome, a box that does not wrap is one part among the others, which still break around it
            if (null === $children && self::unwrapped($child)) {
                $children = [$child];
            }
            if (null === $children) {
                return null;
            }
            foreach ($children as $part) {
                $remaining ??= 100000;
                if (--$remaining < 0) {
                    throw new LengthException('Inline fragmentation exceeds the box count limit.');
                }
                // A box that does not wrap is cut at its <wbr> only: its parts between them stay whole
                $group[] = $part;
                if (!$breaksWords || self::endsWithWordBreak($part)) {
                    $parts[] = new Box($box->node, $box->display, $style, $group, null, null, null, $box->pseudoElement);
                    $group = [];
                }
            }
        }
        if ($group) {
            $parts[] = new Box($box->node, $box->display, $style, $group, null, null, null, $box->pseudoElement);
        }

        return $parts ?: [$box];
    }

    /**
     * Whether an inline box only stays whole because it does not wrap: it goes on a line as one part, as its unsplit parent would.
     */
    private static function unwrapped(Box $box): bool
    {
        return 'inline' === $box->display && 'nowrap' === ($box->style['white-space'] ?? 'normal') && null === $box->image && null === $box->replacedContent && null === $box->selection && null === $box->topLayer
            && \in_array($box->style['position'] ?? 'static', ['static', 'relative'], true) && 'none' === ($box->style['float'] ?? 'none');
    }

    /**
     * Whether two parts of a split box hold consecutive texts of the same text box, in the same wrappers.
     */
    /**
     * Whether the style of an inline box may give it inline edges, a background image or a shadow, which cut it into one part
     * per line.
     */
    public static function mayDecorate(array $style): bool
    {
        return isset($style['padding-left']) || isset($style['padding-right']) || isset($style['border-left-width']) || isset($style['border-right-width']) || isset($style['border-left-style']) || isset($style['border-right-style']) || isset($style['margin-left']) || isset($style['margin-right']) || isset($style['background-image']) || self::castsShadow($style) || self::roundsSlicedPaint($style);
    }

    /**
     * Whether an inline box casts a box shadow, which Chrome casts from its parts laid end to end and clips at their cuts.
     */
    public static function castsShadow(array $style): bool
    {
        return isset($style['box-shadow']) && 'none' !== strtolower(trim($style['box-shadow']));
    }

    /**
     * Whether an inline box paints a background, which Chrome slices at the ends of its parts: its radii round it at the
     * ends of the box only, which cuts it into one part per line. An outline is drawn around each part whole, with its
     * radii, as are the parts of a box that is not cut.
     */
    public static function paintsBackground(array $style): bool
    {
        return !\in_array($style['background-color'] ?? 'transparent', ['transparent', 'none'], true) || !\in_array($style['background-image'] ?? 'none', ['none', 'transparent'], true)
            || !\in_array($style['background'] ?? 'none', ['none', 'transparent'], true);
    }

    /**
     * Whether an inline box rounds a background it paints.
     */
    public static function roundsSlicedPaint(array $style): bool
    {
        foreach (self::RADII as $property) {
            if (isset($style[$property]) && !preg_match('/^0(?:\.0+)?(?:px|em|rem|%)?(?:\s+0(?:\.0+)?(?:px|em|rem|%)?)*$/', $style[$property])) {
                return self::paintsBackground($style);
            }
        }

        return false;
    }

    /**
     * Whether an inline box holds, among its inline children or theirs, an inline box with inline edges or a background
     * image: like Chrome, it then goes on its lines in one part per line around the parts of that box, as a decorated box
     * does, however deep that box is. Found once for each box of a chain, as each box around it would walk it again.
     */
    public static function holdsDecorated(Box $box, PlacementMemo $memo): bool
    {
        return $memo->boxFact('holds decorated', $box, static fn (): bool => array_any($box->children, static fn (Box $part): bool => 'inline' === $part->display && null === $part->image && null === $part->replacedContent
            && (self::mayDecorate($part->style) && !self::undecorated($part, true, true, true) || self::holdsDecorated($part, $memo))));
    }

    /**
     * Whether an inline box holds a forced break among its inline descendants: a line break, or preserved text breaks its
     * builder flagged. Found once for each box of a chain.
     */
    public static function holdsLineBreak(Box $box, PlacementMemo $memo): bool
    {
        return $memo->boxFact('holds line break', $box, static fn (): bool => array_any($box->children, static fn (Box $part): bool => 'line-break' === $part->display || 'inline' === $part->display && null === $part->image && null === $part->replacedContent && (isset($part->style['-renderer-preserved-breaks']) || $part->children && self::holdsLineBreak($part, $memo))));
    }

    /**
     * Whether an inline box holds a <wbr> among its inline descendants, found once for each box of a chain.
     */
    private static function holdsWordBreak(Box $box, PlacementMemo $memo): bool
    {
        return $memo->holdsWordBreak($box, static fn (): bool => array_any($box->children, static fn (Box $child): bool => self::wordBreak($child->node, $child->pseudoElement) || 'inline' === $child->display && null === $child->image && null === $child->replacedContent && self::holdsWordBreak($child, $memo)));
    }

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
        // One part is merged already, whatever it holds: an atomic inline or an image holds no text to join
        if (1 === \count($parts)) {
            return $parts[0];
        }
        $part = $parts[0];
        if (null !== $part->text) {
            return new Box($part->node, $part->display, $part->style, [], implode('', \array_map(static fn (Box $part): string => $part->text ?? '', $parts)), null, null, $part->pseudoElement);
        }

        return new Box($part->node, $part->display, $part->style, [self::merge(\array_map(static fn (Box $part): Box => $part->children[0], $parts))], null, null, null, $part->pseudoElement);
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
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->data : null);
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
            // A preserved newline breaks the line in the box; a <br> keeps its box
            $result[] = 'line-break' === $part->display ? (isset($part->style['-renderer-forced-break']) ? $part : new Box($box->node, 'line-break', $style)) : new Box($box->node, $box->display, isset($part->style['-renderer-tab-gap']) ? array_replace($style, ['-renderer-tab-gap' => '1']) : $style, [$part], null, null, null, $box->pseudoElement, null, $box->borderImage, $box->anchor, null, $box->anchorReferences, $box->positionTries, $box->tableSpans);
        }

        return $result;
    }

    /**
     * Lifts in-flow block descendants out of an undecorated inline's visual box, and floats out of any inline box.
     * The semantic ancestry and inherited styles remain those of the native DOM.
     *
     * @return list<Box>|null
     */
    public static function splitBlocks(Box $box, int &$remaining): ?array
    {
        if ('inline' !== $box->display || null !== $box->text || null !== $box->image || null !== $box->replacedContent || null !== $box->selection || null !== $box->topLayer || !\in_array($box->style['position'] ?? 'static', ['static', 'relative'], true) || 'none' !== ($box->style['float'] ?? 'none') || 'none' !== ($box->style['transform'] ?? 'none')) {
            return null;
        }
        // Like Chrome, a decorated inline is sliced around its blocks, which take none of its edges
        $decorated = !self::undecorated($box);
        // A relatively positioned box, a group of opacity or filter, or one with a solid background or vertical padding only
        // moves, paints or pads each of its parts as it does a part per line: its forced breaks are lifted out of it, but not
        // its blocks, floats or positioned boxes, which it moves, groups or contains; like Chrome, a solid background alone
        // is sliced around them as the other decorations are
        $slices = false;
        if ($breaksOnly = (($relative = 'relative' === ($box->style['position'] ?? 'static')) || $decorated) && null === $box->pseudoElement && null === $box->borderImage && self::undecorated($box, true, true, true)) {
            $slices = $decorated && !$relative && self::undecorated($box, true, false, true) && !self::paintsWhole($box);
            $decorated = false;
        } elseif ($relative) {
            return null;
        }
        if ($decorated && (null !== $box->pseudoElement || null !== $box->borderImage || self::paintsWhole($box))) {
            return null;
        }
        $parts = $inline = $held = [];
        $split = $floats = false;
        $blocks = false;
        $firstFloat = null;
        $own = [];
        $piece = static function (array $inline) use ($box, &$remaining, &$own): Box {
            if (--$remaining < 0) {
                throw new LengthException('Inline fragmentation exceeds the box count limit.');
            }

            return $own[] = new Box($box->node, $box->display, $box->style, $inline, null, null, null, $box->pseudoElement, null, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans);
        };
        $flush = static fn (array $inline, bool $preserveEmpty = false): ?Box => $inline || $preserveEmpty ? $piece($inline) : null;
        $breakParts = $breaksOnly && 'rtl' === ($box->style['direction'] ?? 'ltr');
        // A box that casts a shadow keeps its breaks, where it is cut into parts that clip the shadow at their cuts
        $keepsBreaks = $decorated && !$breaksOnly || self::castsShadow($box->style) || '1' === ($box->style['-renderer-atomic-inline'] ?? null);
        foreach ($box->children as $child) {
            foreach (self::splitBlocks($child, $remaining) ?? [$child] as $part) {
                if ('line-break' === $part->display && $keepsBreaks) {
                    $inline[] = $part;
                    continue;
                }
                // In a right-to-left box, whose line puts its breaks in visual order, a break stays in a part of its own
                if ('line-break' === $part->display && $breakParts) {
                    if ($inline) {
                        $parts[] = $piece($inline);
                    }
                    $parts[] = $piece([$part]);
                    $inline = [];
                    $split = true;
                    continue;
                }
                // The blocks and floats of its inline boxes are lifted to it, the absolutely positioned boxes it contains are not
                if ($breaksOnly && 'line-break' !== $part->display && !$decorated) {
                    if (!self::inFlowInline($part)) {
                        if (!$slices) {
                            return null;
                        }
                        // The breaks lifted so far leave parts that it slices as it would have
                        $decorated = true;
                    }
                    $relative && $held[] = $part;
                }
                // A float belongs to the block around the inline, and goes on the line where it is met (CSS 2.1 section 9.5.1)
                if ('none' !== ($part->style['float'] ?? 'none') && !\in_array($part->display, ['none', 'initial-letter'], true) && !Box::isAbsolutelyPositioned($part->style) && null === $part->topLayer) {
                    if (null !== $flushed = $flush($inline)) {
                        $parts[] = $flushed;
                    }
                    $inline = [];
                    $firstFloat ??= \count($parts);
                    $parts[] = $part;
                    $split = $floats = true;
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
        if (!$split || $decorated && !$blocks && !$floats) {
            return null;
        }
        // Only a box with breaks to lift looks for the positioned boxes it contains, each box read counting against the parts
        foreach ($held as $part) {
            if (self::holdsPositioned($part, $remaining)) {
                return null;
            }
        }
        if (null !== $flushed = $flush($inline, $decorated)) {
            $parts[] = $flushed;
        }
        if (!$own && null !== $firstFloat) {
            // Like Chrome, an inline holding nothing but floats keeps a box where its first float was met; one holding more
            // has no box beside its floats, so that the floats of nested inlines leave a single box to each ancestor
            array_splice($parts, $firstFloat, 0, [$piece([])]);
        }
        if (!$decorated && $blocks) {
            // Like Chrome, the inline keeps a box before its first block and after its last, on lines of their own empty when
            // they hold only collapsible spaces, so that it has client rects and stays focusable
            if (!\in_array($parts[0], $own, true)) {
                array_unshift($parts, $piece([]));
            } elseif (self::collapsibleWhitespace($parts[0])) {
                $parts[0] = $piece([]);
            }
            if (!\in_array($parts[$last = array_key_last($parts)], $own, true)) {
                $parts[] = $piece([]);
            } elseif (self::collapsibleWhitespace($parts[$last])) {
                $parts[$last] = $piece([]);
            }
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

    /**
     * Whether an inline box paints as a group or with a shadow, which a box sliced around its blocks cannot.
     */
    private static function paintsWhole(Box $box): bool
    {
        return array_any(['opacity' => '1', 'filter' => 'none', 'isolation' => 'auto', 'box-shadow' => 'none', 'clip-path' => 'none', 'mask-image' => 'none'], static fn (string $initial, string $property): bool => $initial !== ($box->style[$property] ?? $initial));
    }

    private static function withoutEdge(array $style, string $side): array
    {
        $style['margin-'.$side] = $style['padding-'.$side] = $style['border-'.$side.'-width'] = '0px';

        return $style;
    }

    private static function undecorated(Box $box, bool $allowSolidBackground = false, bool $allowGroups = false, bool $allowVerticalEdges = false): bool
    {
        $paintsNoBackground = null;
        $backgroundDefaults = ['background-image' => 'none', 'background-position' => '0% 0%', 'background-size' => 'auto', 'background-repeat' => 'repeat', 'background-origin' => 'padding-box', 'background-clip' => 'border-box', 'background-attachment' => 'scroll'];
        foreach ($box->style as $property => $value) {
            if ($allowSolidBackground && ('background-color' === $property || isset($box->style['background-color']) && 'none' === ($box->style['background-image'] ?? null) && ('background' === $property || ($backgroundDefaults[$property] ?? null) === $value))) {
                continue;
            }
            // Like Chrome, a box without a background color or image paints no background: a radius, which rounds that background
            // or the borders that decorate on their own, and the other layer properties of that background decorate nothing; an
            // outline around a part goes around it whole, as it does around each line of the box when it is not cut
            if (isset(self::BACKGROUND_SHAPE[$property]) && ($paintsNoBackground ??= !self::paintsBackground($box->style))) {
                continue;
            }
            // The margin shorthand is read by its sides, of which only the inline ones are edges of the line
            if (isset(self::BLOCK_MARGINS[$property]) || 'margin' === $property && isset($box->style['margin-left'], $box->style['margin-right']) || $allowVerticalEdges && (isset(self::BLOCK_EDGES[$property]) || 'padding' === $property && isset($box->style['padding-left'], $box->style['padding-right']))) {
                continue;
            }
            // A logical edge is read by the physical side it gives its value to when it wins the cascade, as the padding a list
            // keeps from the user agent style sheet under an author's padding: 0; the table properties that an inline box
            // inherits are no edges
            if (
                preg_match('/^(?:margin|padding|border)(?:-(?!inline|block|collapse|spacing)|$)/', $property)
                    && !\in_array($value, ['none', 'hidden', 'currentcolor', 'currentColor'], true)
                    && !preg_match('/^0(?:\.0+)?(?:px|em|rem|ch|lh|%)?(?:\s+0(?:\.0+)?(?:px|em|rem|ch|lh|%)?)*$/', $value)
                    // Like Chrome, a border side is drawn only with a style and a width, and its color draws nothing on its own
                    && (null === ($sides = self::BORDER_SIDES[$property] ?? null) || array_any($sides, static fn (string $side): bool => self::drawsBorder($box->style, $side)))
                || str_starts_with($property, 'background')
                    && '1' !== ($box->style['-renderer-highlight'] ?? null)
                    && !\in_array($value, ['none', 'transparent'], true)
                || !$allowGroups && \in_array($property, ['opacity', 'filter', 'isolation'], true)
                    && !\in_array($value, ['1', 'none', 'auto'], true)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a side of a box draws a border: one with a style that shows and a width other than zero, medium by default.
     *
     * @param array<string, string> $style
     */
    private static function drawsBorder(array $style, string $side): bool
    {
        $index = ['top' => 0, 'right' => 1, 'bottom' => 2, 'left' => 3][$side];
        $borderStyle = $style['border-'.$side.'-style'] ?? self::sideValue($style['border-style'] ?? null, $index);
        // A border shorthand that the cascade did not expand to the sides
        if (null === $borderStyle && isset($style['border'])) {
            return !preg_match('/^(?:none|hidden|0(?:\.0+)?[a-z%]*)$/i', trim($style['border']));
        }

        return !\in_array(strtolower($borderStyle ?? 'none'), ['none', 'hidden'], true)
            && !preg_match('/^0(?:\.0+)?[a-z%]*$/i', $style['border-'.$side.'-width'] ?? self::sideValue($style['border-width'] ?? null, $index) ?? 'medium');
    }

    /**
     * The value of a side in a shorthand of one to four values, from the top clockwise.
     */
    private static function sideValue(?string $value, int $index): ?string
    {
        if (null === $value) {
            return null;
        }
        $values = ValueTokenizer::split($value);

        return [$values[0] ?? null, $values[1] ?? $values[0] ?? null, $values[2] ?? $values[0] ?? null, $values[3] ?? $values[1] ?? $values[0] ?? null][$index];
    }

    /**
     * Whether a box is an inline box on the lines of its parent: a floated or absolutely positioned one is a block container,
     * whose lines are its own.
     */
    public static function inlineBox(Box $box): bool
    {
        return \in_array($box->display, ['inline', 'ruby'], true) && 'none' === ($box->style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($box->style);
    }

    /**
     * Whether a box goes on the line with the inline content around it: not a block, a float or a positioned box.
     */
    private static function inFlowInline(Box $box): bool
    {
        return \in_array($box->display, ['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby', 'ruby-pair', 'none'], true) && 'none' === ($box->style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($box->style) && null === $box->topLayer;
    }

    /**
     * Whether a box holds an absolutely positioned box, or one in the top layer, whose containing block a relatively
     * positioned box around it would be, also in its atomic inlines, but not one of a positioned or transformed box in it:
     * each inline box read counts against the parts the layout may cut, and nested relatively positioned boxes read each
     * box once; an atomic inline is read on its own, as atomicHoldsPositioned() reads it.
     */
    private static function holdsPositioned(Box $box, int &$remaining): bool
    {
        $pending = [$box];
        while ($pending) {
            if (--$remaining < 0) {
                throw new LengthException('Inline fragmentation exceeds the box count limit.');
            }
            $part = array_pop($pending);
            if (Box::isAbsolutelyPositioned($part->style) || null !== $part->topLayer) {
                return true;
            }
            if ('inline' !== $part->display || null !== $part->image || null !== $part->replacedContent) {
                if (self::atomicHoldsPositioned($part)) {
                    return true;
                }
            } elseif ('static' === ($part->style['position'] ?? 'static') && 'none' === ($part->style['transform'] ?? 'none')) {
                array_push($pending, ...$part->children);
            }
        }

        return false;
    }

    /**
     * Whether an atomic inline holds an absolutely positioned box, or one in the top layer, whose containing block a
     * relatively positioned box around it would be. Its boxes are not cut on lines, and count against none of their parts:
     * the read is bounded, and a box too large to read is taken as holding one, which keeps the box around it whole.
     */
    private static function atomicHoldsPositioned(Box $box): bool
    {
        $pending = [$box];
        for ($reads = self::ATOMIC_READS; $pending; --$reads) {
            $part = array_pop($pending);
            if ($reads <= 0 || Box::isAbsolutelyPositioned($part->style) || null !== $part->topLayer) {
                return true;
            }
            if ('static' === ($part->style['position'] ?? 'static') && 'none' === ($part->style['transform'] ?? 'none')) {
                array_push($pending, ...$part->children);
            }
        }

        return false;
    }

    public static function atomicInline(Box|Fragment $part): bool
    {
        return null !== $part->image || null !== ($part instanceof Box ? $part->replacedContent : $part->content)
            || \in_array($part instanceof Box ? $part->display : ($part->style['display'] ?? 'inline'), ['inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby-pair'], true);
    }

    /**
     * How far a relatively positioned box moves from where its line put it.
     */
    public static function relativeX(Fragment $fragment): float
    {
        return (float) ($fragment->style['-renderer-relative-x'] ?? 0.0);
    }

    public static function joins(Box $previous, Box $next): bool
    {
        $left = self::edge($previous, true);
        $right = self::edge($next, false);
        if (null === $left || null === $right || '' === $left[0] || '' === $right[0]) {
            return false;
        }
        foreach ([$left[1], $right[1]] as $style) {
            if (isset($style['-renderer-emergency-break'])) {
                return false;
            }
        }
        // A line may break after any space that white-space: break-spaces preserves
        if (str_ends_with($left[0], ' ') && 'break-spaces' === ($left[1]['white-space'] ?? null)) {
            return false;
        }
        // A line may break after a soft hyphen of text that wraps
        if (str_ends_with($left[0], "\u{00AD}") && 'none' !== ($left[1]['hyphens'] ?? 'manual') && !\in_array($left[1]['white-space'] ?? 'normal', ['nowrap', 'pre'], true)) {
            return false;
        }
        // A space that does not wrap is no break opportunity, whatever follows it (CSS Text 3 section 5.1)
        if (str_ends_with($left[0], ' ') && \in_array($left[1]['white-space'] ?? 'normal', ['nowrap', 'pre'], true) && !str_starts_with($right[0], ' ')) {
            return true;
        }
        // Like Chrome, a space a box starts with that collapses into the space before it is gone: the line may break after
        // that space, before the box, when it wraps and holds more than spaces
        if (str_starts_with($right[0], ' ') && isset($right[1]['-renderer-collapse-leading-space']) && !\in_array($left[1]['white-space'] ?? 'normal', ['nowrap', 'pre'], true) && !self::collapsibleWhitespace($next)) {
            return false;
        }
        // Like Chrome, a <wbr> lets the line break after it also before a collapsible space, which a zero width space does not
        if ("\u{200B}" === $left[0] && str_starts_with($right[0], ' ') && \in_array($right[1]['white-space'] ?? 'normal', ['normal', 'nowrap', 'pre-line'], true) && self::endsWithWordBreak($previous)) {
            return false;
        }
        // Like Chrome, a collapsible space after text that wraps lets the line break before it, whatever its own white-space
        if (str_starts_with($right[0], ' ') && 'nowrap' === ($right[1]['white-space'] ?? null) && !\in_array($left[1]['white-space'] ?? 'normal', ['nowrap', 'pre'], true)) {
            return false;
        }

        // Between letters of a script written without spaces, a dictionary decides from the words on both sides
        if ('normal' === ($left[1]['word-break'] ?? 'normal') && 'anywhere' !== ($left[1]['line-break'] ?? 'auto') && \ord($right[0][0]) >= 0xE0 && LineBreaks::complexBoundary($left[0], $right[0]) && null !== ($before = self::endingText($previous)) && null !== ($after = self::startingText($next))
            && null !== $break = LineBreaks::dictionaryBreak(self::boxText($before), self::boxText($after))) {
            return !$break;
        }

        // Like Chrome, the word-break and line-break of the text before the boundary decide it
        return LineBreaks::joins($left[0], $right[0], $left[1]['word-break'] ?? 'normal', $left[1]['line-break'] ?? 'auto');
    }

    /**
     * The start of the first word of the text an inline box starts with, up to its first break opportunity or to its
     * first soft hyphen where the line may break, as a part of that text, or null when the edges before it may take less
     * room than none, or when a dictionary may hyphenate a word that goes on past the text read.
     * Only the first characters of the text are read.
     *
     * @param \Closure(string, Box): string $hyphenate Puts soft hyphens where the line may hyphenate a text of a box, and
     *                                                 takes out those where it may not
     */
    public static function firstWord(Box $box, \Closure $hyphenate): ?Box
    {
        for ($start = $box; null === $start->text && !$start->node instanceof \Dom\Text; $start = $start->children[0]) {
            if ('inline' !== $start->display || !$start->children || null !== $start->image || null !== $start->replacedContent || !self::keepsFirstWord($start->style)) {
                return null;
            }
        }
        if ('inline' !== $start->display || !self::keepsFirstWord($start->style)) {
            return null;
        }
        if (null !== $start->text) {
            $text = mb_substr($start->text, 0, self::FIRST_WORD_PREFIX, 'UTF-8');
        } elseif ($start->node instanceof \Dom\Text) {
            $text = $start->node->substringData(0, self::FIRST_WORD_PREFIX);
        } else {
            return null;
        }
        $text = (string) preg_replace('/[\t\r\n\f ]+/', ' ', $text);
        $hyphenated = $hyphenate($text, $start);
        $token = LineBreaks::tokens($hyphenated, $start->style['word-break'] ?? 'normal', $start->style['line-break'] ?? 'auto')[0] ?? '';
        // A dictionary may place the hyphens of a word that goes on past the text read, or into the next box, elsewhere than
        // in the whole word
        if (\strlen($token) === \strlen($hyphenated) && 'auto' === ($start->style['hyphens'] ?? 'manual')) {
            return null;
        }
        // The line may break after the soft hyphen, or keep the word whole: the start before it is as narrow as either
        if (false !== $hyphen = strpos($token, "\u{00AD}")) {
            $token = substr($token, 0, $hyphen);
        }
        $word = rtrim($token, ' ');

        return '' === $word ? null : new Box($start->node, $start->display, $start->style, [], $word, null, null, $start->pseudoElement);
    }

    /**
     * Whether a box keeps the first word of its text as wide as alone, with no letter spacing or negative inline margin
     * that would make it take less room alone than in its line.
     *
     * @param array<string, string> $style
     */
    private static function keepsFirstWord(array $style): bool
    {
        return !str_starts_with($style['margin-left'] ?? '', '-')
            && !str_starts_with($style['margin-right'] ?? '', '-')
            && 1 === preg_match('/^(?:normal|[+-]?0*\.?0*[a-z%]*)$/i', trim($style['letter-spacing'] ?? 'normal'));
    }

    /**
     * The last two graphemes of the text an inline box ends with, and the style of the box holding them.
     *
     * @return array{string, array<string, string>}|null
     */
    public static function lastText(Box $box): ?array
    {
        return self::edge($box, true);
    }

    /**
     * The first grapheme of the text an inline box starts with, and the style of the box holding it.
     *
     * @return array{string, array<string, string>}|null
     */
    public static function firstText(Box $box): ?array
    {
        return self::edge($box, false);
    }

    /**
     * The style of the text an inline box ends with when that text ends with a soft hyphen after which a line may break,
     * showing a hyphen, or null.
     *
     * @return array<string, string>|null
     */
    public static function softHyphenEnd(Box $box): ?array
    {
        if (null === $box = self::endingText($box)) {
            return null;
        }
        // The end of a text node is read without copying its data
        $end = null !== $box->text ? str_ends_with($box->text, "\u{00AD}") : $box->node instanceof \Dom\Text && "\u{00AD}" === $box->node->substringData($box->node->length - 1, 1);

        return $end && 'none' !== ($box->style['hyphens'] ?? 'manual') && !\in_array($box->style['white-space'] ?? 'normal', ['nowrap', 'pre'], true) ? $box->style : null;
    }

    private static function boxText(Box $box): string
    {
        return $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->data : '');
    }

    /**
     * The box of the text an inline box starts with, the one firstText() reads.
     */
    private static function startingText(Box $box): ?Box
    {
        if ('inline' !== $box->display || null !== $box->replacedContent || null !== $box->image || !\in_array($box->style['position'] ?? 'static', ['static', 'relative'], true)) {
            return null;
        }
        if (null !== $box->text ? '' !== $box->text : $box->node instanceof \Dom\Text && $box->node->length > 0) {
            return $box;
        }
        foreach ($box->children as $child) {
            if ('inline' !== $child->display || null !== $child->image) {
                return null;
            }
            if (null !== $start = self::startingText($child)) {
                return $start;
            }
        }

        return null;
    }

    /**
     * The box of the text an inline box ends with, the one lastText() reads.
     */
    private static function endingText(Box $box): ?Box
    {
        if ('inline' !== $box->display || null !== $box->replacedContent || null !== $box->image || !\in_array($box->style['position'] ?? 'static', ['static', 'relative'], true)) {
            return null;
        }
        if (null !== $box->text ? '' !== $box->text : $box->node instanceof \Dom\Text && $box->node->length > 0) {
            return $box;
        }
        for ($index = \count($box->children) - 1; $index >= 0; --$index) {
            $child = $box->children[$index];
            if ('inline' !== $child->display || null !== $child->image) {
                return null;
            }
            if (null !== $end = self::endingText($child)) {
                return $end;
            }
        }

        return null;
    }

    /**
     * The last two graphemes of a text, found in its end alone when a character of a grapheme of its own comes before them.
     */
    private static function lastGraphemes(string $text): string
    {
        if (\strlen($text) > 32) {
            $tail = substr($text, -32);
            // From the first character that starts in the tail
            for ($start = 0; $start < 3 && 0x80 === (\ord($tail[$start]) & 0xC0); ++$start) {
            }
            $tail = substr($tail, $start);
            // An ASCII character other than a carriage return ends any grapheme before it, whatever precedes the tail
            if (preg_match_all('/\\X/u', $tail, $matches) && \count($matches[0]) >= 3 && \ord($last = $matches[0][\count($matches[0]) - 3][0]) < 0x80 && "\r" !== $last) {
                return implode('', \array_slice($matches[0], -2));
            }
        }
        preg_match_all('/\\X/u', $text, $matches);

        return implode('', \array_slice($matches[0], -2));
    }

    /**
     * Whether a box or fragment is that of a <wbr>, which Chrome lays out as a zero width space.
     */
    public static function wordBreak(?\Dom\Node $node, ?string $pseudoElement): bool
    {
        return $node instanceof \Dom\HTMLElement && 'wbr' === $node->localName && null === $pseudoElement;
    }

    /**
     * Whether a box is a <wbr>, or an inline box that ends with one, as the parts of the boxes cut around it do.
     */
    public static function endsWithWordBreak(Box $box): bool
    {
        while (!self::wordBreak($box->node, $box->pseudoElement)) {
            if (!$box->children || 'inline' !== $box->display) {
                return false;
            }
            $box = $box->children[array_key_last($box->children)];
        }

        return true;
    }

    private static function edge(Box $box, bool $end): ?array
    {
        if (!\in_array($box->display, self::TEXT_EDGES, true) || null !== $box->replacedContent || null !== $box->image || !\in_array($box->style['position'] ?? 'static', ['static', 'relative'], true)) {
            return null;
        }
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->data : null);
        if (null !== $text && '' !== $text) {
            // Two characters before a break: the one before the last can decide it
            return [$end ? self::lastGraphemes($text) : (preg_match('/\\X/u', $text, $match) ? $match[0] : ''), $box->style];
        }
        // Like Chrome, a <wbr> is a zero width space: the line may break after it, not before, and so may it after the part
        // of a ruby pair broken at the end of its line, see RubyColumn
        if (self::wordBreak($box->node, $box->pseudoElement) || $end && isset($box->style['-renderer-ruby-break'])) {
            return ["\u{200B}", $box->style];
        }
        // Like Chrome, the texts of the bases of ruby pairs decide the breaks between them, not their annotations
        $children = 'ruby-pair' === $box->display ? \array_slice($box->children, 0, 1) : $box->children;
        foreach ($end ? array_reverse($children) : $children as $child) {
            if (!\in_array($child->display, self::TEXT_EDGES, true) || null !== $child->image) {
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
        // Like Chrome, the spaces that start the first line collapse, also after the edges of empty inline boxes
        $space = true;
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
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->data : null);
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

        return $copy($box, $box->with($style, $children));
    }

    public static function collapsibleWhitespace(Box $box, string $whiteSpace = 'normal'): bool
    {
        $whiteSpace = 'preserve-breaks' === ($box->style['white-space-collapse'] ?? null) ? 'pre-line' : ($box->style['white-space'] ?? $whiteSpace);
        if ('inline' !== $box->display || null !== $box->image || null !== $box->replacedContent || null !== $box->selection || !\in_array($whiteSpace, ['normal', 'nowrap', 'pre-line'], true)) {
            return false;
        }
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->data : null);
        if (null !== $text) {
            $characters = 'pre-line' === $whiteSpace ? " \t\f" : " \t\r\n\f";
            if ('' === $text || strspn($text, $characters) !== \strlen($text)) {
                return false;
            }
        } elseif (!$box->children) {
            return false;
        }
        foreach ($box->children as $child) {
            if (!self::collapsibleWhitespace($child, $whiteSpace)) {
                return false;
            }
        }

        // Decorations are read last, as they cost the most: most boxes hold text
        return self::undecorated($box);
    }

    public static function hasCollapsibleLeadingSpace(Box $box, string $whiteSpace = 'normal'): bool
    {
        return self::hasCollapsibleBoundarySpace($box, false, $whiteSpace);
    }

    public static function hasCollapsibleTrailingSpace(Box $box, string $whiteSpace = 'normal'): bool
    {
        return self::hasCollapsibleBoundarySpace($box, true, $whiteSpace);
    }

    /**
     * @param (\Closure(Box, string): Box)|null $trimChild Trims the child at the boundary, with the white-space it inherits
     * @param bool                              $dropped   Whether the spaces are dropped as they overflow the line: the text that loses them is marked, see endsBeforeDroppedSpace()
     */
    public static function trimBoundary(Box $box, bool $end, string $whiteSpace = 'normal', ?\Closure $trimChild = null, bool $dropped = false): Box
    {
        $whiteSpace = 'preserve-breaks' === ($box->style['white-space-collapse'] ?? null) ? 'pre-line' : ($box->style['white-space'] ?? $whiteSpace);
        if (!\in_array($whiteSpace, ['normal', 'nowrap', 'pre-line'], true)) {
            return $box;
        }
        $characters = 'pre-line' === $whiteSpace ? " \t\f" : " \t\r\n\f";
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->data : null);
        $children = $box->children;
        $style = $box->style;
        if (null !== $text) {
            $trimmed = $end ? rtrim($text, $characters) : ltrim($text, $characters);
            if ($dropped && $trimmed !== $text) {
                $style['-renderer-dropped-space'] = '1';
            }
            $text = $trimmed;
        } elseif (null !== $index = self::boundaryChild($children, $end)) {
            $children[$index] = null !== $trimChild ? $trimChild($children[$index], $whiteSpace) : self::trimBoundary($children[$index], $end, $whiteSpace, null, $dropped);
        }

        return new Box($box->node, $box->display, $style, $children, $text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans);
    }

    /**
     * Whether a text fragment is the last line of its text and dropped the collapsible space the text ends with, as it
     * overflowed the line: like Chrome, the line breaks before what comes after.
     */
    public static function endsBeforeDroppedSpace(Fragment $text): bool
    {
        return isset($text->style['-renderer-dropped-space']);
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
            // Like Chrome, preserved tabs hang as spaces do
            if ('' === $text || ' ' !== $text[-1] && "\t" !== $text[-1]) {
                return null;
            }
            $text = rtrim($text, " \t");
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
        if ('inline' !== $box->display || null !== $box->image || null !== $box->replacedContent || !$end && null !== $box->selection || null !== $box->topLayer || 'static' !== ($box->style['position'] ?? 'static') || !\in_array($whiteSpace, ['normal', 'nowrap', 'pre-line'], true)) {
            return false;
        }
        // The decorations, which every property of the style tells, are read last: most boundaries are no space
        $text = $box->text ?? ($box->node instanceof \Dom\Text ? $box->node->data : null);
        if (null !== $text) {
            $characters = 'pre-line' === $whiteSpace ? " \t\f" : " \t\r\n\f";

            return '' !== $text && str_contains($characters, $text[$end ? -1 : 0]) && self::undecorated($box);
        }

        return null !== ($index = self::boundaryChild($box->children, $end)) && self::hasCollapsibleBoundarySpace($box->children[$index], $end, $whiteSpace) && self::undecorated($box);
    }

    /**
     * The index of the child at the start or the end of the content, past the empty inline boxes there: like Chrome,
     * the collapsible spaces at a line edge collapse through them.
     *
     * @param list<Box> $children
     */
    private static function boundaryChild(array $children, bool $end): ?int
    {
        if (!$children) {
            return null;
        }
        $last = array_key_last($children);
        for ($index = $end ? $last : 0; $index !== ($end ? 0 : $last); $index += $end ? -1 : 1) {
            if (!self::emptyInline($children[$index])) {
                break;
            }
        }

        return $index;
    }

    private static function emptyInline(Box $box): bool
    {
        return 'inline' === $box->display && null === $box->text && !$box->node instanceof \Dom\Text && null === $box->image && null === $box->replacedContent && null === $box->selection && null === $box->pseudoElement && null === $box->topLayer
            && '1' !== ($box->style['-renderer-atomic-inline'] ?? null) && 'static' === ($box->style['position'] ?? 'static') && self::undecorated($box)
            && array_all($box->children, self::emptyInline(...));
    }

    /**
     * Whether an inline box paints a box of its own: a background, borders, paddings, an outline or a shadow.
     *
     * @param array<string, string> $style
     */
    public static function paintsBox(array $style): bool
    {
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            if (0.0 !== (float) ($style['border-'.$side.'-width'] ?? 0) || 0.0 !== (float) ($style['padding-'.$side] ?? 0)) {
                return true;
            }
        }

        return !\in_array($style['background-color'] ?? 'transparent', ['transparent', 'rgba(0, 0, 0, 0)'], true)
            || 'none' !== ($style['background-image'] ?? 'none')
            || 'none' !== ($style['box-shadow'] ?? 'none')
            || !\in_array($style['outline-style'] ?? 'none', ['none', 'hidden'], true);
    }

    /** @param array<string, string> $style */
    public static function hasMargin(array $style): bool
    {
        return array_any(['margin-top', 'margin-right', 'margin-bottom', 'margin-left'], static fn (string $property): bool => 0.0 !== (float) ($style[$property] ?? 0));
    }
}
