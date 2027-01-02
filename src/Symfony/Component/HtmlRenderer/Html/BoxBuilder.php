<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Html;

use Symfony\Component\HtmlRenderer\Content\BlankContent;
use Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface;
use Symfony\Component\HtmlRenderer\Css\Anchor;
use Symfony\Component\HtmlRenderer\Css\ContentResolver;
use Symfony\Component\HtmlRenderer\Css\GeneratedContent as CssGeneratedContent;
use Symfony\Component\HtmlRenderer\Css\HtmlUserAgent;
use Symfony\Component\HtmlRenderer\Css\ImageSource;
use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Exception\LogicException;
use Symfony\Component\HtmlRenderer\Form\ControlValue;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\Containment;
use Symfony\Component\HtmlRenderer\Layout\InlineFormatting;
use Symfony\Component\HtmlRenderer\Layout\LayoutUnits;
use Symfony\Component\HtmlRenderer\Layout\StretchSize;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\UrlResolver;
use Symfony\Component\HtmlRenderer\Text\InitialLetter;
use Symfony\Component\HtmlRenderer\Text\SourceText;
use Symfony\Component\HtmlRenderer\Text\TextSelection;
use Symfony\Component\HtmlRenderer\Text\TextTransform;
use Symfony\Component\HtmlRenderer\Vector\Geometry;

/**
 * @internal
 */
final class BoxBuilder implements BoxBuildHostInterface
{
    /** The scroll states of a scroll container, by state key, and the style hints that carry them to its layout: the offset, the offset snapped to before it and the start and progress of a smooth scroll */
    public const SCROLL_HINTS = ['scroll-x' => '--html-scroll-x', 'scroll-y' => '--html-scroll-y', 'scroll-snap-x' => '--html-scroll-snap-x', 'scroll-snap-y' => '--html-scroll-snap-y', 'scroll-from-x' => '--html-scroll-from-x', 'scroll-from-y' => '--html-scroll-from-y', 'scroll-progress' => '--html-scroll-progress'];

    /** Element states that boxes carry as style hints of their own element, by state key */
    public const STATE_HINTS = ['marquee-time' => '--html-marquee-time', 'value' => '--html-control-value', 'checked' => '--html-control-checked'] + self::SCROLL_HINTS;

    public const INHERITED_INLINE = [
        'color-scheme',
        'text-emphasis-style',
        'text-emphasis-color',
        'text-emphasis-position',
        'text-shadow',
        'color',
        'font-family',
        'font-size',
        'font-weight',
        'font-style',
        'font-variant-caps',
        'font-variant-numeric',
        'font-variant-position',
        'line-height',
        'white-space',
        'white-space-collapse',
        'tab-size',
        'letter-spacing',
        'word-spacing',
        'text-align',
        'text-align-last',
        'text-transform',
        'text-justify',
        'word-break',
        'line-break',
        'overflow-wrap',
        'hyphens',
        'hyphenate-character',
        'hyphenate-limit-chars',
        'text-decoration',
        'text-decoration-line',
        'text-decoration-style',
        'text-decoration-color',
        'text-decoration-thickness',
        '-webkit-text-fill-color',
        'visibility',
        'pointer-events',
        'direction',
    ];

    private GeneratedContent $generated;
    /** The boxes of form controls, made for the first control a build meets: a page without any does not load them */
    private ?ControlBoxes $controls = null;
    /** @var \Closure(): ControlBoxes */
    private \Closure $newControls;
    private \SplObjectStorage $sourceTexts;
    private bool $collectTextSources = false;
    /** @var list<array{\Dom\Element, string, list<array{\Dom\Text, string, int, int}>}> */
    private array $textSources = [];
    private ?\SplObjectStorage $textSourceOrder = null;
    private int $textSourceSequence = 0;

    private const MAX_OWNER_DEPTH = 512;

    private ?\SplObjectStorage $projectedNodes = null;
    private int $projectedItems = 0;
    private int $remainingInlineFragments = 100000;
    private int $remainingPositionAlternatives = 100000;
    private ?array $namedAnchors = null;
    /** @var \SplObjectStorage<\Dom\Element, ?array{array<string, array>, ?array}>|null Per build: null when skipped, else anchor-scope chains by tree and the anchor-named ancestor chain */
    private ?\SplObjectStorage $anchorContexts = null;
    /** @var array<string, array<int, \Dom\Element|false>> Per build: nearest indexed ancestor by name and scope, from each anchor-named element */
    private array $nearestAnchors = [];
    private int $nearestAnchorEntries = 0;
    private ?BoxReuse $reuse = null;
    /** @var \SplObjectStorage<\Dom\Element, ?ReplacedContentInterface> */
    private \SplObjectStorage $replacements;
    /** @var list<array{reads: list<array{string, \Dom\Element, mixed, mixed}>, impure: bool}> */
    private array $recordings = [];

    /**
     * @param \SplObjectStorage<\Dom\Element, array<string, string>>   $styles
     * @param \SplObjectStorage<\Dom\Element, array<array-key, mixed>> $states
     * @param \SplObjectStorage<\Dom\Node, list<mixed>>|null           $anonymousGroups Native children and presentation descriptors, validated while building
     * @param \SplObjectStorage<\Dom\Node, array<string, array>>|null  $usedStyles      Presentation styles by visual role, validated when read
     * @param \SplObjectStorage<\Dom\Node, \Dom\Node>|null             $sourceOwners    Original semantic owners of composed nodes
     */
    public function __construct(
        private readonly \SplObjectStorage $styles,
        private readonly StyleResolver $resolver,
        private readonly ResourceCollection $resources,
        private readonly \SplObjectStorage $states,
        private readonly ?\Closure $replacedContentResolver = null,
        private readonly ?\SplObjectStorage $anonymousGroups = null,
        private readonly ?\SplObjectStorage $usedStyles = null,
        private readonly ?\Dom\HTMLDocument $semanticDocument = null,
        private readonly bool $allowUnitlessLengths = false,
        private readonly float $resolution = 1.0,
        private readonly ?\SplObjectStorage $sourceOwners = null,
        private readonly ?\Closure $matchesMedia = null,
        private readonly float $viewportWidth = 0.0,
        ?\Closure $symbolMarkerAscent = null,
    ) {
        $this->sourceTexts = new \SplObjectStorage();
        $this->replacements = new \SplObjectStorage();
        $highlights = [];
        $targetTexts = [];
        foreach ($states as $element) {
            if ($element === $element->ownerDocument->documentElement) {
                $highlights = ($states[$element] ?? [])['highlights'] ?? [];
                $this->collectTextSources = ($states[$element] ?? [])['collect-text-sources'] ?? false;
                foreach (($states[$element] ?? [])['target-texts'] ?? [] as [$pattern, $nodes]) {
                    $members = new \SplObjectStorage();
                    foreach ($nodes as $node) {
                        $members[$node] = true;
                    }
                    $targetTexts[] = [$pattern, $members];
                }
            }
        }
        $this->generated = new GeneratedContent($styles, $resolver, $resources, $highlights, $targetTexts, $symbolMarkerAscent);
        $generated = $this->generated;
        $resolution = $this->resolution;
        $this->newControls = static fn (): ControlBoxes => new ControlBoxes($styles, $states, $resolver, $generated, $anonymousGroups, $resolution);
        if ($this->collectTextSources) {
            $this->textSourceOrder = new \SplObjectStorage();
        }
    }

    private function controls(): ControlBoxes
    {
        return $this->controls ??= ($this->newControls)();
    }

    /** The control boxes for a select or one of its parts, which every node asks: the others neither need nor load them. */
    private function selectControls(\Dom\Node $node): ?ControlBoxes
    {
        return $node instanceof \Dom\Element && \in_array($node->localName, ['select', 'optgroup', 'option'], true) ? $this->controls() : null;
    }

    /**
     * @return list<array{\Dom\Element, string, list<array{\Dom\Text, string, int, int}>}>
     *
     * @internal
     */
    public function getTextSources(): array
    {
        return $this->textSources;
    }

    /**
     * Reuses the boxes of unchanged plain block subtrees kept by an earlier build.
     *
     * @internal
     */
    public function reuseBoxes(?BoxReuse $reuse): void
    {
        $this->reuse = $reuse;
    }

    public function build(\Dom\Node $node, array $inherited = [], int $depth = 0): Box
    {
        try {
            return $this->buildNode($node, $inherited, $depth);
        } finally {
            $this->controls?->reset();
            $this->replacements = new \SplObjectStorage();
        }
    }

    public static function decorationStyle(array $style, array $inherited): array
    {
        if (\in_array($inherited['text-decoration-line'] ?? '', ['', 'none'], true) && \in_array($style['text-decoration-line'] ?? '', ['', 'none'], true)) {
            return $style;
        }
        $ancestorLines = array_filter(explode(' ', $inherited['text-decoration-line'] ?? ''), static fn (string $line): bool => !\in_array($line, ['', 'none'], true));
        $ownLines = array_filter(explode(' ', $style['text-decoration-line'] ?? ''), static fn (string $line): bool => !\in_array($line, ['', 'none'], true));
        if ($ancestorLines || $ownLines) {
            if (!$ownLines) {
                foreach (['style', 'color', 'thickness'] as $part) {
                    if (isset($inherited['text-decoration-'.$part])) {
                        $style['text-decoration-'.$part] = $inherited['text-decoration-'.$part];
                    }
                }
            }
            $style['text-decoration-line'] = implode(' ', array_unique([...$ancestorLines, ...$ownLines]));
            $style['text-decoration-color'] ??= $style['color'] ?? '#000000';
        }

        return $style;
    }

    public static function inputStyle(array $style): array
    {
        return array_filter($style, static fn (string $property): bool => !str_starts_with($property, '-renderer-'), \ARRAY_FILTER_USE_KEY);
    }

    /**
     * Gives back the keyword normal or the number that the computed style holds as a length, for layout to resolve
     * them against the font of the box as Chrome does.
     */
    public function lineHeightStyle(array $style, \Dom\Element $element, ?string $role = null): array
    {
        if ([] === $style || false === $line = $this->read('line-height', $element, $role)) {
            return $style;
        }
        // Only trusted computed provenance restores the keyword; authored renderer hints are filtered out.
        if (true === $line) {
            $style['line-height'] = 'normal';
        } elseif (isset($style['line-height'], $style['font-size']) && abs((float) $style['line-height'] - (float) $style['font-size'] * max(0.0, (float) $line)) <= 1e-9 * max(1.0, (float) $style['line-height'])) {
            // A number, as long as the computed length is still its product with the font size
            $style['line-height'] = $line;
        }

        return $style;
    }

    public function usedStyle(\Dom\Node $node, string $role = ''): array
    {
        $style = ($this->usedStyles[$node] ?? [])[$role] ?? [];
        foreach ($style as $property => $value) {
            if (!\is_string($property) || !\is_string($value)) {
                throw new InvalidArgumentException('Used presentation styles must contain string declarations.');
            }
        }

        return $style;
    }

    public function buildOption(\Dom\Element $option, array $inherited, int $depth): Box
    {
        return $this->buildNode($option, $inherited, $depth);
    }

