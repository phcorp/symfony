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

use Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface;
use Symfony\Component\HtmlRenderer\Css\Anchor;
use Symfony\Component\HtmlRenderer\Css\ImageSource;
use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Exception\LogicException;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\Containment;
use Symfony\Component\HtmlRenderer\Layout\InlineFormatting;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Resource\UrlResolver;
use Symfony\Component\HtmlRenderer\Text\InitialLetter;
use Symfony\Component\HtmlRenderer\Text\SourceText;
use Symfony\Component\HtmlRenderer\Text\TextSelection;
use Symfony\Component\HtmlRenderer\Text\TextTransform;

/** @internal */
final class BoxBuilder implements BoxBuildHost
{
    /** Element states that boxes carry as style hints of their own element, by state key */
    public const STATE_HINTS = ['marquee-time' => '--html-marquee-time', 'value' => '--html-control-value', 'checked' => '--html-control-checked', 'scroll-x' => '--html-scroll-x', 'scroll-y' => '--html-scroll-y', 'scroll-snap-x' => '--html-scroll-snap-x', 'scroll-snap-y' => '--html-scroll-snap-y', 'scroll-from-x' => '--html-scroll-from-x', 'scroll-from-y' => '--html-scroll-from-y', 'scroll-progress' => '--html-scroll-progress'];

    public const INHERITED_INLINE = ['color-scheme', 'text-emphasis-style', 'text-emphasis-color', 'text-emphasis-position', 'text-shadow', 'color', 'font-family', 'font-size', 'font-weight', 'font-style', 'font-variant-caps', 'font-variant-numeric', 'font-variant-position', 'line-height', 'white-space', 'white-space-collapse', 'tab-size', 'letter-spacing', 'word-spacing', 'text-align', 'text-align-last', 'text-transform', 'text-justify', 'word-break', 'overflow-wrap', 'hyphens', 'hyphenate-character', 'hyphenate-limit-chars', 'text-decoration', 'text-decoration-line', 'text-decoration-style', 'text-decoration-color', 'text-decoration-thickness', '-webkit-text-fill-color', 'visibility', 'pointer-events', 'direction'];

