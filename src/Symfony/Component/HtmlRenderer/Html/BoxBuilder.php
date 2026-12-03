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
use Symfony\Component\HtmlRenderer\Css\ContentResolver;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Exception\LogicException;
use Symfony\Component\HtmlRenderer\Form\ControlValue;
use Symfony\Component\HtmlRenderer\Form\SelectOptions;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\InlineFormatting;
use Symfony\Component\HtmlRenderer\Resource\ImageResource;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Text\TextSelection;

/** @internal */
final class BoxBuilder
{
    /** Element states that boxes carry as style hints of their own element, by state key */
    public const STATE_HINTS = ['marquee-time' => '--html-marquee-time', 'value' => '--html-control-value', 'checked' => '--html-control-checked', 'scroll-x' => '--html-scroll-x', 'scroll-y' => '--html-scroll-y', 'scroll-snap-x' => '--html-scroll-snap-x', 'scroll-snap-y' => '--html-scroll-snap-y', 'scroll-from-x' => '--html-scroll-from-x', 'scroll-from-y' => '--html-scroll-from-y', 'scroll-progress' => '--html-scroll-progress'];

    private ContentResolver $content;
    private int $firstLineSequence = 0;
    private \SplObjectStorage $sourceTexts;
    private array $highlights = [];
    private bool $collectTextSources = false;
    /** @var list<array{\Dom\Element, string, list<array{\Dom\Text, string, int, int}>}> */
    private array $textSources = [];
    private array $targetTexts = [];
    private ?\SplObjectStorage $textSourceOrder = null;
    private int $textSourceSequence = 0;
    private \SplObjectStorage $scrollMarkers;

    private const MAX_OWNER_DEPTH = 512;

    private const INHERITED_INLINE = ['color-scheme', 'text-emphasis-style', 'text-emphasis-color', 'text-emphasis-position', 'text-shadow', 'color', 'font-family', 'font-size', 'font-weight', 'font-style', 'font-variant-caps', 'font-variant-numeric', 'font-variant-position', 'line-height', 'white-space', 'white-space-collapse', 'tab-size', 'letter-spacing', 'word-spacing', 'text-align', 'text-align-last', 'text-transform', 'text-justify', 'word-break', 'overflow-wrap', 'hyphens', 'hyphenate-character', 'hyphenate-limit-chars', 'text-decoration', 'text-decoration-line', 'text-decoration-style', 'text-decoration-color', 'text-decoration-thickness', '-webkit-text-fill-color', 'visibility', 'pointer-events', 'direction'];