    /**
     * Marks the subtrees being built as depending on the rest of the document, or as too large to keep.
     */
    public function impure(): void
    {
        if ($this->recordings) {
            $this->recordings[array_key_last($this->recordings)] = ['reads' => [], 'impure' => true];
        }
    }

    /**
     * State hints describe their own element: children do not inherit them.
     *
     * @param array<string, string> $style
     *
     * @return array<string, string>
     */
    public static function withoutStateHints(array $style): array
    {
        foreach (self::STATE_HINTS as $hint) {
            if (isset($style[$hint])) {
                return array_diff_key($style, array_flip(self::STATE_HINTS));
            }
        }

        return $style;
    }

    public function read(string $kind, \Dom\Element $element, mixed $argument): mixed
    {
        $value = $this->lookup($kind, $element, $argument);
        if ($this->recordings && !$this->recordings[$top = array_key_last($this->recordings)]['impure']) {
            if (\count($this->recordings[$top]['reads']) >= BoxReuse::MAX_ENTRY_VALUES) {
                $this->impure();
            } else {
                $this->recordings[$top]['reads'][] = [$kind, $element, $argument, $value];
            }
        }

        return $value;
    }

    /**
     * @param bool $naturalRatio Whether the box has a ratio of its own, as a loaded image does, which wins over that of its
     *                           attributes
     */
    private static function imageDimensions(\Dom\Element $node, array $style, bool $naturalRatio = false): array
    {
        foreach (['width', 'height'] as $dimension) {
            if (!isset($style[$dimension]) && is_numeric($node->getAttribute($dimension))) {
                $style[$dimension] = $node->getAttribute($dimension).'px';
            }
        }
        // Like Chrome, the width and height attributes also give the box an aspect ratio, which an image that does not load
        // keeps (HTML, "map to the aspect-ratio property (using dimension rules)"). It is left out beside a natural ratio,
        // which auto prefers: the layout reads a declared aspect-ratio as one that replaces it
        if (!$naturalRatio && !isset($style['aspect-ratio']) && \in_array($node->localName, ['img', 'input', 'video'], true) && is_numeric($width = $node->getAttribute('width')) && is_numeric($height = $node->getAttribute('height'))) {
            $style['aspect-ratio'] = 'auto '.$width.' / '.$height;
        }

        return $style;
    }

    private function finish(\Dom\Node $node, string $display, array $style, array $children, ?string $text, ?ImageResource $image, ?TextSelection $selection, array $state, ?int $topLayer, ?ReplacedContentInterface $replacement = null): Box
    {
        $borderImage = null;
        $borderSource = $style['border-image-source'] ?? 'none';
        $borderSource = ImageSource::imageSet($borderSource, $this->resolution)[0] ?? $borderSource;
        if (null !== $borderUrl = ImageSource::url($borderSource)) {
            $this->impure();
            $borderImage = $this->resources->image($borderUrl, 'none' !== strtolower(trim($style['image-orientation'] ?? 'from-image')));
        }

        if ($node instanceof \Dom\Element && \in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
            $this->impure();
        }
        // An anchor set by state is dropped once it leaves the document
        if (isset($state['anchor'])) {
            $this->impure();
        }
        $anchor = $state['anchor'] ?? null;
        if ($node instanceof \Dom\Element && \in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true) && str_starts_with($name = trim($style['position-anchor'] ?? ''), '--')) {
            $anchor = $this->namedAnchor($node, $name);
        }
        if (!$anchor instanceof \Dom\Element || !$node instanceof \Dom\Element || $anchor->ownerDocument !== $node->ownerDocument || !$anchor->isConnected) {
            $anchor = null;
        }

