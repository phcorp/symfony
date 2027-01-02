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

use Symfony\Component\HtmlRenderer\Css\ContentResolver;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\InlineFormatting;
use Symfony\Component\HtmlRenderer\Layout\StretchSize;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;
use Symfony\Component\HtmlRenderer\Text\HighlightRanges;
use Symfony\Component\HtmlRenderer\Text\InitialLetter;
use Symfony\Component\HtmlRenderer\Text\SourceText;
use Symfony\Component\HtmlRenderer\Text\TextTransform;

/**
 * @internal
 */
final class GeneratedContent
{
    private ContentResolver $content;
    private int $firstLineSequence = 0;
    private \SplObjectStorage $scrollMarkers;

    /**
     * @param \SplObjectStorage<\Dom\Element, array<string, string>> $styles
     * @param \Closure(array<string, string>): float|null            $symbolMarkerAscent The ascent of the font of a marker style, to draw
     *                                                                                   the disc, circle and square markers as shapes; null keeps them text
     */
    public function __construct(\SplObjectStorage $styles, private readonly StyleResolver $resolver, private readonly ResourceCollection $resources, private readonly array $highlights, private readonly array $targetTexts, private readonly ?\Closure $symbolMarkerAscent = null)
    {
        // A closure bound to this would make a cycle through the content resolver
        $this->content = new ContentResolver($resolver->getCounterStyles(...), $styles, static fn (\Dom\Element $element, string $name): bool => self::listItem($resolver, $element, $name), null !== $symbolMarkerAscent);
        $this->scrollMarkers = new \SplObjectStorage();
    }

    public function reset(): void
    {
        $this->scrollMarkers = new \SplObjectStorage();
    }

    public function hasHighlights(): bool
    {
        return $this->highlights || $this->targetTexts;
    }

    public function enter(\Dom\Element $element, array $style): void
    {
        $this->content->enter($element, $style);
    }

    public function leave(): void
    {
        $this->content->leave();
    }

    public function parts(\Dom\Element $element, array $style): ?array
    {
        return $this->content->parts($element, $style);
    }

    /**
     * @return array<string, string>
     */
    public function pseudoStyle(\Dom\Element $element, string $name, BoxBuildHostInterface $host): array
    {
        $style = BoxBuilder::inputStyle($host->read('style', $element, $name));
        $principal = $host->usedStyle($element);
        // The ::marker of a ::before or an ::after inherits its color from it, which is no used style of the element
        if (isset($principal['color']) && !str_contains($name, '::') && !$host->read('color', $element, $name)) {
            $style['color'] = $principal['color'];
        }

        $used = $host->usedStyle($element, $name);
        if (!\array_key_exists('line-height', $used)) {
            $style = $host->lineHeightStyle($style, $element, $name);
        }

        return array_replace($style, $used);
    }

