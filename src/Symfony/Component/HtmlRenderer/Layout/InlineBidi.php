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

use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Text\BidiLevels;

/**
 * Puts a line laid out in logical order in visual order: the Unicode Bidirectional Algorithm over the whole line, its
 * inline boxes opening the embeddings and isolates of their unicode-bidi (CSS Writing Modes 3, section 2.4), each text
 * cut into runs of one level, the runs reordered (L2), and each inline box split into a fragment per run of its content
 * that the reordering keeps together. Like Chrome, a box split so has its start edge on the fragment of its logically
 * first content and its end edge on that of its last.
 *
 * @internal
 */
final class InlineBidi
{
    /** The controls an inline box opens, by its unicode-bidi, left to right and right to left */
    public const OPEN = [
        'embed' => [["\u{202A}"], ["\u{202B}"]],
        'bidi-override' => [["\u{202D}"], ["\u{202E}"]],
        'isolate' => [["\u{2066}"], ["\u{2067}"]],
        'isolate-override' => [["\u{2066}", "\u{202D}"], ["\u{2067}", "\u{202E}"]],
        'plaintext' => [["\u{2068}"], ["\u{2068}"]],
    ];

    /** The controls that close them */
    public const CLOSE = [
        'embed' => ["\u{202C}"],
        'bidi-override' => ["\u{202C}"],
        'isolate' => ["\u{2069}"],
        'isolate-override' => ["\u{202C}", "\u{2069}"],
        'plaintext' => ["\u{2069}"],
    ];

    /** The unit of an atomic inline: an object replacement character, a neutral */
    private const OBJECT = "\u{FFFC}";
    /** The units of a ruby box: an empty isolate, which like Chrome takes the level around it, and that of the paragraph at the end of a line */
    private const RUBY = ["\u{2068}", "\u{2069}"];
    private const STRONG = ['L' => true, 'R' => true, 'AL' => true];

    /** How far the logical layout may be from the one this class models, in pixels */
    private const TOLERANCE = .01;

    /** How many units of the lines before a line are kept as its context, and of the paragraph after it */
    private const CONTEXT = 256;

    /** How many units of a paragraph are read ahead of its lines at most */
    private const PARAGRAPH = 65536;

    /** The unit that ends a paragraph of the algorithm */
    public const SEPARATOR = "\u{2029}";