    private ?\SplObjectStorage $projectedNodes = null;
    private int $projectedItems = 0;
    private int $remainingInlineFragments = 100000;
    private int $remainingPositionAlternatives = 100000;
    private ?array $namedAnchors = null;
    /** @var \SplObjectStorage<\Dom\Element, array{body?: Box, checkmark?: Box, checked?: bool, selectionPrepared?: true, visited?: true, row?: true, rowsPrepared?: true, grouped?: true, rows?: list<Box>}>|null */
    private ?\SplObjectStorage $optionSources = null;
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
        $this->content = new ContentResolver($resolver->getCounterStyles(), $styles);
        $this->sourceTexts = new \SplObjectStorage();
        $this->scrollMarkers = new \SplObjectStorage();
        $this->replacements = new \SplObjectStorage();
        foreach ($states as $element) {
            if ($element === $element->ownerDocument->documentElement) {
                $this->highlights = ($states[$element] ?? [])['highlights'] ?? [];
                $this->collectTextSources = ($states[$element] ?? [])['collect-text-sources'] ?? false;
                foreach (($states[$element] ?? [])['target-texts'] ?? [] as [$pattern, $nodes]) {
                    $members = new \SplObjectStorage();
                    foreach ($nodes as $node) {
                        $members[$node] = true;
                    }
                    $this->targetTexts[] = [$pattern, $members];
                }
            }
        }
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
            $this->optionSources = null;
            $this->replacements = new \SplObjectStorage();
        }
    }

    private static function contentSizedControl(\Dom\Element $node, array $style): bool
    {
        return 'http://www.w3.org/1999/xhtml' === $node->namespaceURI && \in_array($node->localName, ['input', 'textarea'], true) && 'content' === strtolower(trim($style['field-sizing'] ?? 'fixed'));
    }

    private static function controlPreference(array $state): ?string
    {
        $value = $state['user-agent-styles']['control-size']['-renderer-control-preferred-width'] ?? null;

        return \is_string($value) ? $value : null;
    }

    private static function controlStyle(\Dom\Element $node, array $style, bool $skipped = false, ?string $preferredWidth = null): array
    {
        $type = 'textarea' === $node->localName ? 'text' : strtolower($node->getAttribute('type') ?? 'text');
        $content = self::contentSizedControl($node, $style);
        $defaults = ['border-width' => '1px', 'border-style' => 'solid', 'border-color' => 'currentColor', 'padding' => '2px', 'min-height' => 'input' === $node->localName && 'range' === $type && 'http://www.w3.org/1999/xhtml' === $node->namespaceURI && 'horizontal-tb' === ($style['writing-mode'] ?? 'horizontal-tb') ? '0' : '1lh'];
        if ('input' === $node->localName) {
            $defaults += ['white-space' => 'pre', 'overflow' => 'hidden'];
        }
        if ('input' === $node->localName && \in_array($type, ['checkbox', 'radio'], true)) {
            $defaults += ['width' => '1em', 'height' => '1em'];
        } elseif ('button' !== $node->localName && !\in_array($type, ['submit', 'reset', 'button'], true)) {
            if (!$content && 'select' !== $node->localName) {
                $characters = ControlValue::preferredCharacters($node);
                $defaults += ['width' => $preferredWidth ?? (null !== $characters ? $characters.'ch' : '20ch')];
            }
        }
        if ('textarea' === $node->localName) {
            $defaults += ['white-space' => 'pre-wrap'];
            if (!$content) {
                $rows = (int) ($node->getAttribute('rows') ?? '2');
                $defaults += ['height' => ($rows > 0 ? $rows : 2).'lh'];
            }
        } elseif ('select' === $node->localName && $node->hasAttribute('multiple')) {
            $defaults += ['white-space' => 'pre-wrap'];
        }
        if ('none' === ($style['appearance'] ?? 'auto') && \in_array($type, ['checkbox', 'radio'], true)) {
            unset($defaults['border-width'], $defaults['border-style'], $defaults['border-color'], $defaults['padding']);
        }
        if ($skipped) {
            if ('button' === $node->localName || 'input' === $node->localName && \in_array($type, ['submit', 'reset', 'button'], true)) {
                unset($defaults['min-height']);
            } elseif ('input' === $node->localName) {
                $defaults += ['height' => '1lh'];
            } elseif ('select' === $node->localName) {
                unset($defaults['width']);
                if (SelectOptions::isListBox($node)) {
                    $rows = max(1, min(1000, (int) ($node->getAttribute('size') ?? '4')));
                    $defaults += ['height' => $rows.'lh', 'overflow-y' => 'auto'];
                }
            }
            foreach (['width' => 'inline', 'height' => 'block'] as $dimension => $axis) {
                if (isset($defaults[$dimension]) && !isset($style['contain-intrinsic-size']) && !isset($style['contain-intrinsic-'.$dimension]) && !isset($style['contain-intrinsic-'.$axis.'-size'])) {
                    $defaults['contain-intrinsic-'.$dimension] = $defaults[$dimension];
                }
            }
        }

        $result = array_replace($defaults, $style);
        if (!$content && \in_array($node->localName, ['input', 'textarea'], true) && !\in_array($type, ['checkbox', 'radio', 'button', 'submit', 'reset', 'image', 'range'], true)) {
            foreach (['width', 'height'] as $dimension) {
                if (isset($defaults[$dimension]) && 'auto' === strtolower(trim($result[$dimension] ?? 'auto'))) {
                    $result[$dimension] = $defaults[$dimension];
                }
            }
        }

        return $result;
    }

    private static function numericControlStyle(array $style, bool $range): array
    {
        return array_replace(['width' => '10em', 'height' => $range && 'horizontal-tb' === ($style['writing-mode'] ?? 'horizontal-tb') ? 'auto' : '1em', 'position' => 'relative'], $style);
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
        $borderSource = \Symfony\Component\HtmlRenderer\Css\ImageSource::imageSet($borderSource, $this->resolution)[0] ?? $borderSource;
        if (null !== $borderUrl = \Symfony\Component\HtmlRenderer\Css\ImageSource::url($borderSource)) {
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

        $positionTries = $node instanceof \Dom\Element && \in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true) ? \Symfony\Component\HtmlRenderer\Css\Anchor::alternatives($style, $this->resolver->getPositionTries(), $this->remainingPositionAlternatives, $this->allowUnitlessLengths) : [];
        $this->remainingPositionAlternatives -= \count($positionTries);
        $references = [];
        if ($node instanceof \Dom\Element && \in_array($style['position'] ?? 'static', ['absolute', 'fixed'], true)) {
            $referenceStyles = [$style];
            foreach ($positionTries as [$alternative]) {
                $referenceStyles[] = $alternative;
            }
            foreach ($referenceStyles as $referenceStyle) {
                foreach (\Symfony\Component\HtmlRenderer\Css\Anchor::references($referenceStyle) as $name) {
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

    private function highlight(\Dom\Element $element, array $children): array
    {
        [$source, $texts] = \Symfony\Component\HtmlRenderer\Text\SourceText::collect($children, $this->sourceTexts);
        $rules = [];
        foreach ($this->highlights as $name => [$search, $matchCase]) {
            if ($style = \Symfony\Component\HtmlRenderer\Text\HighlightRanges::declarations(self::inputStyle($this->normalLineHeightStyle($this->resolver->getPseudoDeclaredStyle($element, 'highlight('.$name.')'), $element, 'highlight('.$name.')')))) {
                $rules[] = [\Symfony\Component\HtmlRenderer\Text\HighlightRanges::pattern($search, $matchCase), $style];
            }
        }
        foreach ($this->targetTexts as [$pattern, $nodes]) {
            if (!array_any($texts, static fn (array $text): bool => $text[0]->node instanceof \Dom\Text && isset($nodes[$text[0]->node]))) {
                continue;
            }
            $record = $this->resolver->getCascadeRecord($element, 'target-text');
            $style = \Symfony\Component\HtmlRenderer\Text\HighlightRanges::declarations(self::inputStyle(array_intersect_key($record['computed'], $record['specified'])));
            if ($style) {
                $rules[] = [$pattern, $style, 1];
            }
        }
        if (!$rules) {
            return $children;
        }
        $pieces = \Symfony\Component\HtmlRenderer\Text\HighlightRanges::pieces($source, $texts, $rules);
        $replace = function (array $boxes) use (&$replace, $pieces): array {
            $result = [];
            foreach ($boxes as $box) {
                if (isset($pieces[$box])) {
                    $offset = 0;
                    $raw = $this->sourceTexts[$box];
                    $keywords = \Symfony\Component\HtmlRenderer\Text\TextTransform::keywords($box->style['text-transform'] ?? 'none') ?? [];
                    foreach ($pieces[$box] as [$piece, $marks]) {
                        $start = $keywords ? \strlen(\Symfony\Component\HtmlRenderer\Text\TextTransform::apply(substr($raw, 0, $offset), $keywords)) : $offset;
                        $offset += \strlen($piece);
                        $end = $keywords ? \strlen(\Symfony\Component\HtmlRenderer\Text\TextTransform::apply(substr($raw, 0, $offset), $keywords)) : $offset;
                        $style = $box->style;
                        foreach ($marks as $mark) {
                            $style = array_replace($style, $mark);
                            foreach (['color', '-webkit-text-fill-color'] as $property) {
                                if (isset($mark[$property])) {
                                    $style['-renderer-highlight-'.$property] = '1';
                                }
                            }
                        }
                        if ($marks) {
                            $style['-renderer-highlight'] = '1';
                        }
                        $result[] = new Box($box->node, $box->display, $style, [], substr($box->text, $start, $end - $start), $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans);
                    }
                } else {
                    $result[] = new Box($box->node, $box->display, $box->style, $replace($box->children), $box->text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans);
                }
            }

            return $result;
        };

        return $replace($children);
    }

    private function firstLine(array $children, array $candidates, string $origin, array $firstLetter): array
    {
        $result = [];
        foreach ($children as $box) {
            if (null !== $box->topLayer || \in_array($box->style['position'] ?? 'static', ['absolute', 'fixed'], true) || 'marker' === $box->pseudoElement || !\in_array($box->display, ['inline', 'contents'], true)) {
                $result[] = $box;
                continue;
            }
            $own = $candidates;
            $specified = 'first-letter' === $box->pseudoElement ? $firstLetter : ($box->node instanceof \Dom\Element && null === $box->pseudoElement ? $this->resolver->getCascadeRecord($box->node)['specified'] : []);
            if ($box->node instanceof \Dom\Element && \in_array($box->pseudoElement, ['before', 'after'], true)) {
                $specified = $this->resolver->getPseudoDeclaredStyle($box->node, $box->pseudoElement);
            }
            foreach (['color', '-webkit-text-fill-color'] as $property) {
                if (isset($specified[$property]) || isset($box->style['-renderer-highlight-'.$property])) {
                    unset($own[$property]);
                }
            }
            $style = $box->style;
            if (null !== $box->text) {
                $style['-renderer-first-line-origin'] = $origin;
                foreach ($own as $property => $value) {
                    $style['-renderer-first-line-'.$property] = $value;
                }
            }
            $result[] = new Box($box->node, $box->display, $style, $this->firstLine($box->children, $own, $origin, $firstLetter), $box->text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans);
        }

        return $result;
    }

    private function firstLetter(array $children, array $style, bool &$done): array
    {
        $result = [];
        foreach ($children as $box) {
            if ($done || null !== $box->topLayer || \in_array($box->style['position'] ?? 'static', ['absolute', 'fixed'], true) || 'marker' === $box->pseudoElement) {
                $result[] = $box;
                continue;
            }
            if (($box->node instanceof \Dom\Text || \in_array($box->pseudoElement, ['before', 'after'], true)) && null !== $box->text && '' !== trim($box->text) && null !== $parts = \Symfony\Component\HtmlRenderer\Text\InitialLetter::split($box->text)) {
                [$before,$letter,$after] = $parts;
                if ('' !== $before) {
                    $result[] = new Box($box->node, 'inline', $box->style, [], $before, null, null, $box->pseudoElement);
                }
                $result[] = new Box($box->node, null !== \Symfony\Component\HtmlRenderer\Text\InitialLetter::parameters($style['initial-letter'] ?? 'normal') ? 'initial-letter' : 'inline', self::decorationStyle(array_replace($box->style, ['initial-letter' => 'normal'], $style), $box->style), [], $letter, null, null, 'first-letter');
                if ('' !== $after) {
                    $result[] = new Box($box->node, 'inline', $box->style, [], $after, null, null, $box->pseudoElement);
                }
                $done = true;
                continue;
            }
            if (\in_array($box->display, ['inline', 'contents'], true) && $box->children) {
                $nested = $this->firstLetter($box->children, $style, $done);
                $result[] = new Box($box->node, $box->display, $box->style, $nested, $box->text, $box->image, $box->selection, $box->pseudoElement, $box->topLayer, $box->borderImage, $box->anchor, $box->replacedContent, $box->anchorReferences, $box->positionTries, $box->tableSpans);
            } else {
                $result[] = $box;
                if (null !== $box->image || !\in_array($box->display, ['inline', 'contents'], true)) {
                    $done = true;
                }
            }
        }

        return $result;
    }

    private static function decorationStyle(array $style, array $inherited): array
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

    private static function inputStyle(array $style): array
    {
        return array_filter($style, static fn (string $property): bool => !str_starts_with($property, '-renderer-'), \ARRAY_FILTER_USE_KEY);
    }

    private function normalLineHeightStyle(array $style, \Dom\Element $element, ?string $role = null): array
    {
        if ([] !== $style && $this->read('line-height', $element, $role)) {
            // Only trusted computed provenance restores the keyword; authored renderer hints are filtered out.
            $style['line-height'] = 'normal';
        }

        return $style;
    }

    /**
     * @return array<string, string>
     */
    private function pseudoStyle(\Dom\Element $element, string $name): array
    {
        $style = self::inputStyle($this->read('style', $element, $name));
        $principal = $this->usedStyle($element);
        if (isset($principal['color']) && !$this->read('color', $element, $name)) {
            $style['color'] = $principal['color'];
        }

        $used = $this->usedStyle($element, $name);
        if (!\array_key_exists('line-height', $used)) {
            $style = $this->normalLineHeightStyle($style, $element, $name);
        }

        return array_replace($style, $used);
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
        $tree = $element->getAttribute(\Symfony\Component\HtmlRenderer\Css\Selector::TREE_ATTRIBUTE);
        $scope = 0;
        for ($ancestor = $element; null !== $ancestor; $ancestor = $ancestor->parentElement) {
            $style = $this->styles[$ancestor] ?? [];
            if ('hidden' === ($style['content-visibility'] ?? 'visible') || 'none' === ($style['display'] ?? 'inline')) {
                return null;
            }
            if (0 !== $scope || $tree !== $ancestor->getAttribute(\Symfony\Component\HtmlRenderer\Css\Selector::TREE_ATTRIBUTE)) {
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

    private function usedStyle(\Dom\Node $node, string $role = ''): array
    {
        $style = ($this->usedStyles[$node] ?? [])[$role] ?? [];
        foreach ($style as $property => $value) {
            if (!\is_string($property) || !\is_string($value)) {
                throw new InvalidArgumentException('Used presentation styles must contain string declarations.');
            }
        }

        return $style;
    }

    private function pseudo(\Dom\Element $element, string $name, array $inherited): ?Box
    {
        // Without a matching rule, ::before and ::after keep their initial content and generate no box
        if (('before' === $name || 'after' === $name) && 'q' !== $element->localName && !$this->read('pseudo', $element, $name)) {
            return null;
        }
        $passwordChrome = null;
        if ('http://www.w3.org/1999/xhtml' === $element->namespaceURI && 'input' === $element->localName && 'password' === strtolower($element->getAttribute('type') ?? '') && \in_array($name, ['before', 'after'], true)) {
            $passwordChrome = $this->resolver->getCascadeRecord($element, $name)['declarations']['content'] ?? null;
            if ('user-agent' !== ($passwordChrome['origin'] ?? null)) {
                return null;
            }
        }
        $style = self::decorationStyle($this->pseudoStyle($element, $name), $inherited);
        if (null !== $passwordChrome) {
            // Device chrome cannot substitute password-derived custom properties.
            $style['content'] = $passwordChrome['value'];
        }
        if ('checkmark' === $name && 'option' === $element->localName && 'http://www.w3.org/1999/xhtml' === $element->namespaceURI && !(($this->optionSources[$element] ?? [])['checked'] ?? false) && !\array_key_exists('visibility', $this->resolver->getCascadeRecord($element)['pseudos'][$name]['declarations'] ?? []) && !\array_key_exists('visibility', $this->usedStyle($element, $name))) {
            $style['visibility'] = 'hidden';
        }
        if ('q' === $element->localName && \in_array($name, ['before', 'after'], true) && !\array_key_exists('content', $style)) {
            $style = array_replace(array_intersect_key($inherited, array_flip(['color-scheme', 'text-shadow', 'color', 'font-family', 'font-size', 'font-weight', 'font-style', 'font-variant-caps', 'font-variant-numeric', 'font-variant-position', 'line-height', 'quotes'])), $style, ['content' => 'before' === $name ? 'open-quote' : 'close-quote']);
        }
        if ('none' === ($style['display'] ?? 'inline')) {
            return null;
        }

        // Generated content reads counters, quotes and languages of the rest of the document, and can change them
        if (!\in_array(strtolower(trim($style['content'] ?? 'none')), ['none', 'normal'], true)) {
            $this->impure();
        }

        return $this->generated($element, $name, $style, $this->content->parts($element, $style));
    }

    private function generated(\Dom\Element $element, string $name, array $style, ?array $parts): ?Box
    {
        if (null === $parts) {
            return null;
        }
        $formattingContext = \in_array($style['display'] ?? 'inline', ['table', 'inline-table', 'flex', 'inline-flex', 'grid', 'inline-grid'], true);
        $contentStyle = $formattingContext ? array_intersect_key($style, array_flip(self::INHERITED_INLINE)) : $style;
        $children = [];
        foreach ($parts as $part) {
            if (isset($part['url'])) {
                if (null !== $image = $this->resources->image($part['url'], 'none' !== strtolower(trim($style['image-orientation'] ?? 'from-image')))) {
                    $children[] = new Box($element, 'inline-block', $contentStyle, [], null, $image, null, $name);
                }
            } else {
                $children[] = new Box($element, 'inline', $contentStyle, [], \Symfony\Component\HtmlRenderer\Text\TextTransform::apply($part['text'], \Symfony\Component\HtmlRenderer\Text\TextTransform::keywords($style['text-transform'] ?? 'none') ?? []), null, null, $name);
            }
        }
        if ($formattingContext && 1 === \count($children) && ('' === $children[0]->text || InlineFormatting::collapsibleWhitespace($children[0]))) {
            $children = [];
        }
        if (1 === \count($children) && !$formattingContext) {
            $child = $children[0];

            return new Box($element, $style['display'] ?? 'inline', $style, [], $child->text, $child->image, null, $name);
        }

        return new Box($element, $style['display'] ?? 'inline', $style, $children, null, null, null, $name);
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
        $this->content->enter($style);
        if ('option' === $node->localName && 'http://www.w3.org/1999/xhtml' === $node->namespaceURI && \array_key_exists('content', $this->resolver->getCascadeRecord($node)['pseudos']['checkmark']['declarations'] ?? []) && $this->optionRow($node)) {
            $this->optionSources ??= new \SplObjectStorage();
            $record = $this->optionSources[$node] ?? [];
            $state = $this->states[$node] ?? [];
            if (isset($state['checked'])) {
                $record['checked'] = !empty($state['checked']);
            } elseif (null !== $select = $node->closest('select')) {
                $selection = $this->optionSources[$select] ?? [];
                if (!isset($selection['selectionPrepared'])) {
                    foreach (SelectOptions::selected($select) as $selected) {
                        $selectedRecord = $this->optionSources[$selected] ?? [];
                        $selectedRecord['checked'] ??= true;
                        $this->optionSources[$selected] = $selectedRecord;
                    }
                    $selection['selectionPrepared'] = true;
                    $this->optionSources[$select] = $selection;
                }
                $record = $this->optionSources[$node] ?? [];
                $record['checked'] ??= false;
            }
            $record['visited'] = true;
            $this->optionSources[$node] = $record;
            if (null !== $checkmark = $this->pseudo($node, 'checkmark', $style)) {
                $record['checkmark'] = $checkmark;
                $this->optionSources[$node] = $record;
            }
        }
        $before = [];
        if (str_contains($style['display'] ?? 'block', 'list-item')) {
            if (null !== $marker = $this->marker($node, $style, $this->pseudoStyle($node, 'marker'))) {
                $before[] = $marker;
            }
        }
        if (!$replaced && null !== $box = $this->pseudo($node, 'before', $style)) {
            $before[] = $box;
        }

        return $before;
    }

    private function afterContent(\Dom\Element $node, array $style, bool $replaced = false): ?Box
    {
        $after = $replaced ? null : $this->pseudo($node, 'after', $style);
        if (null !== $marker = $this->pseudo($node, 'scroll-marker', $style)) {
            $this->impure();
            $this->scrollMarkers[$node] = $marker;
        }
        $this->content->leave();

        return $after;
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
            $this->remainingInlineFragments = 100000;
            $this->remainingPositionAlternatives = 100000;
            $this->namedAnchors = null;
            $this->optionSources = null;
            $this->scrollMarkers = new \SplObjectStorage();
        }
        if (0 === $depth && null !== $this->anonymousGroups) {
            $this->projectedNodes = new \SplObjectStorage();
            $this->projectedItems = 0;
        }
        $projectedContent = $node instanceof \Dom\Element && null !== $this->anonymousGroups && isset($this->anonymousGroups[$node]);
        $style = $node instanceof \Dom\Element ? ($this->styles[$node] ?? []) : array_intersect_key($inherited, array_flip(self::INHERITED_INLINE));
        if ($node instanceof \Dom\Element && 'optgroup' === $node->localName && 'http://www.w3.org/1999/xhtml' === $node->namespaceURI && 'select' === $node->parentElement?->localName && 'http://www.w3.org/1999/xhtml' === $node->parentElement->namespaceURI) {
            $this->optionSources ??= new \SplObjectStorage();
            $record = $this->optionSources[$node->parentElement] ?? [];
            $record['grouped'] = true;
            $this->optionSources[$node->parentElement] = $record;
        }
        $used = $this->usedStyle($node);
        $style = self::inputStyle(array_replace($style, $used));
        if ($node instanceof \Dom\Element && !\array_key_exists('line-height', $used)) {
            $style = $this->normalLineHeightStyle($style, $node);
        }
        $style = self::decorationStyle($style, $inherited);
        foreach (self::STATE_HINTS as $hint) {
            unset($style[$hint]);
        }
        $state = [];
        if ($node instanceof \Dom\Element) {
            $state = $this->states[$node] ?? [];
            foreach (self::STATE_HINTS as $key => $hint) {
                if (isset($state[$key])) {
                    $style[$hint] = \is_bool($state[$key]) ? ($state[$key] ? '1' : '0') : (string) $state[$key];
                }
            }
        }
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
        if ($node instanceof \Dom\Element && \Symfony\Component\HtmlRenderer\Layout\Containment::skipsContents(['display' => $display] + $style) && !('input' === $node->localName && 'hidden' === strtolower($node->getAttribute('type') ?? ''))) {
            if (!$projectedContent && null === $replacement && ('img' === $node->localName || 'input' === $node->localName && 'image' === strtolower($node->getAttribute('type') ?? ''))) {
                $style = self::imageDimensions($node, $style);
            }
            if (!$projectedContent && null === $replacement && \in_array($node->localName, ['input', 'textarea', 'button', 'select'], true) && !('input' === $node->localName && 'image' === strtolower($node->getAttribute('type') ?? ''))) {
                $style = self::controlStyle($node, $style, true, self::controlPreference($state));
            }
            if (null === $replacement && (\in_array($node->localName, ['progress', 'meter'], true) || 'input' === $node->localName && 'range' === strtolower($node->getAttribute('type') ?? ''))) {
                $style = self::numericControlStyle($style, 'input' === $node->localName && 'http://www.w3.org/1999/xhtml' === $node->namespaceURI);
            }
            $this->content->enter($style);
            $children = [];
            if (!$projectedContent && null === $replacement && 'select' === $node->localName && !SelectOptions::isListBox($node) && null !== $icon = $this->pseudo($node, 'picker-icon', $style)) {
                $children[] = $icon;
            }
            $this->content->leave();
            $topLayer = isset($state['top-layer']) && \is_int($state['top-layer']) ? $state['top-layer'] : null;

            return $this->finish($node, $display, $style, $children, null, null, null, $state, $topLayer);
        }
        if (null !== $replacement && $node instanceof \Dom\Element) {
            if ('http://www.w3.org/1999/xhtml' === $node->namespaceURI && \in_array($node->localName, ['input', 'textarea', 'select'], true) && !\array_key_exists('width', $style) && !self::contentSizedControl($node, $style) && null !== $preferredWidth = self::controlPreference($state)) {
                $style['width'] = $preferredWidth;
            }
            $this->content->enter($style);
            if (null !== $marker = $this->pseudo($node, 'scroll-marker', $style)) {
                $this->impure();
                $this->scrollMarkers[$node] = $marker;
            }
            $this->content->leave();
            $topLayer = isset($state['top-layer']) && \is_int($state['top-layer']) ? $state['top-layer'] : null;

            return $this->finish($node, $display, $style, [], null, null, null, $state, $topLayer, $replacement);
        }
        $image = null;
        $imageInput = $node instanceof \Dom\Element && 'input' === $node->localName && 'image' === strtolower($node->getAttribute('type') ?? '');
        if ($node instanceof \Dom\Element && 'none' !== $display) {
            if (('img' === $node->localName || $imageInput) && !$projectedContent) {
                $selected = $imageInput || null === $this->matchesMedia ? null : ResponsiveImage::select($node, $this->resolution, $this->matchesMedia, $this->viewportWidth);
                $image = $this->resources->image(\Symfony\Component\HtmlRenderer\Resource\UrlResolver::resolve($selected[0] ?? $node->getAttribute('src') ?? '', \Symfony\Component\HtmlRenderer\Resource\UrlResolver::baseOf($this->sourceOwners[$node] ?? $node)), 'none' !== strtolower(trim($style['image-orientation'] ?? 'from-image')));
                if (null !== $image && null !== $selected && 1.0 !== $selected[1]) {
                    // A candidate twice as dense is drawn half as large
                    $image = new ImageResource($image->data, $image->mimeType, $image->width / $selected[1], $image->height / $selected[1]);
                }
            } elseif (!$projectedContent && 'http://www.w3.org/1999/xhtml' === $node->namespaceURI && \in_array($node->localName, ['video', 'object', 'embed'], true)) {
                $type = strtolower(trim(explode(';', $node->getAttribute('type') ?? '')[0]));
                $source = match ($node->localName) {
                    'video' => $node->getAttribute('poster'),
                    'object' => '' === $type || str_starts_with($type, 'image/') ? $node->getAttribute('data') : null,
                    default => '' === $type || str_starts_with($type, 'image/') ? $node->getAttribute('src') : null,
                };
                if (null !== $source && '' !== trim($source)) {
                    $image = $this->resources->image(\Symfony\Component\HtmlRenderer\Resource\UrlResolver::resolve($source, \Symfony\Component\HtmlRenderer\Resource\UrlResolver::baseOf($this->sourceOwners[$node] ?? $node)), 'none' !== strtolower(trim($style['image-orientation'] ?? 'from-image')));
                }
            } elseif ('svg' === $node->localName && !$projectedContent) {
                $image = $this->resources->svg($node, fn (\Dom\Element $element): array => $this->styles[$element] ?? []);
            }
        }
        $children = [];
        $generatedBefore = [];
        $entered = $node instanceof \Dom\Element && 'none' !== $display;
        if ($entered) {
            $generatedBefore = $this->beforeContent($node, $style, null !== $image);
        }
        $details = $node instanceof \Dom\Element && 'http://www.w3.org/1999/xhtml' === $node->namespaceURI && 'details' === $node->localName;
        $closedDetails = $details && !$node->hasAttribute('open');
        $summary = $details ? Details::summary($node) : null;
        if ('none' !== $display && !$shallow && null === $image) {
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
        }
        $text = $node instanceof \Dom\Text ? $node->textContent : null;
        if ($node instanceof \Dom\Text && !\in_array($style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true)) {
            $text = 'pre-line' === ($style['white-space'] ?? 'normal') ? (preg_replace('/[\t\f ]+/', ' ', str_replace(["\r\n", "\r"], "\n", $text)) ?? $text) : (preg_replace('/[\t\r\n\f ]+/', ' ', $text) ?? $text);
            if (!self::inlineNeighbor($node, $this->styles, false)) {
                $text = ltrim($text);
            }
            if (!self::inlineNeighbor($node, $this->styles, true)) {
                $text = rtrim($text);
            }
        }
        $sourceText = $text;
        if ($node instanceof \Dom\Text && null !== $text) {
            $text = \Symfony\Component\HtmlRenderer\Text\TextTransform::apply($text, \Symfony\Component\HtmlRenderer\Text\TextTransform::keywords($style['text-transform'] ?? 'none') ?? []);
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
            if ('inline' === $display) {
                $style['display'] = $display = 'inline-block';
                $style['width'] = $style['height'] = $style['aspect-ratio'] = 'auto';
            }
            $textStyle = array_intersect_key($style, array_flip(self::INHERITED_INLINE));
            $text = \Symfony\Component\HtmlRenderer\Text\TextTransform::apply($text, \Symfony\Component\HtmlRenderer\Text\TextTransform::keywords($style['text-transform'] ?? 'none') ?? []);
            if (\in_array($textStyle['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true) && false !== strpbrk($text, "\t\r\n")) {
                $textStyle['-renderer-preserved-breaks'] = '1';
            }
            // This generic indicator reserves the measured logical slot without copying a browser's artwork.
            static $indicator;
            $indicator ??= new ImageResource('<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 16 16"><rect x="1" y="1" width="14" height="14" fill="none" stroke="#808080"/><path d="M4 4L12 12M12 4L4 12" fill="none" stroke="#808080"/></svg>', 'image/svg+xml', 16.0, 16.0);
            array_splice($children, \count($generatedBefore), 0, [new Box(null, 'block', ['float' => 'rtl' === ($style['direction'] ?? 'ltr') ? 'right' : 'left', 'width' => '16px', 'height' => '16px'], [], null, $indicator), new Box($node, 'inline', $textStyle, [], $text)]);
            $text = null;
        }
        if ($node instanceof \Dom\Element && 'optgroup' === $node->localName && 'http://www.w3.org/1999/xhtml' === $node->namespaceURI && 'none' !== $display && 'select' === $node->parentElement?->localName && 'http://www.w3.org/1999/xhtml' === $node->parentElement->namespaceURI && $this->selectRows($node->parentElement)) {
            if (--$this->remainingInlineFragments < 0) {
                throw new LengthException('Select group headers exceed the box count limit.');
            }
            foreach ($children as $index => $child) {
                if ($child->node instanceof \Dom\Element && 'option' === $child->node->localName && $child->node->parentElement === $node && null === $child->pseudoElement) {
                    $children[$index] = $this->option($child->node, $node->parentElement, $style, $depth - 1);
                }
            }
            $header = array_intersect_key($style, array_flip(self::INHERITED_INLINE));
            $header['display'] = 'block';
            $header['min-height'] = '1lh';
            array_unshift($children, new Box($node, 'block', $header, [], $node->getAttribute('label') ?? ''));
        }
        if ($node instanceof \Dom\Element && 'select' === $node->localName && isset(($this->optionSources[$node] ?? [])['grouped']) && $this->selectRows($node)) {
            $record = $this->optionSources[$node];
            foreach ($children as $index => $child) {
                if ($child->node instanceof \Dom\Element && 'option' === $child->node->localName && $child->node->parentElement === $node && null === $child->pseudoElement) {
                    $children[$index] = $this->option($child->node, $node, $style, $depth);
                }
            }
            $record['rows'] = $children;
            $this->optionSources[$node] = $record;
        }
        if ($node instanceof \Dom\Element && \in_array($node->localName, ['input', 'textarea', 'button', 'select'], true) && !$projectedContent && !$imageInput) {
            $text = 'button' === $node->localName ? null : ($style['--html-control-value'] ?? ControlValue::displayLabel($node) ?? ControlValue::initial($node));
            $type = strtolower($node->getAttribute('type') ?? 'text');
            if ('input' === $node->localName && 'hidden' === $type) {
                $display = 'none';
            }
            if ('input' === $node->localName && \in_array($type, ['checkbox', 'radio'], true)) {
                $text = 'none' === ($style['appearance'] ?? 'auto') ? '' : (('1' === ($style['--html-control-checked'] ?? ($node->hasAttribute('checked') ? '1' : '0'))) ? ('checkbox' === $type ? '✓' : '●') : '');
            }
            if ('select' === $node->localName) {
                $labels = $state['selection-labels'] ?? array_map(SelectOptions::label(...), SelectOptions::selected($node));
                $text = implode("\n", $labels);
            } elseif ('textarea' !== $node->localName && 'password' === $type) {
                $text = str_repeat('•', preg_match_all('/\X/u', $text));
            }
            $style = self::controlStyle($node, $style, false, self::controlPreference($state));
            if ('button' !== $node->localName) {
                $children = [];
            }
            if ('select' === $node->localName && SelectOptions::isListBox($node)) {
                $text = null;
                $rows = max(1, min(1000, (int) ($node->getAttribute('size') ?? '4')));
                $style += ['height' => $rows.'lh', 'overflow-y' => 'auto'];
                $children = $this->options($node, $style, $depth);
            }
        }
        if ($node instanceof \Dom\Element && (\in_array($node->localName, ['progress', 'meter'], true) || 'input' === $node->localName && 'range' === strtolower($node->getAttribute('type') ?? 'text'))) {
            $text = null;
            $children = [];
            $model = match ($node->localName) {
                'progress' => \Symfony\Component\HtmlRenderer\Form\NumericControl::progress($node),
                'meter' => \Symfony\Component\HtmlRenderer\Form\NumericControl::meter($node),
                default => \Symfony\Component\HtmlRenderer\Form\NumericControl::range($node, $state['value'] ?? null),
            };
            $style = self::numericControlStyle($style, 'input' === $node->localName && 'http://www.w3.org/1999/xhtml' === $node->namespaceURI);
            if ('none' !== ($style['appearance'] ?? 'auto')) {
                $range = 'input' === $node->localName;
                $trackName = $range ? 'track' : 'bar';
                $track = array_replace(['position' => 'absolute', 'left' => '0', 'top' => '25%', 'width' => '100%', 'height' => '50%', 'background-color' => '#808080'], $this->pseudoStyle($node, $trackName));
                $fillName = $range ? 'track-fill' : 'bar-fill';
                $fill = $this->pseudoStyle($node, $fillName);
                $fill = array_replace(['position' => 'absolute', 'left' => '0', 'top' => '25%', 'height' => '50%', 'width' => ($model['fraction'] * 100).'%', 'background-color' => $fill['color'] ?? $style['color'] ?? '#000000'], $fill);
                foreach ([$trackName => $track, $fillName => $fill] as $part => $partStyle) {
                    if ('none' !== ($partStyle['display'] ?? 'block')) {
                        $children[] = new Box($node, 'block', $partStyle, [], null, null, null, $part);
                    }
                }
                if ($range) {
                    $thumb = array_replace(['position' => 'absolute', 'left' => ($model['fraction'] * 100).'%', 'top' => '0', 'width' => '1em', 'height' => '1em', 'transform' => 'translateX(-50%)', 'background-color' => $style['color'] ?? '#000000'], $this->pseudoStyle($node, 'thumb'));
                    if ('none' !== ($thumb['display'] ?? 'block')) {
                        $children[] = isset($thumb['content']) ? ($this->generated($node, 'thumb', $thumb + ['display' => 'block'], $this->content->parts($node, $thumb)) ?? new Box($node, 'block', $thumb, [], null, null, null, 'thumb')) : new Box($node, 'block', $thumb, [], null, null, null, 'thumb');
                    }
                }
            }
            if ($children) {
                $partStyle = array_replace(array_intersect_key($style, array_flip([...self::INHERITED_INLINE, 'writing-mode'])), ['position' => 'absolute', 'left' => '0', 'right' => '0', 'top' => '0', 'bottom' => '0']);
                $children = [new Box(null, 'block', $partStyle, $children, null, null, null, 'numeric-content')];
            }
        }

        if ($node instanceof \Dom\Element && $entered) {
            if ($details && null === $summary) {
                $summaryStyle = array_replace(array_intersect_key($style, array_flip(self::INHERITED_INLINE)), ['display' => 'list-item', 'list-style-position' => 'inside', 'list-style-type' => $node->hasAttribute('open') ? 'disclosure-open' : 'disclosure-closed']);
                $summaryChildren = [];
                if (null !== $marker = $this->marker($node, $summaryStyle, ['unicode-bidi' => 'isolate'])) {
                    $summaryChildren[] = $marker;
                }
                $summaryChildren[] = new Box($node, 'inline', array_replace($summaryStyle, ['display' => 'inline']), [], 'Details', null, null, 'summary');
                array_unshift($children, new Box($node, 'list-item', $summaryStyle, $summaryChildren, null, null, null, 'summary'));
            }
            $children = [...$generatedBefore, ...$children];
            if (!$projectedContent && 'select' === $node->localName && !SelectOptions::isListBox($node) && null !== $icon = $this->pseudo($node, 'picker-icon', $style)) {
                $children[] = $icon;
            }
            if (!$shallow && null !== $after = $this->afterContent($node, $style, null !== $image)) {
                $children[] = $after;
            }
        }

        if ('ruby' === $display) {
            $children = $this->ruby($children, $style);
        }
        if (\in_array($display, ['block', 'flow-root', 'list-item', 'inline-block', 'table-cell', 'table-caption'], true)) {
            $children = self::anonymousTables($children, $style);
        }

        if ($this->collectTextSources && $node instanceof \Dom\Element && \in_array($display, ['block', 'flow-root', 'inline-block', 'list-item', 'table-cell', 'table-caption'], true)) {
            [$source, $texts] = \Symfony\Component\HtmlRenderer\Text\SourceText::collect($children, $this->sourceTexts);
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

        if (($this->highlights || $this->targetTexts) && $node instanceof \Dom\Element && \in_array($display, ['block', 'flow-root', 'inline-block', 'list-item', 'table-cell', 'table-caption'], true)) {
            $children = $this->highlight($node, $children);
        }

        if ($node instanceof \Dom\Element && \in_array($display, ['block', 'flow-root', 'list-item', 'table-cell', 'table-caption'], true) && $firstLetter = $this->normalLineHeightStyle($this->read('declared', $node, 'first-letter'), $node, 'first-letter')) {
            $done = false;
            $children = $this->firstLetter($children, self::inputStyle($firstLetter), $done);
            if (null !== \Symfony\Component\HtmlRenderer\Text\InitialLetter::parameters($firstLetter['initial-letter'] ?? 'normal')) {
                $parts = [];
                foreach ($children as $child) {
                    array_push($parts, ...(InlineFormatting::splitBlocks($child, $this->remainingInlineFragments) ?? [$child]));
                }
                $children = $parts;
            }
        }

        if ($node instanceof \Dom\Element && \in_array($display, ['block', 'flow-root', 'list-item', 'table-cell', 'table-caption'], true)) {
            $firstLine = array_intersect_key(self::inputStyle($this->read('declared', $node, 'first-line')), array_flip(['color', '-webkit-text-fill-color', 'text-decoration-line', 'text-decoration-style', 'text-decoration-color', 'text-decoration-thickness']));
            if ($firstLine) {
                $this->impure();
                $origin = (string) ++$this->firstLineSequence;
                $style['-renderer-first-line-root'] = $origin;
                $children = $this->firstLine($children, $firstLine, $origin, $this->normalLineHeightStyle($this->read('declared', $node, 'first-letter'), $node, 'first-letter'));
            }
        }

        $selection = $state['selection'] ?? null;
        if ($selection instanceof TextSelection && $node instanceof \Dom\Element) {
            $selectionStyle = $this->pseudoStyle($node, 'selection');
            if ($selectionStyle) {
                $selection = new TextSelection($selection->anchor, $selection->focus, $selection->caretVisible, $selectionStyle['color'] ?? $selection->foreground, $selectionStyle['background-color'] ?? $selectionStyle['background'] ?? $selection->background);
            }
        }

        if ($node instanceof \Dom\Element && \in_array($node->localName, ['input', 'textarea', 'button', 'select'], true) && null !== $text) {
            $textStyle = array_intersect_key($style, array_flip(['color-scheme', 'text-shadow', 'color', 'font-family', 'font-size', 'font-weight', 'font-style', 'font-variant-caps', 'font-variant-numeric', 'font-variant-position', 'line-height', 'white-space', 'white-space-collapse', 'tab-size', 'letter-spacing', 'word-spacing', 'text-align', 'text-align-last', 'text-justify', 'word-break', 'overflow-wrap', 'hyphens', 'hyphenate-character', 'hyphenate-limit-chars', 'text-decoration-line', 'text-decoration-style', 'text-decoration-color', 'text-decoration-thickness', '-webkit-text-fill-color', 'visibility', 'pointer-events', 'direction']));
            if (\in_array($textStyle['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true) && false !== strpbrk($text, "\t\r\n") || 'pre-line' === ($textStyle['white-space'] ?? '') && str_contains($text, "\t") && false !== strpbrk($text, "\r\n")) {
                $textStyle['-renderer-preserved-breaks'] = $style['-renderer-preserved-breaks'] = '1';
            }
            $placeholder = null;
            $placeholderStyle = [];
            if ('' === $text && $node->hasAttribute('placeholder') && ControlValue::supportsPlaceholder($node)) {
                $placeholderStyle = self::decorationStyle(array_replace($textStyle, $this->pseudoStyle($node, 'placeholder')), $textStyle);
                if ('none' !== ($placeholderStyle['display'] ?? 'inline')) {
                    $placeholder = $node->getAttribute('placeholder') ?? '';
                    if ('input' === $node->localName && 'http://www.w3.org/1999/xhtml' === $node->namespaceURI) {
                        $placeholder = str_replace(["\r", "\n"], '', $placeholder);
                    }
                }
            }
            $caretSlot = '' === $text && (null === $placeholder || '' === $placeholder) && self::contentSizedControl($node, $style);
            $valueStyle = $caretSlot ? array_replace($textStyle, ['width' => '1px']) : $textStyle;
            $valueDisplay = $caretSlot ? 'inline-block' : 'inline';
            if ('select' === $node->localName && !SelectOptions::isListBox($node)) {
                // Like Chrome, a dropdown is as wide as the widest of its options, hidden and disabled ones too
                $valueDisplay = 'inline-block';
                $labels = array_map(SelectOptions::label(...), iterator_to_array($node->querySelectorAll('option'), false));
                $valueStyle['-renderer-option-labels'] = json_encode($labels, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
            }
            array_splice($children, \count($generatedBefore), 0, [new Box($node, $valueDisplay, $valueStyle, [], $text, null, $selection)]);
            if ('input' === $node->localName && isset($state['completion']) && \is_string($state['completion']) && '' !== $state['completion']) {
                $suggestionStyle = self::decorationStyle(array_replace($textStyle, $this->pseudoStyle($node, 'suggestion')), $textStyle);
                if ('none' !== ($suggestionStyle['display'] ?? 'inline')) {
                    array_splice($children, \count($generatedBefore) + 1, 0, [new Box($node, 'inline', $suggestionStyle, [], $state['completion'], null, null, 'suggestion')]);
                }
            }

            if (null !== $placeholder) {
                array_splice($children, \count($generatedBefore) + 1, 0, [new Box($node, 'inline', $placeholderStyle, [], $placeholder, null, null, 'placeholder')]);
            }

            $text = null;
            $selection = null;
        }

        if (!$projectedContent && $node instanceof \Dom\Element && \in_array($node->localName, ['select', 'input'], true) && ($state['picker-open'] ?? false) && isset($state['picker-layer']) && \is_int($state['picker-layer'])) {
            $pickerStyle = array_replace(['display' => 'block', 'position' => 'fixed', 'left' => '0', 'top' => '0', 'box-sizing' => 'border-box', 'width' => 'max-content', 'min-width' => '100%', 'max-height' => '50vh', 'overflow-y' => 'auto', 'border-width' => '1px', 'border-style' => 'solid', 'border-color' => $style['color'] ?? '#000000'], $this->pseudoStyle($node, 'picker'));
            if ('input' === $node->localName) {
                $pickerStyle += ['background-color' => 'Canvas', 'color' => 'CanvasText'];
            }
            unset($pickerStyle['--html-scroll-y']);
            if (isset($state['picker-scroll-y']) && \is_float($state['picker-scroll-y']) && is_finite($state['picker-scroll-y'])) {
                $pickerStyle['--html-scroll-y'] = (string) max(0.0, $state['picker-scroll-y']);
            }
            if ('none' !== ($pickerStyle['display'] ?? 'block')) {
                $options = [];
                if ('input' === $node->localName) {
                    $suggestionStyle = array_replace(array_intersect_key($style, array_flip(self::INHERITED_INLINE)), ['display' => 'block', 'white-space' => 'nowrap', 'color' => 'CanvasText'], $this->pseudoStyle($node, 'suggestion'));
                    foreach ($state['picker-items'] ?? [] as $value) {
                        if (!\is_string($value)) {
                            throw new InvalidArgumentException('Picker suggestions must be strings.');
                        }
                        $optionStyle = $suggestionStyle;
                        if ($value === ($state['picker-active-value'] ?? null)) {
                            $optionStyle['background-color'] = 'Highlight';
                            $optionStyle['color'] = 'HighlightText';
                        }
                        $optionStyle['-renderer-suggestion-value'] = $value;
                        $options[] = new Box($node, 'block', $optionStyle, [], $value, null, null, 'suggestion');
                    }
                } else {
                    $options = $this->options($node, $style, $depth);
                }
                $children[] = new Box($node, 'block', $pickerStyle, $options, null, null, null, 'picker', $state['picker-layer']);
            }
        }

        if (\in_array($display, ['block', 'flow-root', 'list-item', 'inline-block'], true)) {
            $flow = [];
            foreach ($children as $child) {
                array_push($flow, ...(InlineFormatting::splitBlocks($child, $this->remainingInlineFragments) ?? [$child]));
            }
            $children = $flow;
        }

        $topLayer = $node instanceof \Dom\Element && isset($state['top-layer']) && \is_int($state['top-layer']) ? $state['top-layer'] : null;
        if (null !== $topLayer) {
            $backdrop = $this->pseudoStyle($node, 'backdrop');
            if ('none' !== ($backdrop['display'] ?? 'block')) {
                $backdrop = array_replace($backdrop, ['position' => 'fixed', 'top' => '0', 'right' => '0', 'bottom' => '0', 'left' => '0']);
                array_unshift($children, new Box(null, 'block', $backdrop, [], null, null, null, 'backdrop', $topLayer));
            }
        }

        if (null !== $text && (\in_array($style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true) && false !== strpbrk($text, "\t\r\n") || 'pre-line' === ($style['white-space'] ?? '') && $node instanceof \Dom\Text && false !== strpbrk($text, "\r\n"))) {
            $style['-renderer-preserved-breaks'] = '1';
        }
        $box = $this->finish($node, $display, $style, $children, $text, $image, $selection, $state, $topLayer);
        if ($node instanceof \Dom\Element && ScrollControls::hostsControls(['display' => $display] + $style)) {
            $this->impure();
            $buttons = [];
            foreach (['up', 'down', 'left', 'right'] as $direction) {
                if (null !== $button = $this->pseudo($node, 'scroll-button('.$direction.')', $style)) {
                    $buttons[$direction] = $button;
                }
            }
            $group = null;
            $position = $style['scroll-marker-group'] ?? 'none';
            if (\in_array($position, ['before', 'after'], true)) {
                $markers = [];
                foreach ($node->childNodes as $child) {
                    if (isset($this->scrollMarkers[$child])) {
                        $markers[] = $this->scrollMarkers[$child];
                    }
                }
                if ($markers) {
                    $groupStyle = array_replace(array_intersect_key($style, array_flip(self::INHERITED_INLINE)), $this->pseudoStyle($node, 'scroll-marker-group'));
                    $groupStyle = array_replace(['display' => 'flex', 'flex-direction' => 'row', 'flex-wrap' => 'nowrap'], $groupStyle);
                    if ('none' !== $groupStyle['display']) {
                        $group = new Box($node, $groupStyle['display'], $groupStyle, $markers, null, null, null, 'scroll-marker-group');
                    }
                }
            }
            $box = ScrollControls::compose($box, $buttons, $group, $position);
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

        if ($node instanceof \Dom\Element && 'option' === $node->localName && 'http://www.w3.org/1999/xhtml' === $node->namespaceURI && 'none' !== $display && !$node->hasAttribute('label') && null !== $node->firstElementChild) {
            $this->optionSources ??= new \SplObjectStorage();
            $record = $this->optionSources[$node] ?? [];
            $record['body'] = $box;
            $this->optionSources[$node] = $record;
        }

        return $box;
    }

    /**
     * Builds a child, reusing the boxes an earlier build kept for it while nothing they were built from changed.
     */
    private function buildChild(\Dom\Node $node, array $inherited, int $depth): Box
    {
        if (null === $this->reuse || !$node instanceof \Dom\Element || $depth > self::MAX_OWNER_DEPTH / 2 || $this->highlights || $this->targetTexts || $this->collectTextSources || null !== $this->anonymousGroups || null !== $this->usedStyles || !\in_array(($this->styles[$node] ?? [])['display'] ?? 'inline', ['block', 'flow-root'], true)) {
            return $this->buildNode($node, $inherited, $depth);
        }
        // Element states reach children as style hints of their parent, which children do not read
        $parent = $inherited;
        foreach (self::STATE_HINTS as $hint) {
            unset($parent[$hint]);
        }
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

    /**
     * Marks the subtrees being built as depending on the rest of the document, or as too large to keep.
     */
    private function impure(): void
    {
        if ($this->recordings) {
            $this->recordings[array_key_last($this->recordings)] = ['reads' => [], 'impure' => true];
        }
    }

    private function read(string $kind, \Dom\Element $element, mixed $argument): mixed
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

    private function selectRows(\Dom\Element $select): bool
    {
        $state = $this->states[$select] ?? [];
        $displayed = 'none' !== (($this->styles[$select] ?? [])['display'] ?? 'block') && !isset($this->anonymousGroups[$select]);
        $open = ($state['picker-open'] ?? false) && isset($state['picker-layer']) && \is_int($state['picker-layer']);

        return $displayed && (SelectOptions::isListBox($select) || $open && 'none' !== ($this->pseudoStyle($select, 'picker')['display'] ?? 'block'));
    }

    /** @return \Generator<int, \Dom\Element> */
    private function paintOptions(\Dom\Element $select): \Generator
    {
        if ('http://www.w3.org/1999/xhtml' !== $select->namespaceURI) {
            return;
        }
        $node = $select->firstElementChild;
        while (null !== $node && $select->contains($node)) {
            $option = null;
            $descend = false;
            if ('http://www.w3.org/1999/xhtml' === $node->namespaceURI && 'none' !== (($this->styles[$node] ?? [])['display'] ?? 'block') && 'select' !== $node->localName) {
                if ('option' === $node->localName) {
                    if ($node->closest('select') === $select) {
                        $option = $node;
                    }
                } else {
                    $descend = null !== $node->firstElementChild;
                }
            }
            if ($descend) {
                $node = $node->firstElementChild;
            } else {
                while (null !== $node && $node !== $select && null === $node->nextElementSibling) {
                    $node = $node->parentElement;
                }
                $node = null !== $node && $node !== $select ? $node->nextElementSibling : null;
            }
            if (null !== $option) {
                yield $option;
            }
        }
    }

    private function optionRow(\Dom\Element $option): bool
    {
        $select = $option->closest('select');
        if (null === $select || 'http://www.w3.org/1999/xhtml' !== $select->namespaceURI) {
            return false;
        }
        $this->optionSources ??= new \SplObjectStorage();
        $record = $this->optionSources[$select] ?? [];
        if (!isset($record['rowsPrepared'])) {
            $record['rowsPrepared'] = true;
            if ($this->selectRows($select)) {
                foreach ($this->paintOptions($select) as $row) {
                    if ('none' !== (($this->styles[$row] ?? [])['display'] ?? 'block')) {
                        $rowRecord = $this->optionSources[$row] ?? [];
                        $rowRecord['row'] = true;
                        $this->optionSources[$row] = $rowRecord;
                    }
                }
            }
            $this->optionSources[$select] = $record;
        }

        return isset(($this->optionSources[$option] ?? [])['row']);
    }

    private function options(\Dom\Element $select, array $inherited, int $depth): array
    {
        if (isset(($this->optionSources[$select] ?? [])['rows'])) {
            return $this->optionSources[$select]['rows'];
        }
        $options = [];
        foreach ($this->paintOptions($select) as $option) {
            if ('none' !== (($this->styles[$option] ?? [])['display'] ?? 'block')) {
                $options[] = $this->option($option, $select, $inherited, $depth);
            }
        }

        return $options;
    }

    private function option(\Dom\Element $option, \Dom\Element $select, array $inherited, int $depth): Box
    {
        $style = $this->styles[$option] ?? [];
        $native = 'http://www.w3.org/1999/xhtml' === $option->namespaceURI;
        $rich = $native && !$option->hasAttribute('label') && null !== $option->firstElementChild;
        $authored = $native && \array_key_exists('content', $this->resolver->getCascadeRecord($option)['pseudos']['checkmark']['declarations'] ?? []);
        $record = $this->optionSources[$option] ?? null;
        if ($rich && !isset($record['body']) || $authored && !isset($record['visited'])) {
            $optionDepth = $depth + 1;
            for ($parent = $option->parentElement; null !== $parent && $parent !== $select; $parent = $parent->parentElement) {
                ++$optionDepth;
            }
            $source = $this->buildNode($option, $inherited, $optionDepth);
            $record = $this->optionSources[$option] ?? [];
            if ($rich) {
                $record['body'] = $source;
            }
        }
        $body = $record['body'] ?? null;
        $children = $rich && null !== $body ? $body->children : [];
        $checkmark = $record['checkmark'] ?? null;
        if (null === $checkmark && [] === $children) {
            return new Box($option, 'block', $style, [], SelectOptions::label($option));
        }
        if ([] === $children) {
            $children[] = new Box($option, 'inline', $style, [], SelectOptions::label($option));
        }
        if (null !== $checkmark) {
            array_unshift($children, $checkmark);
        }

        return new Box($option, 'block', $style, $children);
    }

    private function marker(\Dom\Element $node, array $style, array $pseudo): ?Box
    {
        $this->impure();
        $markerStyle = array_replace(array_intersect_key($style, array_flip(['color-scheme', 'text-shadow', 'color', 'font-family', 'font-size', 'font-weight', 'font-style', 'font-variant-caps', 'font-variant-numeric', 'font-variant-position', 'line-height', 'visibility', 'direction', 'list-style-position'])), $pseudo);
        $markerStyle['display'] = 'inline';
        $markerStyle['list-style-position'] ??= 'outside';

        $parts = $this->content->marker($node, $style, $pseudo);
        if (!isset($pseudo['content']) || \in_array($pseudo['content'], ['normal', ''], true)) {
            $inline = array_intersect_key($markerStyle, array_flip(self::INHERITED_INLINE));
            $image = null;
            if (1 === \count($parts ?? []) && isset($parts[0]['url'])) {
                if (null === $loaded = $this->resources->image($parts[0]['url'], 'none' !== strtolower(trim($markerStyle['image-orientation'] ?? 'from-image')))) {
                    $parts = $this->content->marker($node, array_replace($style, ['list-style-image' => 'none']), $pseudo);
                } else {
                    $image = new Box($node, 'inline-block', $inline, [], null, $loaded, null, 'marker');
                }
            } elseif ([] === $parts && preg_match('/^(?:repeating-)?(?:linear|radial|conic)-gradient\(/i', trim($style['list-style-image'] ?? 'none'))) {
                // Like Chrome, an image without an intrinsic size is a square about half the ascent of the font tall
                $image = new Box($node, 'inline-block', array_replace($inline, ['width' => '0.4em', 'height' => '0.4em', 'background-image' => $style['list-style-image']]), [], null, null, null, 'marker');
            }
            if (null !== $image) {
                // Like Chrome, an image marker stands 7px from the text it marks
                $gap = new Box($node, 'inline-block', array_replace($inline, ['width' => '7px', 'height' => '0']), [], null, null, null, 'marker');

                return new Box($node, $markerStyle['display'], $markerStyle, [$image, $gap], null, null, null, 'marker');
            }
        }

        return $this->generated($node, 'marker', $markerStyle, $parts);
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