        $positionTries = $node instanceof \Dom\Element && \in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true) ? Anchor::alternatives($style, $this->resolver->getPositionTries(), $this->remainingPositionAlternatives, $this->allowUnitlessLengths) : [];
        $this->remainingPositionAlternatives -= \count($positionTries);
        $references = [];
        if ($node instanceof \Dom\Element && \in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
            $referenceStyles = [$style];
            foreach ($positionTries as [$alternative]) {
                $referenceStyles[] = $alternative;
            }
            foreach ($referenceStyles as $referenceStyle) {
                foreach (Anchor::references($referenceStyle) as $name) {
                    if (!\array_key_exists($name, $references)) {
                        $references[$name] = $this->namedAnchor($node, $name);
                    }
                }
            }
        }

        return new Box($node, $display, $style, $children, $text, $image, $selection, null, $topLayer, $borderImage, $anchor, $replacement, $references, $positionTries, $state['table-spans'] ?? []);
    }

    private function ruby(array $children, array $style): array
    {
        $roles = $blank = [];
        foreach ($children as $i => $box) {
            $roles[$i] = $box->display;
            $blank[$i] = null !== $box->text && '' === trim($box->text, " \t\n\r\f");
        }
        $result = [];
        foreach (RubySegments::pair($roles, $blank) as [$base, $annotation]) {
            $pairStyle = array_intersect_key($style, array_flip(['color-scheme', 'text-shadow', 'color', 'font-family', 'font-size', 'font-weight', 'font-style', 'font-variant-caps', 'font-variant-numeric', 'font-variant-position', 'line-height', 'ruby-position', 'ruby-align', 'visibility', 'direction']));
            foreach (['ruby-position', 'ruby-align'] as $property) {
                if (null !== $annotation && isset($children[$annotation]->style[$property])) {
                    $pairStyle[$property] = $children[$annotation]->style[$property];
                }
            }
            $parts = [new Box(null, 'ruby-base', $pairStyle, \array_map(static fn (int $id) => $children[$id], $base))];
            if (null !== $annotation) {
                $annotationStyle = array_replace($pairStyle, array_intersect_key($children[$annotation]->style, array_flip(['font-family', 'font-size', 'font-weight', 'font-style', 'font-variant-caps', 'font-variant-numeric', 'font-variant-position', 'line-height', 'color'])));
                $parts[] = new Box(null, 'ruby-text', $annotationStyle, [$children[$annotation]]);
            }
            $result[] = new Box(null, 'ruby-pair', $pairStyle, $parts);
        }

        return $result;
    }

    private function namedAnchor(\Dom\Element $target, string $name): ?\Dom\Element
    {
        $this->impure();
        if (null === $this->namedAnchors) {
            $this->namedAnchors = [];
            $entries = 0;
            foreach ($this->styles as $node) {
                if (!$node instanceof \Dom\Element || $node->ownerDocument !== $target->ownerDocument || !$node->isConnected || \in_array(($this->styles[$node] ?? [])['display'] ?? 'inline', ['none', 'contents'], true)) {
                    continue;
                }
                foreach (preg_split('/[\s,]+/', trim(($this->styles[$node] ?? [])['anchor-name'] ?? ''), -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $anchorName) {
                    if (!str_starts_with($anchorName, '--') || null === $scope = $this->anchorScope($node, $anchorName)) {
                        continue;
                    }
                    $id = spl_object_id($node);
                    if (isset($this->namedAnchors[$anchorName][$scope]['ids'][$id])) {
                        continue;
                    }
                    if (++$entries > 100000) {
                        throw new LengthException('Named anchors exceed the document index limit.');
                    }
                    $this->namedAnchors[$anchorName][$scope] ??= ['flow' => [], 'positioned' => [], 'ids' => []];
                    $kind = \in_array(($this->styles[$node] ?? [])['position'] ?? 'static', ['absolute', 'fixed'], true) ? 'positioned' : 'flow';
                    $this->namedAnchors[$anchorName][$scope][$kind][] = $node;
                    $this->namedAnchors[$anchorName][$scope]['ids'][$id] = true;
                }
            }
            foreach (array_keys($this->namedAnchors) as $anchorName) {
                foreach (array_keys($this->namedAnchors[$anchorName]) as $scope) {
                    foreach (['flow', 'positioned'] as $kind) {
                        usort($this->namedAnchors[$anchorName][$scope][$kind], static fn (\Dom\Element $a, \Dom\Element $b): int => $a === $b ? 0 : (($a->compareDocumentPosition($b) & \Dom\Node::DOCUMENT_POSITION_FOLLOWING) ? -1 : 1));
                    }
                }
            }
        }
        $scope = $this->anchorScope($target, $name);
        $index = null !== $scope ? ($this->namedAnchors[$name][$scope] ?? null) : null;
        if (null === $index) {
            return null;
        }
        // CSS chooses the nearest eligible ancestor, otherwise the last eligible name in tree order.
        if (null !== $ancestor = $this->nearestNamedAncestor($target, $name, $scope)) {
            return $ancestor;
        }
        $flow = $index['flow'] ? $index['flow'][array_key_last($index['flow'])] : null;
        if (null !== $flow && $target->contains($flow)) {
            $flow = self::precedingAnchor($index['flow'], $target);
        }
        $positioned = self::precedingAnchor($index['positioned'], $target);

        return null === $flow ? $positioned : (null !== $positioned && ($flow->compareDocumentPosition($positioned) & \Dom\Node::DOCUMENT_POSITION_FOLLOWING) ? $positioned : $flow);
    }

    private function anchorScope(\Dom\Element $element, string $name): ?string
    {
        if (null === $context = $this->anchorContext($element)) {
            return null;
        }
        $tree = $element->getAttribute(Selector::TREE_ATTRIBUTE);
        for ($link = $context[0][null === $tree ? '' : '-'.$tree] ?? null; null !== $link; $link = $link[2]) {
            if (isset($link[1]['all']) || isset($link[1][$name])) {
                return ($tree ?? '').'|'.$link[0];
            }
        }

        return ($tree ?? '').'|0';
    }

    /**
     * Gives the nearest ancestor of the target indexed under the name in its scope, walking only anchor-named
     * ancestors and remembering the answer for every one passed, up to as many answers as there are elements: many names
     * looked up through deep trees then walk again rather than take memory for each name and each ancestor.
     */
    private function nearestNamedAncestor(\Dom\Element $target, string $name, string $scope): ?\Dom\Element
    {
        if (null === $parent = $target->parentElement) {
            return null;
        }
        $key = $name.'|'.$scope;
        $ids = $this->namedAnchors[$name][$scope]['ids'] ?? [];
        $passed = [];
        $found = null;
        for ($link = $this->anchorContext($parent)[1] ?? null; null !== $link; $link = $link[2]) {
            $id = spl_object_id($link[0]);
            if (isset($this->nearestAnchors[$key][$id])) {
                $found = $this->nearestAnchors[$key][$id] ?: null;
                break;
            }
            $passed[] = $id;
            if (isset($link[1][$name], $ids[$id])) {
                $found = $link[0];
                break;
            }
        }
        if (($this->nearestAnchorEntries += \count($passed)) <= \count($this->styles)) {
            foreach ($passed as $id) {
                $this->nearestAnchors[$key][$id] = $found ?? false;
            }
        }

        return $found;
    }

    /**
     * Gives null for an element inside a skipped subtree, otherwise the chains of its anchor-scope ancestors by tree
     * and of its anchor-named ancestors, both including the element. Each element is computed once per build from its
     * parent, so that lookups stay linear in the depth of the document.
     *
     * @return ?array{array<string, array>, ?array}
     */
    private function anchorContext(\Dom\Element $element): ?array
    {
        $contexts = $this->anchorContexts ??= new \SplObjectStorage();
        $pending = [];
        for ($ancestor = $element; null !== $ancestor && !$contexts->offsetExists($ancestor); $ancestor = $ancestor->parentElement) {
            $pending[] = $ancestor;
        }
        $context = null !== $ancestor ? $contexts[$ancestor] : [[], null];
        for ($i = \count($pending) - 1; $i >= 0; --$i) {
            $node = $pending[$i];
            $style = $this->styles[$node] ?? [];
            if (null !== $context && ('hidden' === ($style['content-visibility'] ?? 'visible') || 'none' === ($style['display'] ?? 'inline'))) {
                $context = null;
            }
            if (null !== $context) {
                if ($names = preg_split('/[\s,]+/', trim($style['anchor-scope'] ?? ''), -1, \PREG_SPLIT_NO_EMPTY) ?: []) {
                    $tree = $node->getAttribute(Selector::TREE_ATTRIBUTE);
                    $key = null === $tree ? '' : '-'.$tree;
                    $context[0][$key] = [spl_object_id($node), array_flip($names), $context[0][$key] ?? null];
                }
                if ($names = preg_split('/[\s,]+/', trim($style['anchor-name'] ?? ''), -1, \PREG_SPLIT_NO_EMPTY) ?: []) {
                    $context[1] = [$node, array_flip($names), $context[1]];
                }
            }
            $contexts[$node] = $context;
        }

        return $context;
    }

    /** @param list<\Dom\Element> $candidates */
    private static function precedingAnchor(array $candidates, \Dom\Element $target): ?\Dom\Element
    {
        $low = 0;
        $high = \count($candidates);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($candidates[$middle] !== $target && ($candidates[$middle]->compareDocumentPosition($target) & \Dom\Node::DOCUMENT_POSITION_FOLLOWING)) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low > 0 ? $candidates[$low - 1] : null;
    }

    private function projectedChildren(\Dom\Node $owner, array $style, int $depth): iterable
    {
        if (!isset($this->anonymousGroups[$owner])) {
            yield from iterator_to_array($owner->childNodes, false);

            return;
        }
        yield from $this->projectedItems($this->anonymousGroups[$owner], $owner, $style, $depth);
    }

    private function projectedItems(array $items, \Dom\Node $owner, array $inherited, int $depth): iterable
    {
        if ($depth >= 512) {
            throw new InvalidArgumentException('Anonymous presentation nesting exceeds the box depth limit.');
        }
        foreach ($items as $item) {
            if (++$this->projectedItems > 100000) {
                throw new LengthException('Anonymous presentation exceeds the box count limit.');
            }
            if ($item instanceof \Dom\Node) {
                $projectedNodes = $this->projectedNodes ??= new \SplObjectStorage();
                if ($item->parentNode !== $owner || isset($projectedNodes[$item])) {
                    throw new InvalidArgumentException('Anonymous presentation must reference each semantic child at most once in its native parent.');
                }
                $projectedNodes[$item] = true;
                yield $item;
                continue;
            }
            if (!\is_array($item) || !isset($item['style'], $item['children']) || !\is_array($item['style']) || !\is_array($item['children'])) {
                throw new InvalidArgumentException('Anonymous presentation requires style and children arrays.');
            }
            foreach ($item['style'] as $property => $value) {
                if (!\is_string($property) || !\is_string($value)) {
                    throw new InvalidArgumentException('Anonymous presentation styles must contain string declarations.');
                }
            }
            $style = array_replace(array_intersect_key($inherited, array_flip(self::INHERITED_INLINE)), $item['style']);
            if ('none' === ($style['display'] ?? 'block')) {
                continue;
            }
            $children = [];
            foreach ($this->projectedItems($item['children'], $owner, $style, $depth + 1) as $child) {
                $box = $child instanceof Box ? $child : $this->build($child, $style, $depth + 1);
                if ('contents' === $box->display) {
                    array_push($children, ...$box->children);
                } elseif ('none' !== $box->display) {
                    $children[] = $box;
                }
            }
            yield new Box(null, $style['display'] ?? 'block', $style, $children);
        }
    }

    /**
     * The first grapheme of the text that goes on the line after a text node, in the inline elements around it.
     *
     * @param \SplObjectStorage<\Dom\Element, array<string, string>> $styles
     */
    private static function followingGrapheme(\Dom\Text $node, \SplObjectStorage $styles): ?string
    {
        $current = $node;
        $descend = false;
        for ($budget = 64; $budget > 0; --$budget) {
            if ($descend && null !== $current->firstChild) {
                $current = $current->firstChild;
            } else {
                while (null === $current->nextSibling) {
                    $current = $current->parentElement;
                    // The line ends with the inline elements around the text
                    if (null === $current || !\in_array(($styles[$current] ?? [])['display'] ?? 'block', ['inline', 'contents'], true)) {
                        return null;
                    }
                }
                $current = $current->nextSibling;
            }
            $descend = false;
            if ($current instanceof \Dom\Text) {
                // Whitespace alone collapses away, or ends the line before a block or a break
                if ('' !== trim($current->textContent, " \t\n\r\f")) {
                    return preg_match('/^\X/u', $current->textContent, $grapheme) ? $grapheme[0] : null;
                }
                continue;
            }
            if (!$current instanceof \Dom\Element) {
                continue;
            }
            $style = $styles[$current] ?? [];
            $display = $style['display'] ?? 'inline';
            // Nor does the text of a box out of the flow go on the line
            if ('none' === $display || 'none' !== ($style['float'] ?? 'none') || \in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
                continue;
            }
            if (!\in_array($display, ['inline', 'contents'], true) || \in_array($current->localName, ['br', 'wbr', 'img', 'input', 'textarea', 'select', 'button', 'svg', 'math', 'video', 'audio', 'iframe', 'object', 'embed', 'canvas', 'ruby'], true)) {
                return null;
            }
            $descend = true;
        }

        return null;
    }

    /**
     * @param bool $buttons   Whether rules give scroll buttons content
     * @param bool $generated Whether rules give a ::before or an ::after content, which the quotes of a <q> also have
     */
    private function inlineNeighbor(\Dom\Node $node, bool $after, bool $buttons, bool $generated): bool
    {
        $styles = $this->styles;
        $sibling = $after ? $node->nextSibling : $node->previousSibling;
        while (null !== $sibling) {
            if ($sibling instanceof \Dom\Text && '' !== trim($sibling->textContent)) {
                return true;
            }
            // The scroll buttons of an element follow it, before what follows it, and its box when that is in the flow
            if ($buttons && $sibling instanceof \Dom\Element && !($after && self::inFlow($sibling, $styles)) && $this->inlineScrollButtons($sibling)) {
                return !self::inItemContainer($sibling, $styles);
            }
            // Out of flow, an element is no neighbor: the spaces around it collapse as if it were not there
            if ($sibling instanceof \Dom\Element && self::inFlow($sibling, $styles)) {
                $display = ($styles[$sibling] ?? [])['display'] ?? 'inline';

                // Nor is the item of a flex or grid container, which a text beside it never shares a line with
                return \in_array($display, ['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby', 'contents'], true) && ('contents' === $display || !self::inItemContainer($sibling, $styles));
            }
            $sibling = $after ? $sibling->nextSibling : $sibling->previousSibling;
        }
        if (null === $parent = $node->parentElement) {
            return false;
        }
        // The ::before or ::after of the parent is on the line before or after its children when it puts something there
        if (($generated || 'q' === $parent->localName) && $this->inlineGeneratedContent($parent, $after)) {
            return true;
        }
        $parentStyle = $styles[$parent] ?? [];
        $display = $parentStyle['display'] ?? 'block';

        // A floated or absolutely positioned inline box is a block container, whose lines start and end inside it, as is a
        // flex or grid item
        return \in_array($display, ['inline', 'contents'], true) && 'none' === ($parentStyle['float'] ?? 'none') && !\in_array($parentStyle['position'] ?? 'static', ['absolute', 'fixed'], true) && ('contents' === $display || !self::inItemContainer($parent, $styles))
            && ($after && $buttons && $this->inlineScrollButtons($parent) || $this->inlineNeighbor($parent, $after, $buttons, $generated));
    }

    /**
     * Whether an element has a box in the flow: out of it, an element is no neighbor, and the spaces around it collapse
     * as if it were not there.
     *
     * @param \SplObjectStorage<\Dom\Element, array<string, string>> $styles
     */
    private static function inFlow(\Dom\Element $element, \SplObjectStorage $styles): bool
    {
        $style = $styles[$element] ?? [];

        return 'none' !== ($style['display'] ?? 'inline') && !Box::isAbsolutelyPositioned($style) && 'none' === ($style['float'] ?? 'none');
    }

    /**
     * Whether the ::before or the ::after of an element is on the line of its children, which the spaces of the text beside
     * it stay before, as in Chrome: an atomic inline box, an inline block, flex, grid or table, whatever its content, or
     * inline content that generates something. Content that generates nothing leaves them at the edge of the line, as does
     * a block, a float, an absolutely positioned box, or an item of a flex or grid container, but one of display contents,
     * whose content joins the texts beside it.
     */
    private function inlineGeneratedContent(\Dom\Element $element, bool $after): bool
    {
        $name = $after ? 'after' : 'before';
        $quote = 'q' === $element->localName && Namespaces::HTML === $element->namespaceURI;
        if (!$quote && !$this->read('pseudo', $element, $name)) {
            return false;
        }
        // Only the properties read here: the rest of the style of the box its content would have is not needed
        /** @var array<string, string> $style */
        $style = array_replace($this->read('style', $element, $name), $this->usedStyle($element, $name));
        $display = $style['display'] ?? 'inline';
        $parentDisplay = ($this->styles[$element] ?? [])['display'] ?? 'inline';
        if ('none' !== ($style['float'] ?? 'none') || Box::isAbsolutelyPositioned($style) || 'contents' !== $display && (\in_array($parentDisplay, ['flex', 'inline-flex', 'grid', 'inline-grid', '-webkit-box', '-webkit-inline-box'], true) || 'contents' === $parentDisplay && self::inItemContainer($element, $this->styles))) {
            return false;
        }
        if (null === $tokens = CssGeneratedContent::tokens($style['content'] ?? ($quote ? ($after ? 'close-quote' : 'open-quote') : 'none'))) {
            return false;
        }
        if (\in_array($display, ['inline-block', 'inline-flex', 'inline-grid', 'inline-table'], true)) {
            return true;
        }
        if (!\in_array($display, ['inline', 'contents', 'ruby'], true)) {
            return false;
        }
        // An attribute is read from the element, which a kept subtree would not see change
        if (array_any($tokens, static fn (array $token): bool => null !== ($token[3] ?? null))) {
            $this->impure();
        }

        return ContentResolver::generatesContent($tokens, $element, $style['quotes'] ?? ($this->styles[$element] ?? [])['quotes'] ?? 'auto');
    }

    /** Whether the scroll buttons of an element put a box or the content of one of display contents on the line after it. */
    private function inlineScrollButtons(\Dom\Element $element): bool
    {
        if (!self::hasScrollButtons($this->styles[$element] ?? [])) {
            return false;
        }
        foreach ($this->read('scroll-buttons', $element, null) as $direction) {
            $style = $this->generated->pseudoStyle($element, 'scroll-button('.$direction.')', $this);
            if (!\in_array(strtolower(trim($style['content'] ?? 'none')), ['none', 'normal'], true) && (str_starts_with($display = $style['display'] ?? 'inline', 'inline') || \in_array($display, ['contents', 'ruby'], true)) && 'none' === ($style['float'] ?? 'none') && !Box::isAbsolutelyPositioned($style)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Like Chrome, any box can have scroll buttons, which scroll it when it is a scroll container, but one whose contents
     * are skipped.
     *
     * @param array<string, string> $style
     */
    private static function hasScrollButtons(array $style): bool
    {
        return !\in_array($style['display'] ?? 'inline', ['none', 'ruby-pair'], true) && !Containment::skipsContents($style);
    }

    /**
     * The scroll buttons and the scroll marker group of an element, before and after its box.
     *
     * @param array<string, string> $style
     * @param array<string, string> $inherited
     *
     * @return array{list<Box>, list<Box>}
     */
    private function scrollControls(\Dom\Element $node, string $display, array $style, array $inherited): array
    {
        if (!($group = ScrollControls::hostsMarkerGroup(['display' => $display] + $style)) && !($this->resolver->hasScrollControls() && self::hasScrollButtons(['display' => $display] + $style))) {
            return [[], []];
        }

        return $this->generated->scrollControls($node, $style, $node === $node->ownerDocument->documentElement ? $style : $inherited, $group, $this);
    }

    /**
     * Whether an element is a child of a flex or grid container, through the elements with no box of their own, but the
     * content of an open <details> after its summary, which is in a block.
     *
     * @param \SplObjectStorage<\Dom\Element, array<string, string>> $styles
     */
    private static function inItemContainer(\Dom\Element $element, \SplObjectStorage $styles): bool
    {
        for ($child = $element, $parent = $element->parentElement; null !== $parent; $child = $parent, $parent = $parent->parentElement) {
            $display = ($styles[$parent] ?? [])['display'] ?? 'block';
            if ('contents' !== $display) {
                return \in_array($display, ['flex', 'inline-flex', 'grid', 'inline-grid'], true)
                    && !('details' === $parent->localName && Namespaces::HTML === $parent->namespaceURI && $parent->hasAttribute('open') && !Details::isSummary($parent, $child));
            }
        }

        return false;
    }

    private function beforeContent(\Dom\Element $node, array $style, bool $replaced = false): array
    {
        $this->generated->enter($node, $style);
        $this->selectControls($node)?->checkmark($node, $style, $this);

        return $this->generated->before($node, $style, $replaced, $this);
    }

    private function afterContent(\Dom\Element $node, array $style, bool $replaced = false): ?Box
    {
        return $this->generated->after($node, $style, $replaced, $this);
    }

    // Source counter/pseudo scopes remain nested; only visual owner ancestry is flattened.
    private function overflowChildren(\Dom\Node $owner, array $inherited, int $depth, bool $closedDetails, ?\Dom\Element $summary): iterable
    {
        $stack = [[$this->overflowItems($owner, $inherited, $depth, $closedDetails, $summary), null, null, false]];
        while ($stack) {
            $index = \count($stack) - 1;
            [$items, $node, $scope, $advance] = $stack[$index];
            if ($advance) {
                $items->next();
                $stack[$index][3] = false;
            }
            if (!$items->valid()) {
                array_pop($stack);
                if (null !== $scope && $scope['entered'] && null !== $after = $this->afterContent($node, $scope['style'], $scope['replaced'])) {
                    yield $after;
                }
                yield from $scope['controls'] ?? [];
                continue;
            }
            $child = $items->current();
            $stack[$index][3] = true;
            if (--$this->remainingInlineFragments < 0) {
                throw new LengthException('Depth flattening exceeds the box count limit.');
            }
            if ($child instanceof Box) {
                yield $child;
                continue;
            }
            $childScope = null;
            $box = $this->buildNode($child, self::slotStyle($node ?? $owner, $scope['style'] ?? $inherited, $child), $depth + 1, true, $childScope);
            if ('none' !== $box->display) {
                yield $box;
            }
            if (null !== $childScope && $childScope['descend']) {
                $closed = $child instanceof \Dom\Element && 'details' === $child->localName && !$child->hasAttribute('open');
                $stack[] = [$this->overflowItems($child, $childScope['style'], $depth + 1, $closed, $closed ? Details::summary($child) : null), $child, $childScope, false];
            } elseif (null !== $childScope && $childScope['entered'] && null !== $after = $this->afterContent($child, $childScope['style'], $childScope['replaced'])) {
                yield $after;
            }
        }
    }

    /**
     * The style a child of a box is built in: like Chrome, the content of an open flex or grid <details> after its summary
     * is in a block, of which it is no item, as buildNode() builds it.
     *
     * @param array<string, string> $style
     *
     * @return array<string, string>
     */
    private static function slotStyle(\Dom\Node $parent, array $style, \Dom\Node $child): array
    {
        if (!$parent instanceof \Dom\Element || 'details' !== $parent->localName || Namespaces::HTML !== $parent->namespaceURI || !$parent->hasAttribute('open')
            || !\in_array($style['display'] ?? 'block', ['flex', 'inline-flex', 'grid', 'inline-grid'], true) || Details::isSummary($parent, $child)) {
            return $style;
        }

        return ['display' => 'block'] + $style;
    }

    private function overflowItems(\Dom\Node $owner, array $style, int $depth, bool $closedDetails, ?\Dom\Element $summary): \Generator
    {
        foreach ($closedDetails || null === $this->anonymousGroups ? $owner->childNodes : $this->projectedChildren($owner, $style, $depth) as $child) {
            if ($closedDetails && $child !== $summary) {
                continue;
            }
            if ($child instanceof Box || $child instanceof \Dom\Element || $child instanceof \Dom\Text) {
                yield $child;
            }
        }
    }

    private function buildNode(\Dom\Node $node, array $inherited, int $depth, bool $shallow = false, ?array &$scope = null): Box
    {
        if (0 === $depth) {
            $this->beginBuild();
        }
        $projectedContent = $node instanceof \Dom\Element && null !== $this->anonymousGroups && isset($this->anonymousGroups[$node]);
        $state = $node instanceof \Dom\Element ? ($this->states[$node] ?? []) : [];
        $style = $this->nodeStyle($node, $inherited, $state);
        if (0 === $depth && $node instanceof \Dom\Element && $node === $node->ownerDocument->documentElement && ($document = $this->semanticDocument ?? $node->ownerDocument) instanceof \Dom\HTMLDocument && !DocumentMode::isDefinitelyStandards($document)) {
            // The layout of a document in quirks or limited-quirks mode applies the quirks of browsers, and those of quirks mode
            // with their style sheet only, as another style sheet is not that of a browser
            $style['-renderer-quirks'] = $this->resolver->hasHtmlUserAgent() && DocumentMode::isQuirks($document) ? 'quirks' : 'limited-quirks';
        }
        if ($node instanceof \Dom\Element && isset(HtmlUserAgent::QUIRKY_MARGINS[$node->localName]) && null !== $quirky = $this->quirkyMargins($node)) {
            $style['-renderer-quirky-margins'] = $quirky;
        }
        $display = $node instanceof \Dom\Text ? 'inline' : ($style['display'] ?? 'block');
        // Like Chrome, an annotation in an inline box other than a ruby, as in an rtc, is an inline box
        // and so are the bases and annotation containers it does not tell apart, even when a style sheet displays them as such
        if ('ruby-text' === $display && 'inline' === ($inherited['display'] ?? null) || \in_array($display, ['ruby-base', 'ruby-text-container'], true)) {
            $display = $style['display'] = 'inline';
        }
        // Like Chrome, a part of a table that is floated, absolutely positioned or a flex or grid item is a block, which holds
        // its rows or cells in an anonymous table
        if ($node instanceof \Dom\Element && str_starts_with($display, 'table-') && self::blockified($style, $inherited)) {
            $display = $style['display'] = 'block';
        }
        $replacement = null;
        if (null !== $this->replacedContentResolver && $node instanceof \Dom\Element && 'none' !== $display && !('input' === $node->localName && 'hidden' === strtolower($node->getAttribute('type') ?? ''))) {
            $replacement = $this->read('replaced', $node, $this->styles[$node] ?? $style);
        }
        if (null === $replacement && 'none' !== $display) {
            $replacement = EmbeddedContent::blank($node, $style, fn (): bool => $node instanceof \Dom\Element && null !== $this->image($node, $style, false));
            if (null !== $replacement && $node instanceof \Dom\Element && 'canvas' !== $node->localName) {
                // Like the dimensions of a poster or an image, those of a video or an object without one
                $style = self::imageDimensions($node, $style, null !== $replacement->getIntrinsicSize()->aspectRatio);
                // Like Chrome, a video without a poster that its style gives an aspect ratio, as its width and height attributes
                // do, has no natural size: it is laid out as an image of an aspect ratio alone
                if ('video' === $node->localName && null !== self::declaredRatio($style)) {
                    $style['-renderer-ratio-only'] = '1';
                    $replacement = new BlankContent($replacement->getIntrinsicSize()->preferredWidth, $replacement->getIntrinsicSize()->height, false, true);
                }
            }
        }
        $htmlControl = $node instanceof \Dom\Element && \in_array($node->localName, ['input', 'textarea', 'button', 'select', 'progress', 'meter'], true) && $this->resolver->hasHtmlUserAgent();
        if ($htmlControl && !isset($style['appearance']) && $this->read('authored', $node, ['appearance'])) {
            // With the HTML user agent style sheet, the appearance an author gives its initial value, as all: unset does, is
            // none, that of a control without its native look
            $style['appearance'] = 'none';
        }
        if ($htmlControl && Namespaces::HTML === $node->namespaceURI && (!\in_array($node->localName, ['progress', 'meter'], true) || 'none' !== ($style['appearance'] ?? 'auto')) && (str_starts_with($display, 'table') || 'inline-table' === $display)) {
            // Like Chrome, a form control, a progress bar or a meter of its native look is no part of a table with the HTML user
            // agent style sheet: one of a table display lays out as a block, one of another table display as an inline block
            $style['display'] = $display = 'table' === $display ? 'block' : 'inline-block';
        }
        if ($node instanceof \Dom\Element && 'inline' === $display) {
            // Like Chrome, a checkbox or a radio button without its native look is an inline box, that its sizes do not apply to,
            // with the HTML user agent style sheet
            $plain = $htmlControl && 'input' === $node->localName && 'none' === ($style['appearance'] ?? 'auto') && \in_array(strtolower($node->getAttribute('type') ?? ''), ['checkbox', 'radio'], true);
            // and so is a progress bar or a meter without its native look that an author makes inline, as all: unset does
            $plain = $plain || $htmlControl && \in_array($node->localName, ['progress', 'meter'], true) && 'none' === ($style['appearance'] ?? 'auto');
            $atomic = null !== $replacement || !$plain && \in_array($node->localName, ['img', 'svg', 'input', 'textarea', 'button', 'select', 'progress', 'meter', 'canvas', 'video', 'iframe', 'embed'], true);
            if ($atomic) {
                $style['-renderer-atomic-inline'] = '1';
            } elseif ((isset($style['container-type']) || isset($style['container']) || isset($style['contain'])) && \in_array($inherited['display'] ?? 'block', Containment::ITEM_PARENTS, true)) {
                // A flex or grid item is a block, which containment applies to
                $style['-renderer-blockified'] = '1';
            }
            // Like Chrome, a form control lays out as an inline block, whose sizes apply, also when it is inline
            if ('hidden' === strtolower(trim($style['content-visibility'] ?? 'visible')) && $atomic || null === $replacement && !$plain && \in_array($node->localName, ['input', 'textarea', 'button', 'select', 'progress', 'meter'], true)) {
                $style['display'] = $display = 'inline-block';
            }
            // and so does a fieldset, which is always a block container
            if ('fieldset' === $node->localName && Namespaces::HTML === $node->namespaceURI) {
                $style['display'] = $display = 'inline-block';
            }
            // Like Chrome, a flex or grid item is a block, whose lines are its own
            // also through elements of display contents, as inlineNeighbor() finds one
            if (!$atomic && (\in_array($inherited['display'] ?? 'block', Containment::ITEM_PARENTS, true) || 'contents' === ($inherited['display'] ?? 'block') && self::inItemContainer($node, $this->styles))) {
                $style['display'] = $display = 'block';
            }
            // The legend of a fieldset is laid out as a block whatever its display
            $legend = 'legend' === $node->localName && 'fieldset' === $node->parentElement?->localName;
            if ('inline' === $display && !$atomic && !$legend && !Box::isAbsolutelyPositioned($style) && 'none' === ($style['float'] ?? 'none') && !\in_array($inherited['display'] ?? 'block', ['flex', 'inline-flex', 'grid', 'inline-grid', '-webkit-box', '-webkit-inline-box', 'contents'], true)) {
                // Like Chrome, a transform does not apply to an inline box, which wraps line by line as if it had none,
                // and neither do a width and its minimum and maximum
                unset($style['transform'], $style['translate'], $style['rotate'], $style['scale'], $style['width'], $style['min-width'], $style['max-width']);
            }
        }
        if ($node instanceof \Dom\Element && ('stretch' === ($style['width'] ?? null) || 'stretch' === ($style['height'] ?? null) || 'stretch' === ($style['min-width'] ?? null) || 'stretch' === ($style['min-height'] ?? null) || 'stretch' === ($style['max-width'] ?? null) || 'stretch' === ($style['max-height'] ?? null))) {
            $root = $node === $node->ownerDocument->documentElement;
            $style = StretchSize::resolve($style, $inherited, $root, !$root && $node->parentElement === $node->ownerDocument->documentElement, null !== $replacement || $htmlControl || \in_array($node->localName, ['img', 'svg', 'canvas', 'video', 'iframe', 'embed', 'object'], true));
        }
        if ($node instanceof \Dom\Element && Containment::skipsContents(['display' => $display] + $style) && !('input' === $node->localName && 'hidden' === strtolower($node->getAttribute('type') ?? ''))) {
            return $this->buildSkipped($node, $display, $style, $state, $projectedContent, $replacement);
        }
        if (null !== $replacement && $node instanceof \Dom\Element) {
            return ScrollControls::compose($this->buildReplaced($node, $display, $style, $state, $replacement), ...$this->scrollControls($node, $display, $style, $inherited));
        }
        $imageInput = $node instanceof \Dom\Element && 'input' === $node->localName && 'image' === strtolower($node->getAttribute('type') ?? '');
        $image = $node instanceof \Dom\Element && 'none' !== $display && !$projectedContent ? $this->image($node, $style, $imageInput) : null;
        $generatedBefore = [];
        $entered = $node instanceof \Dom\Element && 'none' !== $display;
        if ($entered) {
            $generatedBefore = $this->beforeContent($node, $style, null !== $image);
        }
        $details = $node instanceof \Dom\Element && Namespaces::HTML === $node->namespaceURI && 'details' === $node->localName;
        $closedDetails = $details && !$node->hasAttribute('open');
        $summary = $details ? Details::summary($node) : null;
        // Like Chrome, the content of an open flex or grid <details> is in a block, of which it is no item, unlike its summary
        $slotted = $details && !$closedDetails && !$shallow && \in_array($display, ['flex', 'inline-flex', 'grid', 'inline-grid'], true);
        if ($slotted) {
            $style['display'] = 'block';
        }
        $children = 'none' !== $display && !$shallow && null === $image ? $this->buildChildren($node, $style, $depth, $closedDetails, $summary, $slotted ? $display : null) : [];
        if ($slotted) {
            $style['display'] = $display;
        }
        // Like Chrome, the content of a closed <details> is an empty box after its summary that contains its layout, which
        // keeps the bottom margin of the summary in the <details>
        if ($closedDetails && !$shallow && \in_array($display, ['block', 'flow-root', 'list-item', 'inline-block'], true)) {
            $children[] = new Box(null, 'flow-root', array_intersect_key($style, array_flip(self::INHERITED_INLINE)) + ['display' => 'flow-root'], []);
        } elseif ($details && !$shallow && \in_array($display, ['block', 'flow-root', 'list-item', 'inline-block', 'flex', 'inline-flex', 'grid', 'inline-grid'], true)) {
            $children = $this->openDetailsContent($children, $summary, $style);
        }
        $text = $node instanceof \Dom\Text ? $this->collapsedText($node, $style) : null;
        $sourceText = $text;
        if ($node instanceof \Dom\Text && null !== $text) {
            $text = TextTransform::apply($text, TextTransform::keywords($style['text-transform'] ?? 'none') ?? []);
        }
        // Letter spacing goes after the last letter of a run too when the line goes on with the text of another element
        if ($node instanceof \Dom\Text && null !== $text && '' !== $text && !preg_match('/^(?:normal|[+-]?0*\.?0*[a-z%]*)$/i', trim($style['letter-spacing'] ?? 'normal')) && null !== $next = self::followingGrapheme($node, $this->styles)) {
            // The text that follows lies in the same kept block, whose print holds it
            $style['-renderer-letter-gap-next'] = $next;
        }
        if ($node instanceof \Dom\Element && 'br' === $node->localName) {
            $display = 'line-break';
            // Unlike a preserved newline, it has a box of its own
            if (Namespaces::HTML === $node->namespaceURI) {
                $style['-renderer-forced-break'] = '1';
                // Like Chrome, it sits on the baseline of its parent, whatever its own vertical-align
                unset($style['vertical-align']);
                // The parents without a box of their own, as those of display: contents, which its line does not hold
                for ($parent = $node->parentElement, $boxless = 0; null !== $parent && 'contents' === (array_replace($this->styles[$parent] ?? [], $this->usedStyle($parent))['display'] ?? null); $parent = $parent->parentElement) {
                    ++$boxless;
                }
                if ($boxless > 0) {
                    $style['-renderer-boxless-parents'] = (string) $boxless;
                }
            }
        }
        if ($node instanceof \Dom\Element && 'none' !== $display) {
            if (('img' === $node->localName || $imageInput) && !$projectedContent) {
                // Without alternative text, a broken image is an empty box, unless it shows the broken image icon (below): like
                // Chrome, an atomic one, whose bottom margin edge sits on the baseline. That of an image button is its alt, its
                // value or the label of a submit button.
                $text = null === $image && '' !== ($alternative = ($imageInput ? ControlValue::displayLabel($node) : $node->getAttribute('alt')) ?? '') ? $alternative : null;
                if (null === $image && null === $text && 'inline' === $display) {
                    $style['display'] = $display = 'inline-block';
                    // Its borders are resolved as broken-image-border-*-width lengths, as with alternative text
                    $style['-renderer-broken-image'] = '1';
                }
            }
            $emptyEmbed = null === $image && !$projectedContent && 'embed' === $node->localName && Namespaces::HTML === $node->namespaceURI;
            if ($emptyEmbed && 'inline' === $display) {
                // Like Chrome, an <embed> of an image that does not load is an empty box of its width and height
                $style['display'] = $display = 'inline-block';
            }
            if (null !== $image || ('img' === $node->localName || $imageInput) && !$projectedContent || $emptyEmbed) {
                $style = self::imageDimensions($node, $style, null !== $image && $image->height > 0 && $image->naturalRatio);
            }
            if (null !== $image && 'svg' !== $node->localName && (!$image->naturalRatio || !$image->naturalWidth && !$image->naturalHeight)) {
                $style = self::svgImageSize($style, $image);
            }
            if (null === $image && null === $text && 'img' === $node->localName && !$projectedContent && isset($style['--html-broken-image-icon']) && ('' !== trim($node->getAttribute('src') ?? '') || '' !== trim($node->getAttribute('srcset') ?? '')) && !self::sizedBrokenImage($style) && $this->showsBrokenImageIndicator($node, $style)) {
                // Like Chrome, when the user agent stylesheet says so (TuiHtml's keeps an empty box), an image that fails to
                // load, of an automatic width or height, shows the broken image icon without alternative text, and when
                // inline, is as large as what it shows: nothing with an empty alternative text
                if (isset($style['-renderer-broken-image']) && !self::blockified($style, $inherited)) {
                    $style['width'] = $style['height'] = $style['aspect-ratio'] = 'auto';
                }
                if (null === $node->getAttribute('alt')) {
                    $text = '';
                }
            }
            if (null !== $image && isset($style['--html-viewbox-ratio']) && 'svg' === $node->localName && null === $node->getAttribute('width') && null === $node->getAttribute('height') && 4 === \count($viewBox = Geometry::numbers($node->getAttribute('viewBox') ?? $node->getAttribute('viewbox') ?? '')) && $viewBox[2] > 0 && $viewBox[3] > 0) {
                // An inline SVG sized by its viewBox alone has an aspect ratio but no natural size, like in Chrome, when
                // the user agent stylesheet says so: TuiHtml's keeps the size of the viewBox. Older versions of PHP left the
                // name in lower case, see SvgNames
                $style['-renderer-ratio-only'] = '1';
            } elseif (null !== $image && isset($style['--html-viewbox-ratio']) && 'svg' === $node->localName && (null === $node->getAttribute('width') || null === $node->getAttribute('height')) && 4 !== \count(Geometry::numbers($node->getAttribute('viewBox') ?? $node->getAttribute('viewbox') ?? ''))) {
                // Without a viewBox, and of a width or a height of its own alone, it has no aspect ratio
                $style['-renderer-no-ratio'] = '1';
            }
        }
        if ($node instanceof \Dom\Element && ('img' === $node->localName || $imageInput) && 'none' !== $display && !$projectedContent && null === $image && null !== $text) {
            $children = $this->showsBrokenImageIndicator($node, $style)
                ? $this->brokenImageChildren($node, $display, $style, $children, $text, \count($generatedBefore), self::blockified($style, $inherited))
                : $this->sizedBrokenImageChildren($display, $style, $children, $text, \count($generatedBefore));
            $text = null;
        }
        if ($node instanceof \Dom\Element && $this->selectControls($node)?->hasGroupRows($node, $display, $this)) {
            if (--$this->remainingInlineFragments < 0) {
                throw new LengthException('Select group headers exceed the box count limit.');
            }
            $children = $this->controls()->groupRows($node, $children, $style, $depth, $this);
        }
        if ($node instanceof \Dom\Element && 'select' === $node->localName) {
            $children = $this->controls()->groupedRows($node, $children, $style, $depth, $this);
        }
        if ($node instanceof \Dom\Element && \in_array($node->localName, ['input', 'textarea', 'button', 'select'], true) && !$projectedContent && !$imageInput) {
            [$display, $text, $style, $children] = $this->controls()->content($node, $display, $style, $state, $children, $depth, $this);
        }
        if ($node instanceof \Dom\Element && (\in_array($node->localName, ['progress', 'meter'], true) || 'input' === $node->localName && 'range' === strtolower($node->getAttribute('type') ?? 'text'))) {
            $text = null;
            [$style, $children] = $this->controls()->numeric($node, $style, $state, $this);
        }

        if ($node instanceof \Dom\Element && $entered) {
            $children = $this->withGeneratedContent($node, $style, $children, $generatedBefore, null !== $image, $details && null === $summary, $shallow, $projectedContent);
        }

        if ('ruby' === $display) {
            $children = $this->ruby($children, $style);
        }
        if (\in_array($display, ['block', 'flow-root', 'list-item', 'inline-block', 'table-cell', 'table-caption'], true)) {
            $children = self::anonymousTables($children, $style);
        }
        if (\in_array($display, ['flex', 'inline-flex', 'grid', 'inline-grid'], true)) {
            $children = self::anonymousTextItems($children, $style);
        }

        if ($node instanceof \Dom\Element && \in_array($display, ['block', 'flow-root', 'inline-block', 'list-item', 'table-cell', 'table-caption'], true)) {
            $children = $this->blockContainerChildren($node, $display, $style, $children);
        }

        $selection = $state['selection'] ?? null;
        if ($selection instanceof TextSelection && $node instanceof \Dom\Element && $selectionStyle = $this->generated->pseudoStyle($node, 'selection', $this)) {
            $selection = new TextSelection($selection->anchor, $selection->focus, $selection->caretVisible, $selectionStyle['color'] ?? $selection->foreground, $selectionStyle['background-color'] ?? $selectionStyle['background'] ?? $selection->background);
        }

        if ($node instanceof \Dom\Element && \in_array($node->localName, ['input', 'textarea', 'button', 'select'], true) && null !== $text) {
            $children = $this->controls()->valueBoxes($node, $style, $state, $text, $selection, $children, \count($generatedBefore), $this);
            $text = null;
            $selection = null;
        }

        if (!$projectedContent && $node instanceof \Dom\Element && \in_array($node->localName, ['select', 'input'], true) && ($state['picker-open'] ?? false) && isset($state['picker-layer']) && \is_int($state['picker-layer']) && null !== $picker = $this->controls()->picker($node, $style, $state, $depth, $this)) {
            $children[] = $picker;
        }

        if (\in_array($display, ['block', 'flow-root', 'list-item', 'inline-block', 'table-cell', 'table-caption'], true)) {
            $children = $this->splitBlocks($children);
        }

        $topLayer = $node instanceof \Dom\Element && isset($state['top-layer']) && \is_int($state['top-layer']) ? $state['top-layer'] : null;
        if (null !== $topLayer && null !== $backdrop = $this->generated->backdrop($node, $topLayer, $this)) {
            array_unshift($children, $backdrop);
        }

        if (null !== $text && (\in_array($style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true) && false !== strpbrk($text, "\t\r\n") || 'pre-line' === ($style['white-space'] ?? '') && $node instanceof \Dom\Text && false !== strpbrk($text, "\r\n"))) {
            $style['-renderer-preserved-breaks'] = '1';
        }
        $box = $this->finish($node, $display, $style, $children, $text, $image, $selection, $state, $topLayer);
        $controls = $node instanceof \Dom\Element ? $this->scrollControls($node, $display, $style, $inherited) : [[], []];
        if ($node instanceof \Dom\Text && null !== $sourceText) {
            $this->sourceTexts[$box] = $sourceText;
            if (null !== $this->textSourceOrder) {
                $this->textSourceOrder[$node] = $this->textSourceSequence++;
            }
        }

        if ($shallow) {
            $scope = ['style' => $style, 'entered' => $entered, 'replaced' => null !== $image, 'descend' => $node instanceof \Dom\Element && 'none' !== $display && null === $image && ($projectedContent || !\in_array($node->localName, ['input', 'textarea', 'select', 'progress', 'meter'], true))];
            // The content of a flattened box follows it, and its controls follow its content
            if ($scope['descend']) {
                [$controls[1], $scope['controls']] = [[], $controls[1]];
            }
        }
        $this->selectControls($node)?->rememberOptionBody($node, $display, $box);

        return ScrollControls::compose($box, ...$controls);
    }

    /** The computed style of a node with its used values, normal line height, decorations and interaction state hints. */
    private function nodeStyle(\Dom\Node $node, array $inherited, array $state): array
    {
        $style = $node instanceof \Dom\Element ? ($this->styles[$node] ?? []) : array_intersect_key($inherited, array_flip(self::INHERITED_INLINE));
        $this->selectControls($node)?->noteGroup($node);
        $used = $this->usedStyle($node);
        $style = self::inputStyle(array_replace($style, $used));
        if ($node instanceof \Dom\Element && !\array_key_exists('line-height', $used)) {
            $style = $this->lineHeightStyle($style, $node);
        }
        $style = self::withoutStateHints(self::decorationStyle($style, $inherited));
        if (!$state) {
            return $style;
        }
        foreach (self::STATE_HINTS as $key => $hint) {
            if (isset($state[$key])) {
                $style[$hint] = \is_bool($state[$key]) ? ($state[$key] ? '1' : '0') : (string) $state[$key];
            }
        }

        return $style;
    }

    /**
     * Splits the inline boxes holding blocks or floats around them.
     *
     * @param list<Box> $children
     *
     * @return list<Box>
     */
    private function splitBlocks(array $children): array
    {
        $flow = [];
        foreach ($children as $child) {
            array_push($flow, ...(InlineFormatting::splitBlocks($child, $this->remainingInlineFragments) ?? [$child]));
        }

        return $flow;
    }

    private function beginBuild(): void
    {
        $this->remainingInlineFragments = 100000;
        $this->remainingPositionAlternatives = 100000;
        $this->namedAnchors = null;
        $this->anchorContexts = null;
        $this->nearestAnchors = [];
        $this->nearestAnchorEntries = 0;
        $this->controls?->reset();
        $this->generated->reset();
        if (null !== $this->anonymousGroups) {
            $this->projectedNodes = new \SplObjectStorage();
            $this->projectedItems = 0;
        }
    }

    /** An element whose contents are skipped keeps only its own box and a control's picker icon. */
    private function buildSkipped(\Dom\Element $node, string $display, array $style, array $state, bool $projectedContent, ?ReplacedContentInterface $replacement): Box
    {
        if (!$projectedContent && null === $replacement && ('img' === $node->localName || 'input' === $node->localName && 'image' === strtolower($node->getAttribute('type') ?? ''))) {
            $style = self::imageDimensions($node, $style);
        }
        $style = $this->controls()->skippedStyle($node, $style, $state, $projectedContent, null !== $replacement, $this);
        $this->generated->enter($node, $style);
        $children = [];
        if (!$projectedContent && null === $replacement && null !== $icon = $this->selectControls($node)?->pickerIcon($node, $style, $this)) {
            $children[] = $icon;
        }
        $this->generated->leave();
        $topLayer = isset($state['top-layer']) && \is_int($state['top-layer']) ? $state['top-layer'] : null;

        return $this->finish($node, $display, $style, $children, null, null, null, $state, $topLayer);
    }

    private function buildReplaced(\Dom\Element $node, string $display, array $style, array $state, ReplacedContentInterface $replacement): Box
    {
        $style = $this->controls()->replacedStyle($node, $style, $state);
        $this->generated->enter($node, $style);
        $this->generated->scrollMarker($node, $style, $this);
        $this->generated->leave();
        $topLayer = isset($state['top-layer']) && \is_int($state['top-layer']) ? $state['top-layer'] : null;

        return $this->finish($node, $display, $style, [], null, null, null, $state, $topLayer, $replacement);
    }

    /**
     * Like Chrome, an SVG document lacking a width or a height and a viewBox has no natural ratio, and one without a
     * width and a height none of its own: an aspect ratio its style gives, a presentational one of its dimension
     * attributes included, makes one without either as wide as its containing block. The layout gives one of a height
     * alone the width of that height.
     *
     * @param array<string, string> $style
     *
     * @return array<string, string>
     */
    private static function svgImageSize(array $style, ImageResource $image): array
    {
        $ratio = null;
        if ($image->naturalRatio) {
            $ratio = $image->width / $image->height;
        } else {
            $style['-renderer-no-ratio'] = '1';
            $ratio = self::declaredRatio($style);
        }
        if (null !== $ratio && !$image->naturalWidth && !$image->naturalHeight) {
            $style['-renderer-ratio-only'] = '1';
        }

        return $style;
    }

    /** The image an element draws in place of its contents: an <img> or image input source, a poster or image object, or an inline SVG. */
    private function image(\Dom\Element $node, array $style, bool $imageInput): ?ImageResource
    {
        if ('img' === $node->localName || $imageInput) {
            $selected = $imageInput || null === $this->matchesMedia ? null : ResponsiveImage::select($node, $this->resolution, $this->matchesMedia, $this->viewportWidth);
            $image = $this->resources->image(UrlResolver::resolve($selected[0] ?? $node->getAttribute('src') ?? '', UrlResolver::baseOf($this->sourceOwners[$node] ?? $node)), 'none' !== strtolower(trim($style['image-orientation'] ?? 'from-image')));
            if (null !== $image && null !== $selected && 1.0 !== $selected[1]) {
                // A candidate twice as dense is drawn half as large
                $image = $image->atDensity($selected[1]);
            }

            return $image;
        } elseif (Namespaces::HTML === $node->namespaceURI && \in_array($node->localName, ['video', 'object', 'embed'], true)) {
            $type = strtolower(trim(explode(';', $node->getAttribute('type') ?? '')[0]));
            $source = match ($node->localName) {
                'video' => $node->getAttribute('poster'),
                'object' => '' === $type || str_starts_with($type, 'image/') ? $node->getAttribute('data') : null,
                default => '' === $type || str_starts_with($type, 'image/') ? $node->getAttribute('src') : null,
            };
            if (null !== $source && '' !== trim($source)) {
                return $this->resources->image(UrlResolver::resolve($source, UrlResolver::baseOf($this->sourceOwners[$node] ?? $node)), 'none' !== strtolower(trim($style['image-orientation'] ?? 'from-image')));
            }
        } elseif ('svg' === $node->localName) {
            return $this->resources->svg($node, fn (\Dom\Element $element): array => $this->styles[$element] ?? []);
        }

        return null;
    }

    /**
     * Builds the boxes of the children, flattening display: contents, and notes on the style when one of them preserves line breaks.
     *
     * @return list<Box>
     */
    /**
     * Like Chrome, the content of an open <details> after its summary is a block of its own, whose margins collapse with
     * those of its first and last children, and which the floats before those go with, and one item of a flex or grid
     * <details>.
     *
     * @param list<Box>             $children
     * @param array<string, string> $style
     *
     * @return list<Box>
     */
    private function openDetailsContent(array $children, ?\Dom\Element $summary, array $style): array
    {
        $summaries = array_values(array_filter($children, static fn (Box $child): bool => null !== $summary && $child->node === $summary));
        $content = array_values(array_filter($children, static fn (Box $child): bool => null === $summary || $child->node !== $summary));
        if (!$content) {
            return $children;
        }
        // The block holds its content as any block does: a part of a table in an anonymous table, a block in an inline box
        // splitting it
        $content = $this->splitBlocks(self::anonymousTables($content, $style));

        return [...$summaries, new Box(null, 'block', array_intersect_key($style, array_flip(self::INHERITED_INLINE)) + ['display' => 'block'], $content)];
    }

    /**
     * @param string|null $summaryParent The display the summary is built in, when it is not that of the style the other children are
     */
    private function buildChildren(\Dom\Node $node, array &$style, int $depth, bool $closedDetails, ?\Dom\Element $summary, ?string $summaryParent = null): array
    {
        $children = [];
        foreach ($depth >= self::MAX_OWNER_DEPTH - 1 ? $this->overflowChildren($node, null === $summaryParent ? $style : ['display' => $summaryParent] + $style, $depth, $closedDetails, $summary) : ($closedDetails || null === $this->anonymousGroups ? $node->childNodes : $this->projectedChildren($node, $style, $depth)) as $child) {
            if ($child instanceof Box) {
                if (\in_array($child->display, ['inline', 'ruby', 'contents'], true) && isset($child->style['-renderer-preserved-breaks'])) {
                    $style['-renderer-preserved-breaks'] = '1';
                }
                if ('contents' === $child->display) {
                    array_push($children, ...$child->children);
                } elseif ('none' !== $child->display) {
                    $children[] = $child;
                }
                continue;
            }
            if ($closedDetails && $child !== $summary) {
                continue;
            }
            if ($child instanceof \Dom\Element || $child instanceof \Dom\Text) {
                $box = $this->buildChild($child, null !== $summaryParent && $child === $summary ? ['display' => $summaryParent] + $style : $style, $depth + 1);
                if (\in_array($box->display, ['inline', 'ruby', 'contents'], true) && isset($box->style['-renderer-preserved-breaks'])) {
                    $style['-renderer-preserved-breaks'] = '1';
                }
                if ($child instanceof \Dom\Text && '' === $box->text) {
                    continue;
                }
                if ('contents' === $box->display) {
                    array_push($children, ...$box->children);
                } elseif ('none' !== $box->display) {
                    $children[] = $box;
                }
            }
        }

        return $children;
    }

    /** Collapses the white space of a text node outside preformatted text, trimming it next to block boundaries. */
    private function collapsedText(\Dom\Text $node, array $style): ?string
    {
        $text = $node->textContent;
        if (\in_array($style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true)) {
            return $text;
        }
        $text = 'pre-line' === ($style['white-space'] ?? 'normal') ? (preg_replace('/[\t\f ]+/', ' ', str_replace(["\r\n", "\r"], "\n", $text)) ?? $text) : (preg_replace('/[\t\r\n\f ]+/', ' ', $text) ?? $text);
        // Only an end with white space looks for a neighbor, which trimming it waits on: most texts have none, and the walk
        // reads the styles of the elements around them
        [$start, $end] = [1 === strspn($text, " \t\n\r\0\x0B", 0, 1), 1 === strspn($text, " \t\n\r\0\x0B", -1)];
        if (!$start && !$end) {
            return $text;
        }
        [$buttons, $generated] = $this->resolver->inlineContentFeatures();
        if ($start && !$this->inlineNeighbor($node, false, $buttons, $generated)) {
            $text = ltrim($text);
        }
        if ($end && !$this->inlineNeighbor($node, true, $buttons, $generated)) {
            $text = rtrim($text);
        }

        return $text;
    }

    /**
     * The ratio the aspect-ratio property of a box gives one without a natural ratio, if any.
     *
     * @param array<string, string> $style
     */
    private static function declaredRatio(array $style): ?float
    {
        return LayoutUnits::ratio(trim((string) preg_replace('/(?:^|\s)auto(?:$|\s)/', ' ', strtolower(trim($style['aspect-ratio'] ?? 'auto')))));
    }

    /**
     * Whether a broken image has a size of its own, like Chrome: a width and a height, or one of them and an aspect ratio.
     *
     * @param array<string, string> $style
     */
    private static function sizedBrokenImage(array $style): bool
    {
        $width = 'auto' !== strtolower(trim($style['width'] ?? 'auto'));
        $height = 'auto' !== strtolower(trim($style['height'] ?? 'auto'));

        return $width && $height || ($width || $height) && null !== self::declaredRatio($style);
    }

    /**
     * Whether a box is blockified: floated, absolutely positioned, or a flex or grid item.
     *
     * @param array<string, string> $style
     * @param array<string, string> $inherited
     */
    private static function blockified(array $style, array $inherited): bool
    {
        return Box::isAbsolutelyPositioned($style) || 'none' !== ($style['float'] ?? 'none') || \in_array($inherited['display'] ?? 'block', ['flex', 'inline-flex', 'grid', 'inline-grid', '-webkit-box', '-webkit-inline-box'], true);
    }

    /**
     * Whether a broken image with alternative text shows the broken image indicator: like Chrome, in standards mode, or
     * when its width and height are automatic.
     */
    private function showsBrokenImageIndicator(\Dom\Element $node, array $style): bool
    {
        return ($document = $this->semanticDocument ?? $node->ownerDocument) instanceof \Dom\HTMLDocument
            && (DocumentMode::isDefinitelyStandards($document) || 'auto' === strtolower(trim($style['width'] ?? 'auto')) && 'auto' === strtolower(trim($style['height'] ?? 'auto')));
    }

    /**
     * Like Chrome, a broken image of a given size is a box of that size, square when only one side is given, whose
     * alternative text is clipped to its content box.
     *
     * @return list<Box>
     */
    private function sizedBrokenImageChildren(string &$display, array &$style, array $children, string $text, int $at): array
    {
        if ('inline' === $display) {
            $style['display'] = $display = 'inline-block';
        }
        // Its borders are resolved as broken-image-border-*-width lengths
        $style['-renderer-broken-image'] = '1';
        // Its ratio is that of the indicator it does not show
        $width = strtolower(trim($style['width'] ?? 'auto'));
        $height = strtolower(trim($style['height'] ?? 'auto'));
        if ('auto' === $width && !str_contains($height, '%')) {
            $style['width'] = $height;
        } elseif ('auto' === $height && !str_contains($width, '%')) {
            $style['height'] = $width;
        }
        $textStyle = array_intersect_key($style, array_flip(self::INHERITED_INLINE));
        $text = TextTransform::apply($text, TextTransform::keywords($style['text-transform'] ?? 'none') ?? []);
        array_splice($children, $at, 0, [new Box(null, 'block', $textStyle + ['display' => 'block', 'overflow-x' => 'hidden', 'overflow-y' => 'hidden', 'height' => '100%'], [new Box(null, 'inline', $textStyle, [], $text)])]);

        return $children;
    }

    /**
     * A broken image shows an indicator before its alternative text, as an inline block when it was inline. Like Chrome,
     * a block (blockified too: floated, absolutely positioned or a flex or grid item) keeps its size, and holds them in a
     * formatting context of its own that fills and clips it, so that the floated indicator does not reach past it.
     *
     * @return list<Box>
     */
    private function brokenImageChildren(\Dom\Element $node, string &$display, array &$style, array $children, string $text, int $at, bool $blockified): array
    {
        $contained = $blockified || !str_starts_with($display, 'inline');
        if ('inline' === $display && !$blockified) {
            $style['display'] = $display = 'inline-block';
            $style['width'] = $style['height'] = $style['aspect-ratio'] = 'auto';
        }
        $textStyle = array_intersect_key($style, array_flip(self::INHERITED_INLINE));
        $text = TextTransform::apply($text, TextTransform::keywords($style['text-transform'] ?? 'none') ?? []);
        if (\in_array($textStyle['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true) && false !== strpbrk($text, "\t\r\n")) {
            $textStyle['-renderer-preserved-breaks'] = '1';
        }
        // This generic indicator reserves the measured logical slot without copying a browser's artwork.
        static $indicator;
        $indicator ??= new ImageResource('<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 16 16"><rect x="1" y="1" width="14" height="14" fill="none" stroke="#808080"/><path d="M4 4L12 12M12 4L4 12" fill="none" stroke="#808080"/></svg>', 'image/svg+xml', 16.0, 16.0);
        $fallback = [new Box(null, 'block', ['float' => 'rtl' === ($style['direction'] ?? 'ltr') ? 'right' : 'left', 'width' => '16px', 'height' => '16px'], [], null, $indicator)];
        if ('' !== $text) {
            $fallback[] = new Box($node, 'inline', $textStyle, [], $text);
        }
        if ($contained) {
            // Like the alternative text, the box that clips it is not a box of the image (getBounds() leaves it out), nor
            // one of an image button, which fits its content
            $fallback = [new Box($node, 'flow-root', array_intersect_key($style, array_flip(self::INHERITED_INLINE)) + ['-renderer-image-fallback' => '1', 'display' => 'flow-root', 'overflow-x' => 'clip', 'overflow-y' => 'clip', 'height' => '100%'], $fallback)];
        }
        array_splice($children, $at, 0, $fallback);

        return $children;
    }

    /**
     * Adds the ::before and ::after boxes, a picker icon and the default summary of a <details> without one.
     *
     * @return list<Box>
     */
    private function withGeneratedContent(\Dom\Element $node, array &$style, array $children, array $generatedBefore, bool $replaced, bool $missingSummary, bool $shallow, bool $projectedContent): array
    {
        if ($missingSummary) {
            $summaryStyle = array_replace(array_intersect_key($style, array_flip(self::INHERITED_INLINE)), ['display' => 'list-item', 'list-style-position' => 'inside', 'list-style-type' => $node->hasAttribute('open') ? 'disclosure-open' : 'disclosure-closed']);
            $summaryChildren = [];
            if (null !== $marker = $this->generated->marker($node, $summaryStyle, ['unicode-bidi' => 'isolate'], $this)) {
                $summaryChildren[] = $marker;
            }
            $summaryChildren[] = new Box($node, 'inline', array_replace($summaryStyle, ['display' => 'inline']), [], 'Details', null, null, 'summary');
            array_unshift($children, new Box($node, 'list-item', $summaryStyle, $summaryChildren, null, null, null, 'summary'));
        }
        $children = [...$generatedBefore, ...$children];
        if (!$projectedContent && null !== $icon = $this->selectControls($node)?->pickerIcon($node, $style, $this)) {
            $children[] = $icon;
        }
        if (!$shallow && null !== $after = $this->afterContent($node, $style, $replaced)) {
            $children[] = $generatedBefore[] = $after;
        }
        // The line breaks that its inline pseudo-elements, the ::after now with the others, preserve, which the parent looks
        // for, as those of its children
        foreach ($generatedBefore as $generated) {
            if ('inline' === $generated->display && isset($generated->style['-renderer-preserved-breaks'])) {
                $style['-renderer-preserved-breaks'] = '1';
            }
        }

        return $children;
    }

    /**
     * Collects the text sources and applies highlights, ::first-letter and ::first-line to the children of a block container, marking the style of a first line root.
     *
     * @return list<Box>
     */
    private function blockContainerChildren(\Dom\Element $node, string $display, array &$style, array $children): array
    {
        if ($this->collectTextSources) {
            [$source, $texts] = SourceText::collect($children, $this->sourceTexts);
            $nodes = [];
            foreach ($texts as [$box, $raw, $offset]) {
                if ($box->node instanceof \Dom\Text) {
                    $nodes[] = [$box->node, $raw, $offset, $this->textSourceOrder[$box->node]];
                }
            }
            if ($nodes) {
                $this->textSources[] = [$node, $source, $nodes];
            }
        }

        if ($this->generated->hasHighlights()) {
            $children = $this->generated->highlight($node, $children, $this->sourceTexts, $this);
        }

        if ('inline-block' === $display) {
            return $children;
        }
        if ($firstLetter = $this->lineHeightStyle($this->read('declared', $node, 'first-letter'), $node, 'first-letter')) {
            $done = false;
            $children = $this->generated->firstLetter($children, self::inputStyle($firstLetter), $done);
            if (null !== InitialLetter::parameters($firstLetter['initial-letter'] ?? 'normal')) {
                $children = $this->splitBlocks($children);
            }
        }

        return $this->generated->firstLine($node, $children, $style, $this);
    }

    /**
     * Builds a child, reusing the boxes an earlier build kept for it while nothing they were built from changed.
     */
    private function buildChild(\Dom\Node $node, array $inherited, int $depth): Box
    {
        if (null === $this->reuse || !$node instanceof \Dom\Element || $depth > self::MAX_OWNER_DEPTH / 2 || $this->generated->hasHighlights() || $this->collectTextSources || null !== $this->anonymousGroups || null !== $this->usedStyles || !\in_array(($this->styles[$node] ?? [])['display'] ?? 'inline', ['block', 'flow-root'], true)) {
            return $this->buildNode($node, $inherited, $depth);
        }
        // Element states reach children as style hints of their parent, which children do not read
        $parent = self::withoutStateHints($inherited);
        $entry = $this->reuse->find($node);
        if (
            null !== $entry
            && $entry['depth'] === $depth
            && $entry['inherited'] === $parent
            && $this->remainingInlineFragments >= $entry['fragments']
            && $this->remainingPositionAlternatives >= $entry['alternatives']
            && (
                $this->reuse->unchanged($node)
                || $this->reuse->matches($node, $this->styles, $this->states, $entry['print'])
            )
            && array_all(
                $entry['reads'],
                fn (array $read): bool => $this->lookup($read[0], $read[1], $read[2]) === $read[3],
            )
        ) {
            $this->remainingInlineFragments -= $entry['fragments'];
            $this->remainingPositionAlternatives -= $entry['alternatives'];
            $this->merge(['reads' => $entry['reads'], 'impure' => false]);
            $this->reuse->keepInside($node, $entry['print']);
            $this->reuse->keep($node, $entry);

            return $entry['box'];
        }
        $fragments = $this->remainingInlineFragments;
        $alternatives = $this->remainingPositionAlternatives;
        $this->recordings[] = ['reads' => [], 'impure' => false];
        try {
            $box = $this->buildNode($node, $inherited, $depth);
        } finally {
            $recording = array_pop($this->recordings);
        }
        $this->merge($recording);
        if (!$recording['impure']) {
            if (null === $print = $this->reuse->fingerprint($node, $this->styles, $this->states)) {
                // The print of every ancestor holds this one, so none of them can be kept either
                $this->impure();
            } else {
                $this->reuse->keep($node, ['box' => $box, 'inherited' => $parent, 'depth' => $depth, 'print' => $print, 'reads' => $recording['reads'], 'fragments' => $fragments - $this->remainingInlineFragments, 'alternatives' => $alternatives - $this->remainingPositionAlternatives]);
            }
        }

        return $box;
    }

    /**
     * Adds what a subtree read to the recording of the subtree around it.
     */
    private function merge(array $recording): void
    {
        if (!$this->recordings || $this->recordings[$top = array_key_last($this->recordings)]['impure']) {
            return;
        }
        if ($recording['impure'] || \count($this->recordings[$top]['reads']) + \count($recording['reads']) > BoxReuse::MAX_ENTRY_VALUES) {
            $this->impure();

            return;
        }
        array_push($this->recordings[$top]['reads'], ...$recording['reads']);
    }

    private function lookup(string $kind, \Dom\Element $element, mixed $argument): mixed
    {
        return match ($kind) {
            'line-height' => ($record = $this->resolver->getCascadeRecord($element, $argument))['normal-line-height'] ?? $record['line-height-number'] ?? false,
            'pseudo' => isset($this->resolver->getCascadeRecord($element)['pseudos'][$argument]),
            // The directions of the scroll buttons that rules give the element, in one read
            'scroll-buttons' => self::scrollButtons($this->resolver->getCascadeRecord($element)['pseudos'] ?? []),
            'author' => 'author' === ($this->resolver->getCascadeRecord($element)['declarations'][$argument]['origin'] ?? null),
            'authored' => self::authored($this->resolver->getCascadeRecord($element)['declarations'], $argument),
            'color' => \array_key_exists('color', $this->resolver->getCascadeRecord($element)['pseudos'][$argument]['declarations'] ?? []),
            'style' => $this->resolver->getPseudoStyle($element, $argument),
            'declared' => $this->resolver->getPseudoDeclaredStyle($element, $argument),
            // The resolver is called once per element and build, also when a kept subtree is checked
            'replaced' => $this->replacements->offsetExists($element) ? $this->replacements[$element] : $this->replacements[$element] = ($this->replacedContentResolver)($element, $argument),
            default => throw new LogicException(\sprintf('Unknown recorded read "%s".', $kind)),
        };
    }

    /**
     * @param array<string, mixed> $pseudos The pseudo-elements of a cascade record
     *
     * @return list<'up'|'left'|'right'|'down'>
     */
    private static function scrollButtons(array $pseudos): array
    {
        $directions = [];
        foreach (['up', 'left', 'right', 'down'] as $direction) {
            if (isset($pseudos['scroll-button('.$direction.')'])) {
                $directions[] = $direction;
            }
        }

        return $directions;
    }

    /**
     * Like Chrome in quirks mode, the margins that the HTML style sheet gives paragraphs, headings and lists are quirky while
     * no author declaration sets them: the body and the table cells drop them at their edges. Layout reads them from an
     * internal key that author styles cannot set or read.
     *
     * @return string|null The quirky margins of the element, separated by spaces
     */
    private function quirkyMargins(\Dom\Element $element): ?string
    {
        if (Namespaces::HTML !== $element->namespaceURI || !$this->resolver->hasHtmlUserAgent() || !($document = $this->semanticDocument ?? $element->ownerDocument) instanceof \Dom\HTMLDocument || !DocumentMode::isQuirks($document)) {
            return null;
        }
        $sides = HtmlUserAgent::QUIRKY_MARGINS[$element->localName];
        $quirky = implode(' ', array_diff($sides, $this->read('authored', $element, $sides)));

        return '' === $quirky ? null : $quirky;
    }

    /**
     * The properties of a list whose winning declarations are the author's, other than one reverting to the user agent's,
     * also through all: revert.
     *
     * @param list<string> $properties
     *
     * @return list<string>
     */
    private static function authored(array $declarations, array $properties): array
    {
        $authored = [];
        foreach ($properties as $property) {
            if ('author' === ($declarations[$property]['origin'] ?? null) && !$declarations[$property]['reverted'] && !\in_array($declarations[$property]['value'], ['revert', 'revert-layer'], true)) {
                $authored[] = $property;
            }
        }

        return $authored;
    }

    /**
     * Like Chrome, which lays out a line break as a text, a run of texts and line breaks in a flex or grid container is one
     * anonymous item: the line breaks break its lines. The texts of the boxes of display contents in it, and those of its
     * pseudo-elements of display contents, the only ones on its lines, join the texts beside them.
     *
     * @param list<Box>             $children
     * @param array<string, string> $style
     *
     * @return list<Box>
     */
    private static function anonymousTextItems(array $children, array $style): array
    {
        // A pseudo-element of display contents keeps none of its own values but those it inherits, not its content (see
        // GeneratedContent::generated()); the others are items of their own
        $text = static fn (?Box $child): bool => null !== $child && ('line-break' === $child->display || $child->node instanceof \Dom\Text || \in_array($child->pseudoElement, ['before', 'after'], true) && 'inline' === $child->display && !isset($child->style['content']));
        $joined = false;
        foreach ($children as $index => $child) {
            if ($text($child) && ('line-break' === $child->display || $text($children[$index + 1] ?? null))) {
                $joined = true;
                break;
            }
        }
        if (!$joined) {
            return $children;
        }
        $itemStyle = array_intersect_key($style, array_flip(self::INHERITED_INLINE));
        $out = $run = [];
        foreach ([...$children, null] as $child) {
            if (null !== $child && $text($child)) {
                $run[] = $child;
                continue;
            }
            // A run of collapsible white space only is no item, like Chrome
            if (!array_any($run, static fn (Box $box): bool => null === $box->text || '' !== trim($box->text, " \t\n\r\f") || \in_array($box->style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true))) {
                $run = [];
            } elseif (\count($run) > 1 || array_any($run, static fn (Box $box): bool => 'line-break' === $box->display)) {
                $out[] = new Box(null, 'block', $itemStyle + ['display' => 'block'], $run);
            } else {
                array_push($out, ...$run);
            }
            $run = [];
            if (null !== $child) {
                $out[] = $child;
            }
        }

        return $out;
    }

    /**
     * Wraps the parts of a table out of one, like rows in a block, in an anonymous table, like CSS.
     *
     * @param list<Box> $children
     *
     * @return list<Box>
     */
    private static function anonymousTables(array $children, array $style): array
    {
        $parts = ['table-row', 'table-row-group', 'table-header-group', 'table-footer-group', 'table-cell', 'table-column', 'table-column-group', 'table-caption'];
        if (!array_any($children, static fn (Box $child): bool => \in_array($child->display, $parts, true))) {
            return $children;
        }
        $tableStyle = array_intersect_key($style, array_flip(['border-collapse', 'border-spacing', 'caption-side', 'empty-cells', 'direction', 'visibility']));
        $out = $group = $pending = [];
        foreach ($children as $child) {
            if (\in_array($child->display, $parts, true)) {
                $group[] = $child;
                $pending = [];
            } elseif ($group && null !== $child->text && !$child->children && '' === trim($child->text, " \t\n\r\f")) {
                // Dropped when between them
                $pending[] = $child;
            } else {
                if ($group) {
                    $out[] = new Box(null, 'table', $tableStyle, $group);
                    $group = [];
                }
                array_push($out, ...[...$pending, $child]);
                $pending = [];
            }
        }
        if ($group) {
            $out[] = new Box(null, 'table', $tableStyle, $group);
        }

        return [...$out, ...$pending];
    }
}