    public function pseudo(\Dom\Element $element, string $name, array $inherited, BoxBuildHostInterface $host, bool $uncheckedOption = false): ?Box
    {
        // Without a matching rule, ::before and ::after keep their initial content and generate no box
        if (('before' === $name || 'after' === $name) && 'q' !== $element->localName && !$host->read('pseudo', $element, $name)) {
            return null;
        }
        $passwordChrome = null;
        if (Namespaces::HTML === $element->namespaceURI && 'input' === $element->localName && 'password' === strtolower($element->getAttribute('type') ?? '') && \in_array($name, ['before', 'after'], true)) {
            $passwordChrome = $this->resolver->getCascadeRecord($element, $name)['declarations']['content'] ?? null;
            if ('user-agent' !== ($passwordChrome['origin'] ?? null)) {
                return null;
            }
        }
        $style = BoxBuilder::decorationStyle($this->pseudoStyle($element, $name, $host), $inherited);
        if (null !== $passwordChrome) {
            // Device chrome cannot substitute password-derived custom properties.
            $style['content'] = $passwordChrome['value'];
        }
        if ('checkmark' === $name && 'option' === $element->localName && Namespaces::HTML === $element->namespaceURI && $uncheckedOption && !\array_key_exists('visibility', $this->resolver->getCascadeRecord($element)['pseudos'][$name]['declarations'] ?? []) && !\array_key_exists('visibility', $host->usedStyle($element, $name))) {
            $style['visibility'] = 'hidden';
        }
        if ('q' === $element->localName && \in_array($name, ['before', 'after'], true) && !\array_key_exists('content', $style)) {
            $style = array_replace(array_intersect_key($inherited, array_flip(['color-scheme', 'text-shadow', 'color', 'font-family', 'font-size', 'font-weight', 'font-style', 'font-variant-caps', 'font-variant-numeric', 'font-variant-position', 'line-height', 'quotes'])), $style, ['content' => 'before' === $name ? 'open-quote' : 'close-quote']);
        }
        if ('none' === ($style['display'] ?? 'inline')) {
            return null;
        }
        // A stretch size fills the element, as that of a child does
        if (\in_array('stretch', $style, true)) {
            $style = StretchSize::resolve($style, $inherited, false, $element === $element->ownerDocument->documentElement, false);
        }

        // Generated content reads counters, quotes and languages of the rest of the document, and can change them
        if (!\in_array(strtolower(trim($style['content'] ?? 'none')), ['none', 'normal'], true)) {
            $host->impure();
        }

        // Like Chrome, a ::before or ::after that is a list item has a marker of its own, from its own list style, but not the
        // device chrome of a password field, whose marker could read its value through a custom property
        $marker = null === $passwordChrome && \in_array($name, ['before', 'after'], true) && 'block' === ($style['display'] ?? 'inline') && self::listItem($this->resolver, $element, $name) ? $this->marker($element, $style, $this->pseudoStyle($element, $name.'::marker', $host), $host, $name) : null;

        // A float, an absolutely positioned box or a flex or grid item is laid out as a block, whatever its display
        return $this->generated($element, $name, $style, $this->content->parts($element, $style), Box::isAbsolutelyPositioned($style) || 'none' !== ($style['float'] ?? 'none') || \in_array($inherited['display'] ?? 'block', ['flex', 'inline-flex', 'grid', 'inline-grid', '-webkit-box', '-webkit-inline-box'], true), $marker);
    }