    /**
     * @param list<Fragment>                                                 $parts       The fragments of the line in logical order, laid out from the left
     * @param int                                                            $level       The paragraph level: 0 left to right, 1 right to left
     * @param string                                                         $bidi        The unicode-bidi of the block
     * @param list<string>                                                   $context     The last units of the lines of the paragraph before it, then those of this line and before
     * @param \Closure(string, array, string): float                         $measure     The advance of a text in the font of a style, in a direction, before it is rounded to layout units
     * @param \Closure(array): array{float, float, float, float}             $edges       The left margin, left border and padding, right padding and border, and right margin of an inline-level box
     * @param \Closure(Fragment, float, float): Fragment                     $translate
     * @param \Closure(): array|null                                         $paragraph   The units of the paragraph after the line come from it, see paragraph()
     * @param \Closure(Fragment, float, bool): Fragment|null                 $placeholder Moves the placeholder of a positioned box by an offset, the box ending at its static position when true
     * @param \Closure(\Dom\Node): \WeakMap<\Dom\Node, array{int, int}>|null $ordinals    Where the nodes of the document start and end in document order
     *
     * @return array{list<Fragment>, float}|null The fragments in visual order and how much wider they are, or null when the line keeps its order
     */
    public static function apply(array $parts, int $level, string $bidi, array &$context, \Closure $measure, \Closure $edges, \Closure $translate, int &$remaining, ?\Closure $paragraph = null, ?\Closure $placeholder = null, ?\Closure $ordinals = null): ?array
    {
        $boxes = $leaves = $units = [];
        $limit = min($remaining, LayoutBudget::RUN);
        // The edges of a fragment are read once for the line, its padding and borders where the layout put its content:
        // layout metrics may have resolved them otherwise than its style says
        $byStyle = $edges;
        /** @var \WeakMap<Fragment, array{float, float, float, float}> $known */
        $known = new \WeakMap();
        $edges = static function (Fragment $fragment) use ($byStyle, $known): array {
            if (null !== $cached = $known[$fragment] ?? null) {
                return $cached;
            }
            $edges = $byStyle($fragment->style);
            $inFlow = 0.0 === $edges[1] + $edges[2] || null !== $fragment->text || InlineFormatting::atomicInline($fragment) ? [] : array_values(array_filter($fragment->children, static fn (Fragment $child): bool => null === $child->topLayer && 'none' === ($child->style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($child->style)));
            if ($inFlow) {
                // past the margins of its first and last boxes, which they add when they are placed
                $first = $inFlow[0];
                $last = $inFlow[\count($inFlow) - 1];
                $edges[1] = $first->bounds->x - InlineFormatting::relativeX($first) - $fragment->bounds->x - (null === $first->text ? $byStyle($first->style)[0] : 0.0);
                $edges[2] = $fragment->bounds->x + $fragment->bounds->width - $last->bounds->x + InlineFormatting::relativeX($last) - $last->bounds->width - (null === $last->text ? $byStyle($last->style)[3] : 0.0);
            }

            return $known[$fragment] = $edges;
        };
        // The context first: the rules of the algorithm look back across the line breaks of the paragraph
        $override = isset(self::OPEN[$bidi]) && str_contains($bidi, 'override') ? [$level ? "\u{202E}" : "\u{202D}"] : [];
        $units = [...$override, ...$context];
        $first = \count($units);
        $closed = null;
        foreach ($parts as $part) {
            if (!self::collect($part, null, $boxes, $leaves, $units, $limit + $first, false, $ordinals, $closed)) {
                $context = [];

                return null;
            }
        }
        // Like Chrome, a forced break ends the paragraph of the algorithm, even inside an inline box, which the next
        // line opens again
        $context = array_any($leaves, static fn (array $leaf): bool => 'line-break' === ($leaf['fragment']->style['display'] ?? null)) ? [] : \array_slice($units, max(\count($override), \count($units) - self::CONTEXT));
        if (!$leaves) {
            return null;
        }
        if (!self::matchesLayout($parts, $edges)) {
            // The line keeps its order, and its texts are still read: the line after it looks ahead from their end
            if (null !== $paragraph && self::endsParagraph($paragraph()['units'], self::read($paragraph(), $leaves)[0])) {
                $context = [];
            }

            return null;
        }
        // Then the paragraph after the line: the rules of the algorithm look ahead to its next strong letter
        $end = \count($units);
        if (null !== $paragraph) {
            $broken = false;
            array_push($units, ...self::following($paragraph(), $leaves, $boxes, $broken));
            // A forced break that the line does not hold, as one inside an inline box cut into a part per line, or a
            // preserved newline, ends the paragraph too
            if ($broken) {
                $context = [];
            }
        }
        $levels = BidiLevels::resolve($units, $level, $first, $end);

        // The runs of one level of each leaf, in logical order
        $pieces = [];
        $previous = $level;
        $split = false;
        $after = $first;
        $controls = false;
        foreach ($leaves as $id => $leaf) {
            // The isolate initiators and PDIs between two leaves keep the level around them: no run reverses across them
            $between = array_filter(\array_slice($levels, $after, max(0, $leaf['first'] - $after)), static fn (?int $at): bool => null !== $at);
            if ($between && $pieces && min($between) < $previous) {
                $pieces[] = ['leaf' => null, 'from' => 0, 'size' => 0, 'level' => min($between)];
                $controls = true;
            }
            $after = $leaf['first'] + \count($leaf['units']);
            if (!$leaf['units']) {
                // A leaf with no unit takes the level of the unit after it on the line, as Chrome takes that of the
                // character after an empty item
                for ($next = $leaf['first']; $next < $end && null === $levels[$next]; ++$next) {
                }
                // A forced break, as a paragraph separator, takes the level of the paragraph, and so do the edges of a box, its
                // own or those around it, at the end of the line, as the white space there does
                // A block-level positioned box there, which Chrome keeps out of the text, does so only where a box around it
                // ends, and stays with the content before it at the end of a line its box goes on past
                $pieces[] = ['leaf' => $id, 'from' => 0, 'size' => 0, 'level' => 'line-break' === ($leaf['fragment']->style['display'] ?? null) || $next >= $end && ('fixed' === $leaf['kind'] ? self::endEdged($leaf['parent'], $boxes, $edges) : self::edged($leaf['fragment'], $leaf['parent'], $boxes, $edges)) ? $level : ($next < $end ? $levels[$next] : null) ?? $previous];
                continue;
            }
            if ('atomic' === $leaf['kind']) {
                // An atomic leaf is one piece, at the level of its first unit
                $pieces[] = ['leaf' => $id, 'from' => 0, 'size' => \count($leaf['units']), 'level' => $previous = $levels[$leaf['first']] ?? $previous];
                continue;
            }
            $start = \count($pieces);
            foreach ($leaf['units'] as $offset => $_) {
                $at = $levels[$leaf['first'] + $offset] ?? $previous;
                if ($offset > 0 && $at === $previous) {
                    ++$pieces[\count($pieces) - 1]['size'];
                } else {
                    $pieces[] = ['leaf' => $id, 'from' => $offset, 'size' => 1, 'level' => $at];
                }
                $previous = $at;
            }
            $split = $split || \count($pieces) - $start > 1;
        }
        $order = BidiLevels::visualOrder(array_column($pieces, 'level'));
        if ($controls) {
            $order = array_values(array_filter($order, static fn (int $index): bool => null !== $pieces[$index]['leaf']));
            $pieces = array_filter($pieces, static fn (array $piece): bool => null !== $piece['leaf']);
        }
        // A text whose runs stay side by side is drawn whole, in the direction of its lowest level: the text is drawn
        // in the order of the algorithm, and keeps its shaping and caret positions
        if ($split) {
            $at = array_flip($order);
            $runs = [];
            foreach ($pieces as $index => $piece) {
                $runs[$piece['leaf']][] = $index;
            }
            $split = false;
            foreach ($runs as $leaf => $indices) {
                if (1 === \count($indices)) {
                    continue;
                }
                $positions = \array_map(static fn (int $index): int => $at[$index], $indices);
                if (max($positions) - min($positions) + 1 !== \count($indices)) {
                    $split = true;
                    continue;
                }
                $kept = $order[min($positions)];
                $pieces[$kept] = ['leaf' => $leaf, 'from' => 0, 'size' => \count($leaves[$leaf]['units']), 'level' => min(\array_map(static fn (int $index): int => $pieces[$index]['level'], $indices))];
                foreach ($indices as $index) {
                    if ($index !== $kept) {
                        unset($pieces[$index], $at[$index]);
                    }
                }
            }
            $order = array_values(array_filter($order, static fn (int $index): bool => isset($pieces[$index])));
        }
        // The static positions in a line that keeps its order were placed left to right, as in its inline boxes
        if (!$split && $order === array_keys($pieces) && array_all($pieces, static fn (array $piece): bool => match ($leaves[$piece['leaf']]['kind']) {
            'text' => ($piece['level'] % 2 ? 'rtl' : 'ltr') === ($leaves[$piece['leaf']]['fragment']->style['direction'] ?? 'ltr'),
            'static' => 0 === $piece['level'] % 2,
            default => true,
        })) {
            return null;
        }

        // The fragments of the boxes, each holding the runs of the box that are next to one another on the line
        $records = [['box' => null, 'children' => [], 'first' => \PHP_INT_MAX, 'last' => -1]];
        $fragmentsOf = [];
        $stack = [0];
        $open = [];
        // The boxes the pieces are in are found by walking up from them to an open one, and a record takes the first and
        // last pieces of its children as it closes: each box is visited once a fragment
        /** @var array<int, int> $openAt */
        $openAt = [];
        // The end of the line closes them all
        foreach ([...$order, null] as $index) {
            $path = [];
            $box = null;
            if (null !== $index) {
                for ($box = $leaves[$pieces[$index]['leaf']]['parent']; null !== $box && !isset($openAt[$box]); $box = $boxes[$box]['parent']) {
                    $path[] = $box;
                }
            }
            $common = null === $box ? 0 : $openAt[$box] + 1;
            while (\count($open) > $common) {
                unset($openAt[array_pop($open)]);
                $record = array_pop($stack);
                $parent = $stack[\count($stack) - 1];
                $records[$parent]['first'] = min($records[$parent]['first'], $records[$record]['first']);
                $records[$parent]['last'] = max($records[$parent]['last'], $records[$record]['last']);
            }
            if (null === $index) {
                break;
            }
            for ($depth = \count($path) - 1; $depth >= 0; --$depth) {
                $record = \count($records);
                $records[] = ['box' => $path[$depth], 'children' => [], 'first' => \PHP_INT_MAX, 'last' => -1];
                $records[$stack[\count($stack) - 1]]['children'][] = [true, $record];
                $fragmentsOf[$path[$depth]][] = $record;
                $stack[] = $record;
                $openAt[$path[$depth]] = \count($open);
                $open[] = $path[$depth];
            }
            $records[$stack[\count($stack) - 1]]['children'][] = [false, $index];
            $top = $stack[\count($stack) - 1];
            $records[$top]['first'] = min($records[$top]['first'], $index);
            $records[$top]['last'] = max($records[$top]['last'], $index);
        }
        if (\count($records) - 1 + \count($pieces) > $limit) {
            throw new LengthException('Bidirectional runs exceed the inline fragment limit.');
        }
        $remaining -= \count($records) - 1 + \count($pieces);

        // The edges of a box split by the reordering go to the fragments of its first and last content
        $sides = [];
        foreach ($fragmentsOf as $box => $fragments) {
            if (1 === \count($fragments)) {
                $sides[$fragments[0]] = [true, true];
                continue;
            }
            $first = $last = $fragments[0];
            foreach ($fragments as $record) {
                $first = $records[$record]['first'] < $records[$first]['first'] ? $record : $first;
                $last = $records[$record]['last'] > $records[$last]['last'] ? $record : $last;
            }
            $rtl = 'rtl' === ($boxes[$box]['fragment']->style['direction'] ?? 'ltr');
            foreach ($fragments as $record) {
                $sides[$record] = [$record === ($rtl ? $last : $first), $record === ($rtl ? $first : $last)];
            }
        }

        // A text cut into runs keeps the width of its item, its advance rounded up to layout units, which its runs share
        // as their advances add up: what the rounding adds goes to its last run
        $cut = [];
        foreach ($pieces as $index => $piece) {
            if ('text' === $leaves[$piece['leaf']]['kind'] && $piece['size'] !== \count($leaves[$piece['leaf']]['units'])) {
                $cut[$piece['leaf']][$index] = $measure(implode('', \array_slice($leaves[$piece['leaf']]['units'], $piece['from'], $piece['size'])), $leaves[$piece['leaf']]['fragment']->style, $piece['level'] % 2 ? 'rtl' : 'ltr');
            }
        }
        foreach ($cut as $leaf => $advances) {
            $width = $leaves[$leaf]['fragment']->bounds->width;
            $total = array_sum($advances);
            $rounded = abs($total - $width) > 1e-9 && abs($total - $width) < 0.015625;
            $before = 0.0;
            foreach ($advances as $index => $advance) {
                $pieces[$index]['width'] = !$rounded ? $advance : LayoutUnits::textItemWidth($before + $advance) - LayoutUnits::textItemWidth($before) + (array_key_last($advances) === $index ? $width - LayoutUnits::textItemWidth($total) : 0.0);
                $before += $advance;
            }
        }
        $left = $x = self::outerLeft($parts, $edges);
        $right = self::outerRight($parts, $edges);
        $placeholder ??= static fn (Fragment $fragment, float $x): Fragment => $translate($fragment, $x, 0.0);
        $baselines = [];
        $placed = self::place(0, $x, $records, $sides, $pieces, $leaves, $boxes, $measure, $edges, $translate, $placeholder, $baselines);

        return [$placed, ($x - $left) - ($right - $left)];
    }

    /**
     * The units of the inline content of a block, in logical order, with where each text starts and each inline box ends
     * among them: its paragraphs of the algorithm, each ended by a separator.
     *
     * @return array{units: list<string>, texts: \WeakMap<\Dom\Node, int>, ends: \WeakMap<\Dom\Node, int>, read: \WeakMap<\Dom\Node, int>}
     */
    public static function paragraph(Box $block): array
    {
        $units = [];
        /** @var \WeakMap<\Dom\Node, int> $texts */
        $texts = new \WeakMap();
        /** @var \WeakMap<\Dom\Node, int> $ends */
        $ends = new \WeakMap();
        /** @var \WeakMap<\Dom\Node, int> $read */
        $read = new \WeakMap();
        $pending = array_reverse($block->children);
        while ($pending && \count($units) < self::PARAGRAPH) {
            $part = array_pop($pending);
            if (\is_array($part)) {
                array_push($units, ...$part[1]);
                $ends[$part[0]] = \count($units);
                continue;
            }
            if (\is_string($part) || 'none' === $part->display || null !== $part->topLayer || 'none' !== ($part->style['float'] ?? 'none') || Box::isAbsolutelyPositioned($part->style)) {
                continue;
            }
            if (null !== $part->text) {
                if ($part->node instanceof \Dom\Text && !isset($texts[$part->node])) {
                    $texts[$part->node] = \count($units);
                }
                if (preg_match_all('/\X/u', $part->text, $matches)) {
                    array_push($units, ...$matches[0]);
                }
                continue;
            }
            if ('line-break' === $part->display || !\in_array($part->display, ['inline', 'contents', 'ruby'], true) && !InlineFormatting::atomicInline($part)) {
                $units[] = self::SEPARATOR;
                continue;
            }
            if (InlineFormatting::atomicInline($part) || 'ruby' === $part->display) {
                array_push($units, ...('ruby' === $part->display ? self::RUBY : [self::OBJECT]));
                if (null !== $part->node) {
                    $ends[$part->node] = \count($units);
                }
                continue;
            }
            $bidi = $part->style['unicode-bidi'] ?? 'normal';
            if (isset(self::OPEN[$bidi]) && 'inline' === $part->display) {
                array_push($units, ...self::OPEN[$bidi]['rtl' === ($part->style['direction'] ?? 'ltr') ? 1 : 0]);
            }
            if (null !== $part->node) {
                $pending[] = [$part->node, 'inline' === $part->display ? self::CLOSE[$bidi] ?? [] : []];
            }
            for ($index = \count($part->children) - 1; $index >= 0; --$index) {
                $pending[] = $part->children[$index];
            }
        }

        return ['units' => $units, 'texts' => $texts, 'ends' => $ends, 'read' => $read];
    }

    /**
     * The units of the paragraph after a line, up to the end of the paragraph: from the end of its last content, or of
     * the outermost embedding or isolate the line breaks in, which the line closes. Each text of the line is found where
     * the one before it in its node ends, past the white space the line breaks collapsed.
     *
     * @param array{units: list<string>, texts: \WeakMap<\Dom\Node, int>, ends: \WeakMap<\Dom\Node, int>, read: \WeakMap<\Dom\Node, int>} $paragraph
     * @param bool                                                                                                                        $broken    Set to whether a paragraph separator follows the line, before any other content
     *
     * @return list<string>
     */
    private static function following(array $paragraph, array $leaves, array $boxes, bool &$broken = false): array
    {
        [$at, $anchor] = self::read($paragraph, $leaves);
        if (null === $at || null === $anchor) {
            return [];
        }
        $broken = self::endsParagraph($paragraph['units'], $at);
        $units = $paragraph['units'];
        $count = \count($units);
        $outermost = $at;
        for ($box = $anchor['parent']; null !== $box; $box = $boxes[$box]['parent']) {
            $fragment = $boxes[$box]['fragment'];
            $end = null === $fragment->node ? null : $paragraph['ends'][$fragment->node] ?? null;
            if (null !== $end && $end > $at && isset(self::OPEN[$fragment->style['unicode-bidi'] ?? 'normal'])) {
                $outermost = $end;
            }
        }
        $at = $outermost;
        // Up to the next strong letter of the paragraph outside the embeddings and isolates after the line, which the
        // white space and punctuation at its end resolve against
        $following = [];
        $depth = 0;
        for (; $at < $count && \count($following) < self::CONTEXT; ++$at) {
            $class = BidiLevels::classOf($following[] = $units[$at]);
            if ('B' === $class) {
                array_pop($following);
                break;
            }
            if (isset(self::STRONG[$class]) && 0 === $depth) {
                break;
            }
            $depth += match ($class) {
                'LRI', 'RLI', 'FSI', 'LRE', 'RLE', 'LRO', 'RLO' => 1,
                'PDI', 'PDF' => $depth > 0 ? -1 : 0,
                default => 0,
            };
        }

        return $following;
    }

    /**
     * Whether a paragraph separator comes at a place of the paragraph, after white space and the controls of the inline
     * boxes that end or start there, looking no further than the context of a line.
     *
     * @param list<string> $units
     */
    private static function endsParagraph(array $units, ?int $at): bool
    {
        for ($count = min(\count($units), (int) $at + self::CONTEXT); null !== $at && $at < $count; ++$at) {
            $class = BidiLevels::classOf($units[$at]);
            if ('B' === $class) {
                return true;
            }
            if (!\in_array($class, ['WS', 'BN', 'LRE', 'RLE', 'LRO', 'RLO', 'PDF', 'LRI', 'RLI', 'FSI', 'PDI'], true)) {
                return false;
            }
        }

        return false;
    }

    /**
     * Finds the texts of a line in the paragraph, and moves the place where each node is read past them: every line
     * reads them, so that the line after it finds where its texts start, also when it keeps its order.
     *
     * @param array{units: list<string>, texts: \WeakMap<\Dom\Node, int>, ends: \WeakMap<\Dom\Node, int>, read: \WeakMap<\Dom\Node, int>} $paragraph
     *
     * @return array{?int, ?array} Where the paragraph goes on after the last content of the line, and the leaf of that content
     */
    private static function read(array $paragraph, array $leaves): array
    {
        $units = $paragraph['units'];
        $count = \count($units);
        $at = $anchor = null;
        foreach ($leaves as $leaf) {
            $node = $leaf['fragment']->node;
            if ('atomic' === $leaf['kind']) {
                // an empty part of an inline box, which may go on past the line, holds nothing of the paragraph
                if (!$leaf['units']) {
                    continue;
                }
                $at = null === $node ? null : $paragraph['ends'][$node] ?? null;
            } elseif ('text' === $leaf['kind'] && $leaf['units']) {
                if (null === $node || !isset($paragraph['texts'][$node])) {
                    $at = null;
                } else {
                    $at = $paragraph['read'][$node] ?? $paragraph['texts'][$node];
                    // The gap of a tab is drawn as a space, where the paragraph has the tab
                    $first = isset($leaf['tab']) ? "\t" : (preg_match('/^\X/u', $leaf['units'][0], $match) ? $match[0] : '');
                    for ($skip = $at; $skip < $count && $skip - $at < 8 && $units[$skip] !== $first; ++$skip) {
                    }
                    $at = $paragraph['read'][$node] = ($skip < $count && $units[$skip] === $first ? $skip : $at) + $leaf['starts'][\count($leaf['starts']) - 1];
                }
            } else {
                continue;
            }
            $anchor = $leaf;
        }

        return [$at, $anchor];
    }

    /**
     * Collects the boxes and leaves of a fragment, and the units of the bidirectional algorithm.
     *
     * @param int|null                                                                                                                         $parent The box it is in, whose own parent is in its record: the boxes share their ancestors
     * @param list<array{fragment: Fragment, parent: int|null}>                                                                                $boxes
     * @param list<array{fragment: Fragment, parent: int|null, kind: string, units: list<string>, starts?: list<int>, first: int, tab?: true}> $leaves
     * @param list<string>                                                                                                                     $units
     * @param array{\Dom\Node|null, int}|null                                                                                                  $closed The node of the box closed last, and the units then
     */
    private static function collect(Fragment $fragment, ?int $parent, array &$boxes, array &$leaves, array &$units, int $limit, bool $tab, ?\Closure $ordinals, ?array &$closed = null): bool
    {
        $style = $fragment->style;
        $display = $style['display'] ?? 'inline';
        if (null !== $fragment->topLayer || 'none' !== ($style['float'] ?? 'none')) {
            $leaves[] = ['fragment' => $fragment, 'parent' => $parent, 'kind' => 'fixed', 'units' => [], 'first' => \count($units)];

            return true;
        }
        // A block-level positioned box starts where its line does, whatever the order of the line; like Chrome, it resolves
        // as an object replacement character where its node is in the document, which the boxes around it take the level of
        if (Box::isAbsolutelyPositioned($style) && !str_starts_with($display, 'inline')) {
            $leafUnits = null !== $ordinals && null !== $fragment->node ? [self::OBJECT] : [];
            if (\count($units) + \count($leafUnits) > $limit) {
                return false;
            }
            $leaves[] = ['fragment' => $fragment, 'parent' => $parent, 'kind' => 'fixed', 'units' => $leafUnits, 'first' => \count($units)];
            array_push($units, ...$leafUnits);

            return true;
        }
        if ('line-break' === $display) {
            $leaves[] = ['fragment' => $fragment, 'parent' => $parent, 'kind' => 'anchor', 'units' => [], 'first' => \count($units)];

            return true;
        }
        if (Box::isAbsolutelyPositioned($style)) {
            if (\count($units) >= $limit) {
                return false;
            }
            // Like Chrome, the static position of a positioned box in a line is that of an object replacement character, a
            // neutral that resolves to the level of the text around it, the box ending there at an odd level
            $leaves[] = ['fragment' => $fragment, 'parent' => $parent, 'kind' => 'static', 'units' => [self::OBJECT], 'first' => \count($units)];
            $units[] = self::OBJECT;

            return true;
        }
        if (null !== $fragment->text) {
            if ($fragment->children || !preg_match_all('/\X/u', $fragment->text, $matches) && '' !== $fragment->text) {
                return false;
            }
            // Letters of one strong direction in a row resolve alike: they make one unit, which keeps long words cheap
            $leafUnits = $starts = [];
            $last = null;
            foreach ($matches[0] as $index => $grapheme) {
                $class = $tab ? 'S' : BidiLevels::classOf($grapheme);
                if ($class === $last && isset(self::STRONG[$class])) {
                    $leafUnits[\count($leafUnits) - 1] .= $grapheme;
                    continue;
                }
                if (\count($units) + \count($leafUnits) >= $limit) {
                    return false;
                }
                $leafUnits[] = $grapheme;
                $starts[] = $index;
                $last = $class;
            }
            $starts[] = \count($matches[0]);
            $leaves[] = ['fragment' => $fragment, 'parent' => $parent, 'kind' => 'text', 'units' => $leafUnits, 'starts' => $starts, 'first' => \count($units)] + ($tab ? ['tab' => true] : []);
            // The gap of a tab is a segment separator
            array_push($units, ...($tab ? array_fill(0, \count($leafUnits), "\t") : $leafUnits));

            return true;
        }
        if (!$fragment->children || 'inline' !== $display || InlineFormatting::atomicInline($fragment)) {
            // An empty inline box holds no unit: like Chrome, it goes with what follows it
            $empty = !$fragment->children && 'inline' === $display && !InlineFormatting::atomicInline($fragment);
            $leafUnits = $empty ? [] : ('ruby' === $display ? self::RUBY : [self::OBJECT]);
            if (\count($units) + max(1, \count($leafUnits)) > $limit) {
                return false;
            }
            $leaves[] = ['fragment' => $fragment, 'parent' => $parent, 'kind' => 'atomic', 'units' => $leafUnits, 'first' => \count($units)];
            array_push($units, ...$leafUnits);

            return true;
        }
        $box = \count($boxes);
        $boxes[] = ['fragment' => $fragment, 'parent' => $parent];
        $bidi = $fragment->node instanceof \Dom\Text ? 'normal' : ($style['unicode-bidi'] ?? 'normal');
        if (isset(self::OPEN[$bidi])) {
            // The fragments of one box side by side on the line open one embedding or isolate, as the box does
            if (null !== $fragment->node && [$fragment->node, \count($units)] === $closed) {
                array_splice($units, -\count(self::CLOSE[$bidi]));
            } else {
                array_push($units, ...self::OPEN[$bidi]['rtl' === ($style['direction'] ?? 'ltr') ? 1 : 0]);
            }
        }
        foreach (self::inLogicalOrder($fragment->children, $ordinals) as $child) {
            if (!self::collect($child, $box, $boxes, $leaves, $units, $limit, $tab || isset($style['-renderer-tab-gap']), $ordinals, $closed)) {
                return false;
            }
        }
        if (isset(self::CLOSE[$bidi])) {
            array_push($units, ...self::CLOSE[$bidi]);
            $closed = [$fragment->node, \count($units)];
        }

        return true;
    }

    /**
     * Whether a leaf, or a box around it on the line, has margins, borders or padding at its sides.
     *
     * @param list<array{fragment: Fragment, parent: int|null}>     $boxes
     * @param \Closure(Fragment): array{float, float, float, float} $edges
     */
    private static function edged(Fragment $fragment, ?int $parent, array $boxes, \Closure $edges): bool
    {
        while ([0.0, 0.0, 0.0, 0.0] === $edges($fragment)) {
            if (null === $parent) {
                return false;
            }
            ['fragment' => $fragment, 'parent' => $parent] = $boxes[$parent];
        }

        return true;
    }

    /**
     * Whether a box around a leaf on the line ends there with margins, borders or padding: not a part of a box cut at its
     * lines that goes on past the line.
     *
     * @param list<array{fragment: Fragment, parent: int|null}>     $boxes
     * @param \Closure(Fragment): array{float, float, float, float} $edges
     */
    private static function endEdged(?int $parent, array $boxes, \Closure $edges): bool
    {
        for (; null !== $parent; $parent = $boxes[$parent]['parent']) {
            $fragment = $boxes[$parent]['fragment'];
            $sides = $edges($fragment);
            if (!isset($fragment->style['-renderer-cut-open']) && 0.0 !== ('rtl' === ($fragment->style['direction'] ?? 'ltr') ? $sides[0] + $sides[1] : $sides[2] + $sides[3])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The children of an inline box in logical order: the placeholders of its positioned boxes, which follow its content,
     * go between the content before and after their static positions, laid out from the left, and those of block-level
     * boxes, whose static positions start their line, before the first content after their nodes in the document.
     *
     * @param list<Fragment>                                                 $children
     * @param \Closure(\Dom\Node): \WeakMap<\Dom\Node, array{int, int}>|null $ordinals
     *
     * @return list<Fragment>
     */
    private static function inLogicalOrder(array $children, ?\Closure $ordinals): array
    {
        if (!$children || !Box::isAbsolutelyPositioned($children[\count($children) - 1]->style)) {
            return $children;
        }
        $content = $placeholders = $held = [];
        foreach ($children as $child) {
            if (!Box::isAbsolutelyPositioned($child->style)) {
                $content[] = $child;
            } elseif (null === $ordinals || null === $child->node || str_starts_with($child->style['display'] ?? 'inline', 'inline')) {
                $placeholders[] = $child;
            } else {
                $held[] = $child;
            }
        }
        if ($held) {
            // in source order, as the box laid them out; a ::after is where the content of its node ends
            $at = $ordinals($held[0]->node);
            $start = static fn (Fragment $fragment): int => $at[$fragment->node][0] ?? -1;
            [$ordered, $next] = [[], 0];
            foreach ($content as $child) {
                for ($position = null === $child->node ? null : $at[$child->node]['after' === $child->pseudoElement ? 1 : 0] ?? null; null !== $position && isset($held[$next]) && $start($held[$next]) < $position; ++$next) {
                    $ordered[] = $held[$next];
                }
                $ordered[] = $child;
            }
            $content = [...$ordered, ...\array_slice($held, $next)];
        }
        usort($placeholders, static fn (Fragment $a, Fragment $b): int => $a->bounds->x <=> $b->bounds->x);
        $ordered = [];
        $next = 0;
        foreach ($content as $child) {
            for (; isset($placeholders[$next]) && self::inFlow($child) && $placeholders[$next]->bounds->x <= $child->bounds->x + self::TOLERANCE; ++$next) {
                $ordered[] = $placeholders[$next];
            }
            $ordered[] = $child;
        }

        return [...$ordered, ...\array_slice($placeholders, $next)];
    }

    private static function inFlow(Fragment $fragment): bool
    {
        return null === $fragment->topLayer && 'none' === ($fragment->style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($fragment->style) && 'line-break' !== ($fragment->style['display'] ?? 'inline');
    }

    /**
     * Whether the line is laid out as this class lays it out: its leaves side by side, each inline box around its
     * content with its edges.
     *
     * @param list<Fragment> $parts
     */
    private static function matchesLayout(array $parts, \Closure $edges): bool
    {
        $x = self::outerLeft($parts, $edges);
        foreach ($parts as $part) {
            if (!self::matches($part, $x, $edges)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param float $shift How far the relatively positioned boxes around the fragment move it
     */
    private static function matches(Fragment $fragment, float &$x, \Closure $edges, float $shift = 0.0): bool
    {
        $style = $fragment->style;
        if (null !== $fragment->topLayer || 'none' !== ($style['float'] ?? 'none') || Box::isAbsolutelyPositioned($style) || 'line-break' === ($style['display'] ?? 'inline')) {
            return true;
        }
        if (null !== $fragment->text) {
            if (abs($x + $shift - $fragment->bounds->x) > self::TOLERANCE) {
                return false;
            }
            $x += $fragment->bounds->width;

            return true;
        }
        [$marginLeft, $startEdge, $endEdge, $marginRight] = $edges($fragment);
        $x += $marginLeft;
        $shift += InlineFormatting::relativeX($fragment);
        if (abs($x + $shift - $fragment->bounds->x) > self::TOLERANCE) {
            return false;
        }
        if (!$fragment->children || 'inline' !== ($style['display'] ?? 'inline') || InlineFormatting::atomicInline($fragment)) {
            $x += $fragment->bounds->width + $marginRight;

            return true;
        }
        $x += $startEdge;
        foreach ($fragment->children as $child) {
            if (!self::matches($child, $x, $edges, $shift)) {
                return false;
            }
        }
        $x += $endEdge;
        if (abs($x + $shift - $fragment->bounds->x - $fragment->bounds->width) > self::TOLERANCE) {
            return false;
        }
        $x += $marginRight;

        return true;
    }

    /** @param list<Fragment> $parts */
    private static function outerLeft(array $parts, \Closure $edges): float
    {
        foreach ($parts as $part) {
            if (null === $part->topLayer && 'none' === ($part->style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($part->style) && 'line-break' !== ($part->style['display'] ?? 'inline')) {
                return $part->bounds->x - InlineFormatting::relativeX($part) - (null === $part->text ? $edges($part)[0] : 0.0);
            }
        }

        return $parts[0]->bounds->x;
    }

    /** @param list<Fragment> $parts */
    private static function outerRight(array $parts, \Closure $edges): float
    {
        for ($index = \count($parts) - 1; $index >= 0; --$index) {
            $part = $parts[$index];
            if (null === $part->topLayer && 'none' === ($part->style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($part->style) && 'line-break' !== ($part->style['display'] ?? 'inline')) {
                return $part->bounds->x - InlineFormatting::relativeX($part) + $part->bounds->width + (null === $part->text ? $edges($part)[3] : 0.0);
            }
        }

        return $parts[0]->bounds->x;
    }

    /**
     * Lays out the content of a fragment record from the left, the relatively positioned boxes around it moving it by
     * $shift.
     *
     * @param array<array-key, float> $baselines The baselines of the boxes whose parts hold none of their content, found once for each
     *
     * @return list<Fragment>
     */
    private static function place(int $record, float &$x, array $records, array $sides, array $pieces, array $leaves, array $boxes, \Closure $measure, \Closure $edges, \Closure $translate, \Closure $placeholder, array &$baselines, float $shift = 0.0): array
    {
        $placed = [];
        foreach ($records[$record]['children'] as [$isRecord, $index]) {
            if ($isRecord) {
                $box = $boxes[$records[$index]['box']]['fragment'];
                [$hasLeft, $hasRight] = $sides[$index];
                [$marginLeft, $startEdge, $endEdge, $marginRight] = $edges($box);
                $x += $hasLeft ? $marginLeft : 0.0;
                $start = $x;
                $x += $hasLeft ? $startEdge : 0.0;
                $moves = $shift + InlineFormatting::relativeX($box);
                $children = self::place($index, $x, $records, $sides, $pieces, $leaves, $boxes, $measure, $edges, $translate, $placeholder, $baselines, $moves);
                $x += $hasRight ? $endEdge : 0.0;
                $style = $box->style;
                // A part that holds none of its content, as when the box ends with a positioned box that a run of the other
                // direction leaves apart, keeps the baseline of the box, as its content area does
                if (!isset($style['-renderer-baseline']) && array_all($children, static fn (Fragment $child): bool => null !== $child->topLayer || Box::isAbsolutelyPositioned($child->style)) && \count($children) < \count($box->children)) {
                    $style['-renderer-baseline'] = \sprintf('%.17H', $baselines[$records[$index]['box']] ??= LineMetrics::inlineBaselineOffset($box));
                }
                foreach (['left' => $hasLeft, 'right' => $hasRight] as $side => $kept) {
                    if (!$kept) {
                        $style['margin-'.$side] = $style['padding-'.$side] = $style['border-'.$side.'-width'] = '0px';
                    }
                }
                $moved = $translate($box->with(children: []), $start + $moves - $box->bounds->x, 0.0);
                $placed[] = $moved->with(new Rect($start + $moves, $box->bounds->y, $x - $start, $box->bounds->height), $style, $children);
                $x += $hasRight ? $marginRight : 0.0;
                continue;
            }
            $piece = $pieces[$index];
            $leaf = $leaves[$piece['leaf']];
            $fragment = $leaf['fragment'];
            if ('fixed' === $leaf['kind']) {
                $placed[] = $fragment;
                continue;
            }
            if ('static' === $leaf['kind']) {
                $placed[] = $placeholder($fragment, $x + $shift - $fragment->bounds->x, 1 === $piece['level'] % 2);
                continue;
            }
            if ('anchor' === $leaf['kind']) {
                // A forced break lifted out of relatively positioned boxes keeps their offsets
                $placed[] = $translate($fragment, $x + $shift + InlineFormatting::relativeX($fragment) - $fragment->bounds->x, 0.0);
                continue;
            }
            if ('atomic' === $leaf['kind']) {
                [$marginLeft, , , $marginRight] = $edges($fragment);
                $x += $marginLeft;
                $placed[] = $translate($fragment, $x + $shift + InlineFormatting::relativeX($fragment) - $fragment->bounds->x, 0.0);
                $x += $fragment->bounds->width + $marginRight;
                continue;
            }
            $direction = $piece['level'] % 2 ? 'rtl' : 'ltr';
            $style = array_replace($fragment->style, ['direction' => $direction]);
            if ($piece['size'] === \count($leaf['units'])) {
                $moved = $translate($fragment, $x + $shift - $fragment->bounds->x, 0.0);
                $placed[] = $style === $fragment->style ? $moved : $moved->with(style: $style);
                $x += $fragment->bounds->width;
                continue;
            }
            $text = implode('', \array_slice($leaf['units'], $piece['from'], $piece['size']));
            $width = $piece['width'] ?? $measure($text, $fragment->style, $direction);
            $start = $leaf['starts'][$piece['from']];
            $run = $fragment->run?->slice($start, $leaf['starts'][$piece['from'] + $piece['size']] - $start);
            $placed[] = new Fragment($fragment->node, new Rect($x + $shift, $fragment->bounds->y, $width, $fragment->bounds->height), $style, $text, [], null, null, [], $run, $fragment->pseudoElement, null, null, null, null, null, null, null, null, null, $fragment->clip, null, $fragment->paintOrder);
            $x += $width;
        }

        return $placed;
    }
}