    private GeneratedContent $generated;
    private ControlBoxes $controls;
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
    public function __construct(private readonly \SplObjectStorage $styles, private readonly StyleResolver $resolver, private readonly ResourceCollection $resources, private readonly \SplObjectStorage $states, private readonly ?\Closure $replacedContentResolver = null, private readonly ?\SplObjectStorage $anonymousGroups = null, private readonly ?\SplObjectStorage $usedStyles = null, private readonly ?\Dom\HTMLDocument $semanticDocument = null, private readonly bool $allowUnitlessLengths = false, private readonly float $resolution = 1.0, private readonly ?\SplObjectStorage $sourceOwners = null, private readonly ?\Closure $matchesMedia = null, private readonly float $viewportWidth = 0.0)
    {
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
        $this->generated = new GeneratedContent($styles, $resolver, $resources, $highlights, $targetTexts);
        $this->controls = new ControlBoxes($styles, $states, $resolver, $this->generated, $anonymousGroups);
        if ($this->collectTextSources) {
            $this->textSourceOrder = new \SplObjectStorage();
        }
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
            $this->controls->reset();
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

    public function normalLineHeightStyle(array $style, \Dom\Element $element, ?string $role = null): array
    {
        if ([] !== $style && $this->read('line-height', $element, $role)) {
            // Only trusted computed provenance restores the keyword; authored renderer hints are filtered out.
            $style['line-height'] = 'normal';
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

    private static function imageDimensions(\Dom\Element $node, array $style): array
    {
        foreach (['width', 'height'] as $dimension) {
            if (!isset($style[$dimension]) && is_numeric($node->getAttribute($dimension))) {
                $style[$dimension] = $node->getAttribute($dimension).'px';
            }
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
        foreach (RubySegments::pair($roles, $blank) as [$bases, $annotations]) {
            foreach ($bases as $index => $base) {
                $own = \count($bases) - 1 === $index ? \array_slice($annotations, $index) : (isset($annotations[$index]) ? [$annotations[$index]] : []);
                $baseBoxes = array_map(static fn (int $id) => $children[$id], $base);
                $annotationBoxes = [];
                foreach ($own as $id) {
                    if ($annotationBoxes) {
                        $annotationBoxes[] = new Box(null, 'inline', $children[$id]->style, [], ' ');
                    }
                    $annotationBoxes[] = $children[$id];
                }
                $pairStyle = array_intersect_key($style, array_flip(['color-scheme', 'text-shadow', 'color', 'font-family', 'font-size', 'font-weight', 'font-style', 'font-variant-caps', 'font-variant-numeric', 'font-variant-position', 'line-height', 'ruby-position', 'ruby-align', 'visibility', 'direction']));
                foreach (['ruby-position', 'ruby-align'] as $property) {
                    if ($own && isset($children[$own[0]]->style[$property])) {
                        $pairStyle[$property] = $children[$own[0]]->style[$property];
                    }
                }
                $parts = [new Box(null, 'ruby-base', $pairStyle, $baseBoxes)];
                if ($annotationBoxes) {
                    $annotationStyle = array_replace($pairStyle, array_intersect_key($annotationBoxes[0]->style, array_flip(['font-family', 'font-size', 'font-weight', 'font-style', 'font-variant-caps', 'font-variant-numeric', 'font-variant-position', 'line-height', 'color'])));
                    $parts[] = new Box(null, 'ruby-text', $annotationStyle, $annotationBoxes);
                }
                $result[] = new Box(null, 'ruby-pair', $pairStyle, $parts);
            }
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
        for ($ancestor = $target->parentElement; null !== $ancestor; $ancestor = $ancestor->parentElement) {
            if (isset($index['ids'][spl_object_id($ancestor)])) {
                return $ancestor;
            }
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
        $tree = $element->getAttribute(Selector::TREE_ATTRIBUTE);
        $scope = 0;
        for ($ancestor = $element; null !== $ancestor; $ancestor = $ancestor->parentElement) {
            $style = $this->styles[$ancestor] ?? [];
            if ('hidden' === ($style['content-visibility'] ?? 'visible') || 'none' === ($style['display'] ?? 'inline')) {
                return null;
            }
            if (0 !== $scope || $tree !== $ancestor->getAttribute(Selector::TREE_ATTRIBUTE)) {
                continue;
            }
            $names = preg_split('/[\s,]+/', trim($style['anchor-scope'] ?? ''), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
            if (\in_array('all', $names, true) || \in_array($name, $names, true)) {
                $scope = spl_object_id($ancestor);
            }
        }

        return ($tree ?? '').'|'.$scope;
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
        $this->projectedNodes ??= new \SplObjectStorage();
        foreach ($items as $item) {
            if (++$this->projectedItems > 100000) {
                throw new LengthException('Anonymous presentation exceeds the box count limit.');
            }
            if ($item instanceof \Dom\Node) {
                if ($item->parentNode !== $owner || isset($this->projectedNodes[$item])) {
                    throw new InvalidArgumentException('Anonymous presentation must reference each semantic child at most once in its native parent.');
                }
                $this->projectedNodes[$item] = true;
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
                    $grapheme = grapheme_substr($current->textContent, 0, 1);

                    return \is_string($grapheme) && '' !== $grapheme ? $grapheme : null;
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

    /** @param \SplObjectStorage<\Dom\Element, array<string, string>> $styles */
    private static function inlineNeighbor(\Dom\Node $node, \SplObjectStorage $styles, bool $after): bool
    {
        $sibling = $after ? $node->nextSibling : $node->previousSibling;
        while (null !== $sibling) {
            if ($sibling instanceof \Dom\Text && '' !== trim($sibling->textContent)) {
                return true;
            }
            if ($sibling instanceof \Dom\Element && 'none' !== (($styles[$sibling] ?? [])['display'] ?? 'inline')) {
                return \in_array(($styles[$sibling] ?? [])['display'] ?? 'inline', ['inline', 'inline-block', 'inline-flex', 'inline-grid', 'inline-table', 'ruby', 'contents'], true);
            }
            $sibling = $after ? $sibling->nextSibling : $sibling->previousSibling;
        }
        $parent = $node->parentElement;

        return null !== $parent && \in_array(($styles[$parent] ?? [])['display'] ?? 'block', ['inline', 'contents'], true) && self::inlineNeighbor($parent, $styles, $after);
    }

    private function beforeContent(\Dom\Element $node, array $style, bool $replaced = false): array
    {
        $this->generated->enter($style);
        $this->controls->checkmark($node, $style, $this);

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
            $box = $this->buildNode($child, $scope['style'] ?? $inherited, $depth + 1, true, $childScope);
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
        $display = $node instanceof \Dom\Text ? 'inline' : ($style['display'] ?? 'block');
        $replacement = null;
        if (null !== $this->replacedContentResolver && $node instanceof \Dom\Element && 'none' !== $display && !('input' === $node->localName && 'hidden' === strtolower($node->getAttribute('type') ?? ''))) {
            $replacement = $this->read('replaced', $node, $this->styles[$node] ?? $style);
        }
        if ($node instanceof \Dom\Element && 'inline' === $display) {
            $atomic = null !== $replacement || \in_array($node->localName, ['img', 'svg', 'input', 'textarea', 'button', 'select', 'progress', 'meter', 'canvas', 'video', 'iframe'], true);
            if ($atomic) {
                $style['-renderer-atomic-inline'] = '1';
            }
            if ('hidden' === strtolower(trim($style['content-visibility'] ?? 'visible')) && $atomic) {
                $style['display'] = $display = 'inline-block';
            }
        }
        if ($node instanceof \Dom\Element && Containment::skipsContents(['display' => $display] + $style) && !('input' === $node->localName && 'hidden' === strtolower($node->getAttribute('type') ?? ''))) {
            return $this->buildSkipped($node, $display, $style, $state, $projectedContent, $replacement);
        }
        if (null !== $replacement && $node instanceof \Dom\Element) {
            return $this->buildReplaced($node, $display, $style, $state, $replacement);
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
        $children = 'none' !== $display && !$shallow && null === $image ? $this->buildChildren($node, $style, $depth, $closedDetails, $summary) : [];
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
        }
        if ($node instanceof \Dom\Element && 'none' !== $display) {
            if (('img' === $node->localName || $imageInput) && !$projectedContent) {
                $text = null === $image ? ($node->getAttribute('alt') ?? '') : null;
            }
            if (null !== $image || ('img' === $node->localName || $imageInput) && !$projectedContent) {
                $style = self::imageDimensions($node, $style);
            }
        }
        if ($node instanceof \Dom\Element && 'img' === $node->localName && 'none' !== $display && !$projectedContent && null === $image && null !== $text && '' !== $text && ($document = $this->semanticDocument ?? $node->ownerDocument) instanceof \Dom\HTMLDocument && (DocumentMode::isDefinitelyStandards($document) || 'auto' === strtolower(trim($style['width'] ?? 'auto')) && 'auto' === strtolower(trim($style['height'] ?? 'auto')))) {
            $children = $this->brokenImageChildren($node, $display, $style, $children, $text, \count($generatedBefore));
            $text = null;
        }
        if ($node instanceof \Dom\Element && $this->controls->hasGroupRows($node, $display, $this)) {
            if (--$this->remainingInlineFragments < 0) {
                throw new LengthException('Select group headers exceed the box count limit.');
            }
            $children = $this->controls->groupRows($node, $children, $style, $depth, $this);
        }
        if ($node instanceof \Dom\Element && 'select' === $node->localName) {
            $children = $this->controls->groupedRows($node, $children, $style, $depth, $this);
        }
        if ($node instanceof \Dom\Element && \in_array($node->localName, ['input', 'textarea', 'button', 'select'], true) && !$projectedContent && !$imageInput) {
            [$display, $text, $style, $children] = $this->controls->content($node, $display, $style, $state, $children, $depth, $this);
        }
        if ($node instanceof \Dom\Element && (\in_array($node->localName, ['progress', 'meter'], true) || 'input' === $node->localName && 'range' === strtolower($node->getAttribute('type') ?? 'text'))) {
            $text = null;
            [$style, $children] = $this->controls->numeric($node, $style, $state, $this);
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

        if ($node instanceof \Dom\Element && \in_array($display, ['block', 'flow-root', 'inline-block', 'list-item', 'table-cell', 'table-caption'], true)) {
            $children = $this->blockContainerChildren($node, $display, $style, $children);
        }

        $selection = $state['selection'] ?? null;
        if ($selection instanceof TextSelection && $node instanceof \Dom\Element && $selectionStyle = $this->generated->pseudoStyle($node, 'selection', $this)) {
            $selection = new TextSelection($selection->anchor, $selection->focus, $selection->caretVisible, $selectionStyle['color'] ?? $selection->foreground, $selectionStyle['background-color'] ?? $selectionStyle['background'] ?? $selection->background);
        }

        if ($node instanceof \Dom\Element && \in_array($node->localName, ['input', 'textarea', 'button', 'select'], true) && null !== $text) {
            $children = $this->controls->valueBoxes($node, $style, $state, $text, $selection, $children, \count($generatedBefore), $this);
            $text = null;
            $selection = null;
        }

        if (!$projectedContent && $node instanceof \Dom\Element && \in_array($node->localName, ['select', 'input'], true) && ($state['picker-open'] ?? false) && isset($state['picker-layer']) && \is_int($state['picker-layer']) && null !== $picker = $this->controls->picker($node, $style, $state, $depth, $this)) {
            $children[] = $picker;
        }

        if (\in_array($display, ['block', 'flow-root', 'list-item', 'inline-block'], true)) {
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
        if ($node instanceof \Dom\Element && ScrollControls::hostsControls(['display' => $display] + $style)) {
            $box = $this->generated->scrollControls($node, $box, $style, $this);
        }
        if ($node instanceof \Dom\Text && null !== $sourceText) {
            $this->sourceTexts[$box] = $sourceText;
            if (null !== $this->textSourceOrder) {
                $this->textSourceOrder[$node] = $this->textSourceSequence++;
            }
        }

        if ($shallow) {
            $scope = ['style' => $style, 'entered' => $entered, 'replaced' => null !== $image, 'descend' => $node instanceof \Dom\Element && 'none' !== $display && null === $image && ($projectedContent || !\in_array($node->localName, ['input', 'textarea', 'select', 'progress', 'meter'], true))];
        }

        $this->controls->rememberOptionBody($node, $display, $box);

        return $box;
    }

    /** The computed style of a node with its used values, normal line height, decorations and interaction state hints. */
    private function nodeStyle(\Dom\Node $node, array $inherited, array $state): array
    {
        $style = $node instanceof \Dom\Element ? ($this->styles[$node] ?? []) : array_intersect_key($inherited, array_flip(self::INHERITED_INLINE));
        $this->controls->noteGroup($node);
        $used = $this->usedStyle($node);
        $style = self::inputStyle(array_replace($style, $used));
        if ($node instanceof \Dom\Element && !\array_key_exists('line-height', $used)) {
            $style = $this->normalLineHeightStyle($style, $node);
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
     * Splits the inline boxes holding blocks around them.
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
        $this->controls->reset();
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
        $style = $this->controls->skippedStyle($node, $style, $state, $projectedContent, null !== $replacement);
        $this->generated->enter($style);
        $children = [];
        if (!$projectedContent && null === $replacement && null !== $icon = $this->controls->pickerIcon($node, $style, $this)) {
            $children[] = $icon;
        }
        $this->generated->leave();
        $topLayer = isset($state['top-layer']) && \is_int($state['top-layer']) ? $state['top-layer'] : null;

        return $this->finish($node, $display, $style, $children, null, null, null, $state, $topLayer);
    }

    private function buildReplaced(\Dom\Element $node, string $display, array $style, array $state, ReplacedContentInterface $replacement): Box
    {
        $style = $this->controls->replacedStyle($node, $style, $state);
        $this->generated->enter($style);
        $this->generated->scrollMarker($node, $style, $this);
        $this->generated->leave();
        $topLayer = isset($state['top-layer']) && \is_int($state['top-layer']) ? $state['top-layer'] : null;

        return $this->finish($node, $display, $style, [], null, null, null, $state, $topLayer, $replacement);
    }

    /** The image an element draws in place of its contents: an <img> or image input source, a poster or image object, or an inline SVG. */
    private function image(\Dom\Element $node, array $style, bool $imageInput): ?ImageResource
    {
        if ('img' === $node->localName || $imageInput) {
            $selected = $imageInput || null === $this->matchesMedia ? null : ResponsiveImage::select($node, $this->resolution, $this->matchesMedia, $this->viewportWidth);
            $image = $this->resources->image(UrlResolver::resolve($selected[0] ?? $node->getAttribute('src') ?? '', UrlResolver::baseOf($this->sourceOwners[$node] ?? $node)), 'none' !== strtolower(trim($style['image-orientation'] ?? 'from-image')));
            if (null !== $image && null !== $selected && 1.0 !== $selected[1]) {
                // A candidate twice as dense is drawn half as large
                $image = new ImageResource($image->data, $image->mimeType, $image->width / $selected[1], $image->height / $selected[1]);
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
    private function buildChildren(\Dom\Node $node, array &$style, int $depth, bool $closedDetails, ?\Dom\Element $summary): array
    {
        $children = [];
        foreach ($depth >= self::MAX_OWNER_DEPTH - 1 ? $this->overflowChildren($node, $style, $depth, $closedDetails, $summary) : ($closedDetails || null === $this->anonymousGroups ? $node->childNodes : $this->projectedChildren($node, $style, $depth)) as $child) {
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
                $box = $this->buildChild($child, $style, $depth + 1);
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
        if (!self::inlineNeighbor($node, $this->styles, false)) {
            $text = ltrim($text);
        }
        if (!self::inlineNeighbor($node, $this->styles, true)) {
            $text = rtrim($text);
        }

        return $text;
    }

    /**
     * A broken image shows an indicator before its alternative text, as an inline block when it was inline.
     *
     * @return list<Box>
     */
    private function brokenImageChildren(\Dom\Element $node, string &$display, array &$style, array $children, string $text, int $at): array
    {
        if ('inline' === $display) {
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
        array_splice($children, $at, 0, [new Box(null, 'block', ['float' => 'rtl' === ($style['direction'] ?? 'ltr') ? 'right' : 'left', 'width' => '16px', 'height' => '16px'], [], null, $indicator), new Box($node, 'inline', $textStyle, [], $text)]);

        return $children;
    }

    /**
     * Adds the ::before and ::after boxes, a picker icon and the default summary of a <details> without one.
     *
     * @return list<Box>
     */
    private function withGeneratedContent(\Dom\Element $node, array $style, array $children, array $generatedBefore, bool $replaced, bool $missingSummary, bool $shallow, bool $projectedContent): array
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
        if (!$projectedContent && null !== $icon = $this->controls->pickerIcon($node, $style, $this)) {
            $children[] = $icon;
        }
        if (!$shallow && null !== $after = $this->afterContent($node, $style, $replaced)) {
            $children[] = $after;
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
        if ($firstLetter = $this->normalLineHeightStyle($this->read('declared', $node, 'first-letter'), $node, 'first-letter')) {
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
        if (null !== $entry && $entry['depth'] === $depth && $entry['inherited'] === $parent && $this->remainingInlineFragments >= $entry['fragments'] && $this->remainingPositionAlternatives >= $entry['alternatives'] && $this->reuse->matches($node, $this->styles, $this->states, $entry['print']) && array_all($entry['reads'], fn (array $read): bool => $this->lookup($read[0], $read[1], $read[2]) === $read[3])) {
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
            'line-height' => $this->resolver->getCascadeRecord($element, $argument)['normal-line-height'] ?? false,
            'pseudo' => isset($this->resolver->getCascadeRecord($element)['pseudos'][$argument]),
            'color' => \array_key_exists('color', $this->resolver->getCascadeRecord($element)['pseudos'][$argument]['declarations'] ?? []),
            'style' => $this->resolver->getPseudoStyle($element, $argument),
            'declared' => $this->resolver->getPseudoDeclaredStyle($element, $argument),
            // The resolver is called once per element and build, also when a kept subtree is checked
            'replaced' => $this->replacements->offsetExists($element) ? $this->replacements[$element] : $this->replacements[$element] = ($this->replacedContentResolver)($element, $argument),
            default => throw new LogicException(\sprintf('Unknown recorded read "%s".', $kind)),
        };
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