    public function generated(\Dom\Element $element, string $name, array $style, ?array $parts, bool $blockified = false, ?Box $marker = null): ?Box
    {
        if (null === $parts) {
            return null;
        }
        // Like Chrome, a pseudo-element of display contents has no box: its content is on the line, with the values it inherits
        if ('contents' === ($style['display'] ?? 'inline')) {
            $style = ['display' => 'inline'] + array_intersect_key($style, array_flip(BoxBuilder::INHERITED_INLINE));
            $blockified = false;
        }
        $inline = 'inline' === ($style['display'] ?? 'inline') && !$blockified;
        $formattingContext = \in_array($style['display'] ?? 'inline', ['table', 'inline-table', 'flex', 'inline-flex', 'grid', 'inline-grid'], true);
        // Like Chrome, an inline box with edges at its sides is cut over the lines of its texts, which take none of them, as the
        // content beside a marker is a text of its own
        $cut = $inline && InlineFormatting::mayDecorate($style);
        $contentStyle = $formattingContext || $cut || null !== $marker ? array_intersect_key($style, array_flip(BoxBuilder::INHERITED_INLINE)) : $style;
        $children = [];
        foreach ($parts as $part) {
            if (isset($part['disclosure'])) {
                $children[] = self::disclosureSymbol($part['disclosure'], $contentStyle);
            } elseif (isset($part['url'])) {
                if (null !== $image = $this->resources->image($part['url'], 'none' !== strtolower(trim($style['image-orientation'] ?? 'from-image')))) {
                    $children[] = new Box($element, 'inline-block', $contentStyle, [], null, $image, null, $name);
                }
            } else {
                $text = TextTransform::apply($part['text'], TextTransform::keywords($style['text-transform'] ?? 'none') ?? []);
                $textStyle = $contentStyle;
                // Its preserved newlines break the line around it, as those of a text do; in a box of another display than
                // inline, it is a text of its own, which inherits from the box but takes none of its edges or effects
                if (\in_array($contentStyle['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true) && false !== strpbrk($text, "\t\r\n")) {
                    $textStyle = $inline ? $contentStyle : array_intersect_key($style, array_flip(BoxBuilder::INHERITED_INLINE));
                    $style['-renderer-preserved-breaks'] = $textStyle['-renderer-preserved-breaks'] = '1';
                }
                $children[] = new Box($element, 'inline', $textStyle, [], $text, null, null, $name);
            }
        }
        // Like the texts of an element, which its builder trims, the content of a ::before or an ::after of lines of its own, as
        // a block, an inline block, a float or an item, but not a ruby, whose content is on the line, loses the collapsible
        // spaces it starts and ends them with; Chrome gives
        // text fields none, whose prompts a renderer lays out in the line of their value
        if (($blockified || !\in_array($style['display'] ?? 'inline', ['inline', 'ruby'], true)) && $children && ('before' === $name || 'after' === $name) && !\in_array($element->localName, ['input', 'textarea'], true) && !\in_array($style['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true)) {
            $spaces = 'pre-line' === ($style['white-space'] ?? 'normal') ? " \t\f" : " \t\n\r\f";
            if (null !== $children[0]->text) {
                $children[0] = new Box($element, 'inline', $children[0]->style, [], ltrim($children[0]->text, $spaces), null, null, $name);
            }
            if (null !== $children[$last = array_key_last($children)]->text) {
                $children[$last] = new Box($element, 'inline', $children[$last]->style, [], rtrim($children[$last]->text, $spaces), null, null, $name);
            }
        }
        // Like Chrome, a formatting context or a block with an empty or collapsible text has no line, and is as tall as its
        // edges, but for a list item, whose marker is on a line
        if (($formattingContext || !$inline) && self::blank($children) && ($formattingContext || !self::listItem($this->resolver, $element, $name))) {
            $children = [];
        }
        if (null !== $marker) {
            array_unshift($children, $marker);
            $style['display'] = 'list-item';
        }
        // A box of another display keeps a text whose newlines break its lines as a child, where they are lifted out of it, a box
        // cut over its lines a text it can wrap, and a list item its marker, even alone
        if (null === $marker && 1 === \count($children) && (null !== $children[0]->text || null !== $children[0]->image) && !$formattingContext && (!$cut || '' === trim((string) $children[0]->text)) && ($inline || !isset($children[0]->style['-renderer-preserved-breaks']))) {
            $child = $children[0];

            return new Box($element, $style['display'] ?? 'inline', $style, [], $child->text, $child->image, null, $name);
        }

        return new Box($element, $style['display'] ?? 'inline', $style, $children, null, null, null, $name);
    }

    /**
     * @param list<Box> $children
     */
    private static function blank(array $children): bool
    {
        // The edges of the box the text takes its style from are not its own
        return 1 === \count($children) && null !== $children[0]->text
            && ('' === $children[0]->text || InlineFormatting::collapsibleWhitespace(new Box(null, 'inline', array_intersect_key($children[0]->style, ['white-space' => true, 'white-space-collapse' => true]), [], $children[0]->text)));
    }

    private static function listItem(StyleResolver $resolver, \Dom\Element $element, string $name): bool
    {
        // The resolved display, with its var() substituted, still says list-item, which the used display of a
        // pseudo-element reads as block
        return str_contains(strtolower($resolver->getCascadeRecord($element, $name)['resolved']['display'] ?? ''), 'list-item');
    }

    /** @return list<Box> */
    public function before(\Dom\Element $node, array $style, bool $replaced, BoxBuildHostInterface $host): array
    {
        $before = [];
        if (str_contains($style['display'] ?? 'block', 'list-item')) {
            if (null !== $marker = $this->marker($node, $style, $this->pseudoStyle($node, 'marker', $host), $host)) {
                $before[] = $marker;
            }
        }
        if (!$replaced && null !== $box = $this->pseudo($node, 'before', $style, $host)) {
            $before[] = $box;
        }

        return $before;
    }

    public function after(\Dom\Element $node, array $style, bool $replaced, BoxBuildHostInterface $host): ?Box
    {
        $after = $replaced ? null : $this->pseudo($node, 'after', $style, $host);
        $this->scrollMarker($node, $style, $host);
        $this->content->leave();

        return $after;
    }

    public function scrollMarker(\Dom\Element $node, array $style, BoxBuildHostInterface $host): void
    {
        if (null !== $marker = $this->pseudo($node, 'scroll-marker', $style, $host)) {
            $host->impure();
            $this->scrollMarkers[$node] = $marker;
        }
    }

    /**
     * The scroll buttons and the scroll marker group of a box, see ScrollControls::compose().
     *
     * @param array<string, string> $parent  The style of the parent of the box, which its buttons are children of
     * @param bool                  $grouped Whether the box has a scroll marker group
     *
     * @return array{list<Box>, list<Box>} The controls before the box and after it
     */
    public function scrollControls(\Dom\Element $node, array $style, array $parent, bool $grouped, BoxBuildHostInterface $host): array
    {
        $buttons = [];
        $styled = $this->resolver->hasScrollControls() ? $host->read('scroll-buttons', $node, null) : [];
        foreach ($styled ? ScrollControls::directions($style) : [] as $direction) {
            if (\in_array($direction, $styled, true) && null !== $button = $this->pseudo($node, 'scroll-button('.$direction.')', $parent, $host)) {
                $buttons[] = $button;
            }
        }
        if (!$buttons && !$grouped) {
            return [[], []];
        }
        $host->impure();
        $group = null;
        if ($grouped) {
            $markers = [];
            foreach ($node->childNodes as $child) {
                if (isset($this->scrollMarkers[$child])) {
                    $markers[] = $this->scrollMarkers[$child];
                }
            }
            // Like Chrome, a group without markers too
            $groupStyle = array_replace(array_intersect_key($style, array_flip(BoxBuilder::INHERITED_INLINE)), $this->pseudoStyle($node, 'scroll-marker-group', $host));
            $groupStyle = array_replace(['display' => 'flex', 'flex-direction' => 'row', 'flex-wrap' => 'nowrap'], $groupStyle);
            // which is as large as it would be empty, whatever its containment: its markers overflow it
            $groupStyle['contain'] = trim(preg_replace('/\bnone\b/i', '', $groupStyle['contain'] ?? '').' size');
            if ('none' !== $groupStyle['display']) {
                $group = new Box($node, $groupStyle['display'], $groupStyle, $markers, null, null, null, 'scroll-marker-group');
            }
        }

        if (null === $group) {
            return [[], $buttons];
        }

        return 'before' === ($style['scroll-marker-group'] ?? 'none') ? [[$group], $buttons] : [[], [...$buttons, $group]];
    }

    public function backdrop(\Dom\Element $node, int $topLayer, BoxBuildHostInterface $host): ?Box
    {
        $backdrop = $this->pseudoStyle($node, 'backdrop', $host);
        if ('none' === ($backdrop['display'] ?? 'block')) {
            return null;
        }
        $backdrop = array_replace($backdrop, ['position' => 'fixed', 'top' => '0', 'right' => '0', 'bottom' => '0', 'left' => '0']);

        return new Box(null, 'block', $backdrop, [], null, null, null, 'backdrop', $topLayer);
    }

    /**
     * @param 'before'|'after'|null $owner The ::before or ::after whose marker it is, null for the element's
     */
    public function marker(\Dom\Element $node, array $style, array $pseudo, BoxBuildHostInterface $host, ?string $owner = null): ?Box
    {
        $host->impure();
        $markerStyle = array_replace(array_intersect_key($style, array_flip(['color-scheme', 'text-shadow', 'color', 'font-family', 'font-size', 'font-weight', 'font-style', 'font-variant-caps', 'font-variant-numeric', 'font-variant-position', 'line-height', 'visibility', 'direction', 'list-style-position'])), $pseudo);
        $markerStyle['display'] = 'inline';
        $markerStyle['list-style-position'] ??= 'outside';

        $parts = $this->content->marker($node, $style, $pseudo, $owner);
        if (!isset($pseudo['content']) || \in_array($pseudo['content'], ['normal', ''], true)) {
            $inline = array_intersect_key($markerStyle, array_flip(BoxBuilder::INHERITED_INLINE));
            $image = null;
            if (1 === \count($parts ?? []) && isset($parts[0]['url'])) {
                if (null === $loaded = $this->resources->image($parts[0]['url'], 'none' !== strtolower(trim($markerStyle['image-orientation'] ?? 'from-image')))) {
                    $parts = $this->content->marker($node, array_replace($style, ['list-style-image' => 'none']), $pseudo, $owner);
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
            if (null !== $this->symbolMarkerAscent && \in_array(strtolower($style['list-style-type'] ?? 'disc'), ['disc', 'circle', 'square'], true) && [] !== ($parts ?? [])) {
                return $this->symbolMarker($node, strtolower($style['list-style-type'] ?? 'disc'), $markerStyle);
            }
            // Like Chrome, a style extending a disclosure style draws its triangle
            if (null !== $this->symbolMarkerAscent && null !== ($disclosure = $this->resolver->getCounterStyles()->disclosure($style['list-style-type'] ?? 'disc')) && [] !== ($parts ?? [])) {
                return $this->disclosureMarker($node, $disclosure, $markerStyle);
            }
        }

        return $this->generated($node, 'marker', $markerStyle, $parts);
    }

    /**
     * A disc, circle or square marker the way Chrome draws it: a shape about a third of the ascent of the font wide, a
     * pixel from each side of a box two pixels wider, that an outside marker places two thirds of the ascent and 8px
     * from the start of the text, and an inside marker 1em before it, a pixel into the start of the line.
     *
     * @param array<string, string> $markerStyle
     */
    private function symbolMarker(\Dom\Element $node, string $type, array $markerStyle): Box
    {
        $size = (float) ($markerStyle['font-size'] ?? 16.0);
        // Chrome reads the ascent of the font rounded to whole pixels, then computes in integers
        $ascent = $size > 0 ? max(0, (int) round(($this->symbolMarkerAscent)($markerStyle))) : 0;
        $offset = intdiv(2 * $ascent, 3);
        // A marker of a zero font size has no width
        $bullet = $size > 0 ? intdiv($offset + 1, 2) : 0;
        $side = $size > 0 ? 1 : 0;
        $color = $markerStyle['color'] ?? 'canvastext';
        $shape = ['-renderer-marker-symbol' => '1', 'box-sizing' => 'border-box', 'width' => $bullet.'px', 'height' => $bullet.'px', 'margin-left' => $side.'px', 'margin-right' => $side.'px', 'margin-bottom' => max(0, $ascent - intdiv(3 * ($ascent - $offset), 2) - $bullet).'px', 'color' => $color];
        $shape += match ($type) {
            'disc' => ['background-color' => $color, 'border-radius' => '50%'],
            'circle' => ['border-width' => '1px', 'border-style' => 'solid', 'border-color' => $color, 'border-radius' => '50%'],
            default => ['background-color' => $color],
        };
        $rtl = 'rtl' === ($markerStyle['direction'] ?? 'ltr');
        if ('inside' === $markerStyle['list-style-position']) {
            $markerStyle[$rtl ? 'margin-right' : 'margin-left'] = '-1px';
            $markerStyle[$rtl ? 'margin-left' : 'margin-right'] = max(0.0, $size).'px';
        } else {
            // The room between the marker and the text, which Chrome gives the outside marker as an end margin
            $markerStyle['-renderer-marker-gap'] = ($offset + 8 - $bullet - 2 * $side).'px';
        }

        return new Box($node, 'inline', $markerStyle, [new Box(null, 'inline-block', $shape)], null, null, null, 'marker');
    }

    /**
     * An inside disclosure marker the way Chrome draws it: a triangle in a square 0.66em wide, standing on the baseline
     * 0.4em before the text, both of the specified font size floored to layout units.
     *
     * @param array<string, string> $markerStyle
     */
    private function disclosureMarker(\Dom\Element $node, string $type, array $markerStyle): Box
    {
        $size = max(0.0, (float) ($markerStyle['font-size'] ?? 16.0));
        $rtl = 'rtl' === ($markerStyle['direction'] ?? 'ltr');
        if ('inside' === $markerStyle['list-style-position']) {
            $markerStyle[$rtl ? 'margin-right' : 'margin-left'] = '0px';
            $markerStyle[$rtl ? 'margin-left' : 'margin-right'] = (floor($size * 0.4 * 64) / 64).'px';
        } else {
            // Like Chrome, an outside marker is the triangle alone, without the prefix and suffix of its style, 8px from the text
            $markerStyle['-renderer-marker-gap'] = '8px';
        }

        return new Box($node, 'inline', $markerStyle, [self::disclosureSymbol($type, $markerStyle)], null, null, null, 'marker');
    }

    /**
     * The triangle Chrome draws for a disclosure symbol, 0.66em wide, which a marker or a counter in generated content holds.
     */
    private static function disclosureSymbol(string $type, array $style): Box
    {
        $side = floor(max(0.0, (float) ($style['font-size'] ?? 16.0)) * 0.66 * 64) / 64;
        $color = $style['color'] ?? 'canvastext';
        // A triangle of two halves, pointing to the text when closed, which is on its left in right-to-left text, and down when
        // open: borders would be snapped to whole pixels
        // Its margin box is the middle point of its line, which it does not make taller
        [$start, $end] = 'rtl' === ($style['direction'] ?? 'ltr') ? ['right', 'left'] : ['left', 'right'];
        $shape = ['width' => $side.'px', 'height' => $side.'px', 'margin-top' => -$side / 2 .'px', 'margin-bottom' => -$side / 2 .'px', 'vertical-align' => 'middle', 'color' => $color, 'background-repeat' => 'no-repeat'] + ('disclosure-open' === $type
            ? ['background-image' => 'linear-gradient(to bottom left, '.$color.' 50%, transparent 50%), linear-gradient(to bottom right, '.$color.' 50%, transparent 50%)', 'background-position' => 'left top, right top', 'background-size' => '50% 100%']
            : ['background-image' => 'linear-gradient(to top '.$end.', '.$color.' 50%, transparent 50%), linear-gradient(to bottom '.$end.', '.$color.' 50%, transparent 50%)', 'background-position' => $start.' top, '.$start.' bottom', 'background-size' => '100% 50%']);

        return new Box(null, 'inline-block', $shape + array_intersect_key($style, array_flip(BoxBuilder::INHERITED_INLINE)));
    }

    /**
     * @param list<Box>                      $children
     * @param \SplObjectStorage<Box, string> $sourceTexts
     *
     * @return list<Box>
     */
    public function highlight(\Dom\Element $element, array $children, \SplObjectStorage $sourceTexts, BoxBuildHostInterface $host): array
    {
        [$source, $texts] = SourceText::collect($children, $sourceTexts);
        $rules = [];
        foreach ($this->highlights as $name => [$search, $matchCase]) {
            if ($style = HighlightRanges::declarations(BoxBuilder::inputStyle($host->lineHeightStyle($this->resolver->getPseudoDeclaredStyle($element, 'highlight('.$name.')'), $element, 'highlight('.$name.')')))) {
                $rules[] = [HighlightRanges::pattern($search, $matchCase), $style];
            }
        }
        foreach ($this->targetTexts as [$pattern, $nodes]) {
            if (!array_any($texts, static fn (array $text): bool => $text[0]->node instanceof \Dom\Text && isset($nodes[$text[0]->node]))) {
                continue;
            }
            $record = $this->resolver->getCascadeRecord($element, 'target-text');
            $style = HighlightRanges::declarations(BoxBuilder::inputStyle(array_intersect_key($record['computed'], $record['specified'])));
            if ($style) {
                $rules[] = [$pattern, $style, 1];
            }
        }
        if (!$rules) {
            return $children;
        }
        $pieces = HighlightRanges::pieces($source, $texts, $rules);
        $replace = static function (array $boxes) use (&$replace, $pieces, $sourceTexts): array {
            $result = [];
            foreach ($boxes as $box) {
                if (isset($pieces[$box])) {
                    $offset = 0;
                    $raw = $sourceTexts[$box];
                    $keywords = TextTransform::keywords($box->style['text-transform'] ?? 'none') ?? [];
                    foreach ($pieces[$box] as [$piece, $marks]) {
                        $start = $keywords ? \strlen(TextTransform::apply(substr($raw, 0, $offset), $keywords)) : $offset;
                        $offset += \strlen($piece);
                        $end = $keywords ? \strlen(TextTransform::apply(substr($raw, 0, $offset), $keywords)) : $offset;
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
                    $result[] = $box->with(children: $replace($box->children));
                }
            }

            return $result;
        };

        $children = $replace($children);
        // The closure holds itself: release it without the cycle collector
        $replace = null;

        return $children;
    }

    /**
     * @param list<Box> $children
     *
     * @return list<Box>
     */
    public function firstLine(\Dom\Element $node, array $children, array &$style, BoxBuildHostInterface $host): array
    {
        $firstLine = array_intersect_key(BoxBuilder::inputStyle($host->read('declared', $node, 'first-line')), array_flip(['color', '-webkit-text-fill-color', 'text-decoration-line', 'text-decoration-style', 'text-decoration-color', 'text-decoration-thickness']));
        if (!$firstLine) {
            return $children;
        }
        $host->impure();
        $origin = (string) ++$this->firstLineSequence;
        $style['-renderer-first-line-root'] = $origin;

        return $this->firstLineBoxes($children, $firstLine, $origin, $host->lineHeightStyle($host->read('declared', $node, 'first-letter'), $node, 'first-letter'));
    }

    /**
     * @param list<Box> $children
     *
     * @return list<Box>
     */
    public function firstLetter(array $children, array $style, bool &$done): array
    {
        $result = [];
        foreach ($children as $box) {
            if ($done || null !== $box->topLayer || \in_array($box->style['position'] ?? 'static', ['absolute', 'fixed'], true) || 'marker' === $box->pseudoElement) {
                $result[] = $box;
                continue;
            }
            if (($box->node instanceof \Dom\Text || \in_array($box->pseudoElement, ['before', 'after'], true)) && null !== $box->text && '' !== trim($box->text) && null !== $parts = InitialLetter::split($box->text)) {
                [$before,$letter,$after] = $parts;
                if ('' !== $before) {
                    $result[] = new Box($box->node, 'inline', $box->style, [], $before, null, null, $box->pseudoElement);
                }
                $result[] = new Box($box->node, null !== InitialLetter::parameters($style['initial-letter'] ?? 'normal') ? 'initial-letter' : 'inline', BoxBuilder::decorationStyle(array_replace($box->style, ['initial-letter' => 'normal'], $style), $box->style), [], $letter, null, null, 'first-letter');
                if ('' !== $after) {
                    $result[] = new Box($box->node, 'inline', $box->style, [], $after, null, null, $box->pseudoElement);
                }
                $done = true;
                continue;
            }
            if (\in_array($box->display, ['inline', 'contents'], true) && $box->children) {
                $nested = $this->firstLetter($box->children, $style, $done);
                $result[] = $box->with(children: $nested);
            } else {
                $result[] = $box;
                if (null !== $box->image || !\in_array($box->display, ['inline', 'contents'], true)) {
                    $done = true;
                }
            }
        }

        return $result;
    }

    private function firstLineBoxes(array $children, array $candidates, string $origin, array $firstLetter): array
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
            $result[] = $box->with($style, $this->firstLineBoxes($box->children, $own, $origin, $firstLetter));
        }

        return $result;
    }
}
