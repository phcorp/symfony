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

use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Form\ControlValue;
use Symfony\Component\HtmlRenderer\Form\NumericControl;
use Symfony\Component\HtmlRenderer\Form\SelectOptions;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Text\TextSelection;

/** @internal */
final class ControlBoxes
{
    /** @var \SplObjectStorage<\Dom\Element, array{body?: Box, checkmark?: Box, checked?: bool, selectionPrepared?: true, visited?: true, row?: true, rowsPrepared?: true, grouped?: true, rows?: list<Box>}>|null */
    private ?\SplObjectStorage $optionSources = null;

    /**
     * @param \SplObjectStorage<\Dom\Element, array<string, string>>   $styles
     * @param \SplObjectStorage<\Dom\Element, array<array-key, mixed>> $states
     * @param \SplObjectStorage<\Dom\Node, list<mixed>>|null           $anonymousGroups
     */
    public function __construct(private readonly \SplObjectStorage $styles, private readonly \SplObjectStorage $states, private readonly StyleResolver $resolver, private readonly GeneratedContent $generated, private readonly ?\SplObjectStorage $anonymousGroups)
    {
    }

    public function reset(): void
    {
        $this->optionSources = null;
    }

    public function noteGroup(\Dom\Node $node): void
    {
        if ($node instanceof \Dom\Element && 'optgroup' === $node->localName && Namespaces::HTML === $node->namespaceURI && 'select' === $node->parentElement?->localName && Namespaces::HTML === $node->parentElement->namespaceURI) {
            $this->optionSources ??= new \SplObjectStorage();
            $record = $this->optionSources[$node->parentElement] ?? [];
            $record['grouped'] = true;
            $this->optionSources[$node->parentElement] = $record;
        }
    }

    public function skippedStyle(\Dom\Element $node, array $style, array $state, bool $projectedContent, bool $replaced): array
    {
        if (!$projectedContent && !$replaced && \in_array($node->localName, ['input', 'textarea', 'button', 'select'], true) && !('input' === $node->localName && 'image' === strtolower($node->getAttribute('type') ?? ''))) {
            $style = self::controlStyle($node, $style, true, self::controlPreference($state));
        }
        if (!$replaced && (\in_array($node->localName, ['progress', 'meter'], true) || 'input' === $node->localName && 'range' === strtolower($node->getAttribute('type') ?? ''))) {
            $style = self::numericControlStyle($style, 'input' === $node->localName && Namespaces::HTML === $node->namespaceURI);
        }

        return $style;
    }

    public function replacedStyle(\Dom\Element $node, array $style, array $state): array
    {
        if (Namespaces::HTML === $node->namespaceURI && \in_array($node->localName, ['input', 'textarea', 'select'], true) && !\array_key_exists('width', $style) && !self::contentSizedControl($node, $style) && null !== $preferredWidth = self::controlPreference($state)) {
            $style['width'] = $preferredWidth;
        }

        return $style;
    }

    public function pickerIcon(\Dom\Element $node, array $style, BoxBuildHost $host): ?Box
    {
        if ('select' !== $node->localName || SelectOptions::isListBox($node)) {
            return null;
        }

        return $this->generated->pseudo($node, 'picker-icon', $style, $host);
    }

    public function checkmark(\Dom\Element $node, array $style, BoxBuildHost $host): void
    {
        if ('option' !== $node->localName || Namespaces::HTML !== $node->namespaceURI || !\array_key_exists('content', $this->resolver->getCascadeRecord($node)['pseudos']['checkmark']['declarations'] ?? []) || !$this->optionRow($node, $host)) {
            return;
        }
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
        if (null !== $checkmark = $this->generated->pseudo($node, 'checkmark', $style, $host, !($record['checked'] ?? false))) {
            $record['checkmark'] = $checkmark;
            $this->optionSources[$node] = $record;
        }
    }

    public function hasGroupRows(\Dom\Element $node, string $display, BoxBuildHost $host): bool
    {
        return 'optgroup' === $node->localName && Namespaces::HTML === $node->namespaceURI && 'none' !== $display && 'select' === $node->parentElement?->localName && Namespaces::HTML === $node->parentElement->namespaceURI && $this->selectRows($node->parentElement, $host);
    }

    /**
     * @param list<Box> $children
     *
     * @return list<Box>
     */
    public function groupRows(\Dom\Element $node, array $children, array $style, int $depth, BoxBuildHost $host): array
    {
        foreach ($children as $index => $child) {
            if ($child->node instanceof \Dom\Element && 'option' === $child->node->localName && $child->node->parentElement === $node && null === $child->pseudoElement) {
                $children[$index] = $this->option($child->node, $node->parentElement, $style, $depth - 1, $host);
            }
        }
        $header = array_intersect_key($style, array_flip(BoxBuilder::INHERITED_INLINE));
        $header['display'] = 'block';
        $header['min-height'] = '1lh';
        array_unshift($children, new Box($node, 'block', $header, [], $node->getAttribute('label') ?? ''));

        return $children;
    }

    /**
     * @param list<Box> $children
     *
     * @return list<Box>
     */
    public function groupedRows(\Dom\Element $node, array $children, array $style, int $depth, BoxBuildHost $host): array
    {
        if (!isset(($this->optionSources[$node] ?? [])['grouped']) || !$this->selectRows($node, $host)) {
            return $children;
        }
        $record = $this->optionSources[$node];
        foreach ($children as $index => $child) {
            if ($child->node instanceof \Dom\Element && 'option' === $child->node->localName && $child->node->parentElement === $node && null === $child->pseudoElement) {
                $children[$index] = $this->option($child->node, $node, $style, $depth, $host);
            }
        }
        $record['rows'] = $children;
        $this->optionSources[$node] = $record;

        return $children;
    }

    /**
     * @param list<Box> $children
     *
     * @return array{string, ?string, array<string, string>, list<Box>}
     */
    public function content(\Dom\Element $node, string $display, array $style, array $state, array $children, int $depth, BoxBuildHost $host): array
    {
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
            $rows = min(1000, SelectOptions::displaySize($node));
            if (!isset($style['height'])) {
                $style = self::contentSize(['height' => $rows.'lh'] + $style, 'height');
            }
            $style += ['overflow-y' => 'auto'];
            $children = $this->options($node, $style, $depth, $host);
        }

        return [$display, $text, $style, $children];
    }

    /**
     * @return array{array<string, string>, list<Box>}
     */
    public function numeric(\Dom\Element $node, array $style, array $state, BoxBuildHost $host): array
    {
        $children = [];
        $model = match ($node->localName) {
            'progress' => NumericControl::progress($node),
            'meter' => NumericControl::meter($node),
            default => NumericControl::range($node, $state['value'] ?? null),
        };
        $style = self::numericControlStyle($style, 'input' === $node->localName && Namespaces::HTML === $node->namespaceURI);
        if ('none' !== ($style['appearance'] ?? 'auto')) {
            $range = 'input' === $node->localName;
            $trackName = $range ? 'track' : 'bar';
            $track = array_replace(['position' => 'absolute', 'left' => '0', 'top' => '25%', 'width' => '100%', 'height' => '50%', 'background-color' => '#808080'], $this->generated->pseudoStyle($node, $trackName, $host));
            $fillName = $range ? 'track-fill' : 'bar-fill';
            $fill = $this->generated->pseudoStyle($node, $fillName, $host);
            $fill = array_replace(['position' => 'absolute', 'left' => '0', 'top' => '25%', 'height' => '50%', 'width' => ($model['fraction'] * 100).'%', 'background-color' => $fill['color'] ?? $style['color'] ?? '#000000'], $fill);
            foreach ([$trackName => $track, $fillName => $fill] as $part => $partStyle) {
                if ('none' !== ($partStyle['display'] ?? 'block')) {
                    $children[] = new Box($node, 'block', $partStyle, [], null, null, null, $part);
                }
            }
            if ($range) {
                $thumb = array_replace(['position' => 'absolute', 'left' => ($model['fraction'] * 100).'%', 'top' => '0', 'width' => '1em', 'height' => '1em', 'transform' => 'translateX(-50%)', 'background-color' => $style['color'] ?? '#000000'], $this->generated->pseudoStyle($node, 'thumb', $host));
                if ('none' !== ($thumb['display'] ?? 'block')) {
                    $children[] = isset($thumb['content']) ? ($this->generated->generated($node, 'thumb', $thumb + ['display' => 'block'], $this->generated->parts($node, $thumb)) ?? new Box($node, 'block', $thumb, [], null, null, null, 'thumb')) : new Box($node, 'block', $thumb, [], null, null, null, 'thumb');
                }
            }
        }
        if ($children) {
            $partStyle = array_replace(array_intersect_key($style, array_flip([...BoxBuilder::INHERITED_INLINE, 'writing-mode'])), ['position' => 'absolute', 'left' => '0', 'right' => '0', 'top' => '0', 'bottom' => '0']);
            $children = [new Box(null, 'block', $partStyle, $children, null, null, null, 'numeric-content')];
        }

        return [$style, $children];
    }

    /**
     * @param list<Box> $children
     *
     * @return list<Box>
     */
    public function valueBoxes(\Dom\Element $node, array &$style, array $state, string $text, ?TextSelection $selection, array $children, int $before, BoxBuildHost $host): array
    {
        $textStyle = array_intersect_key($style, array_flip(['color-scheme', 'text-shadow', 'color', 'font-family', 'font-size', 'font-weight', 'font-style', 'font-variant-caps', 'font-variant-numeric', 'font-variant-position', 'line-height', 'white-space', 'white-space-collapse', 'tab-size', 'letter-spacing', 'word-spacing', 'text-align', 'text-align-last', 'text-justify', 'word-break', 'overflow-wrap', 'hyphens', 'hyphenate-character', 'hyphenate-limit-chars', 'text-decoration-line', 'text-decoration-style', 'text-decoration-color', 'text-decoration-thickness', '-webkit-text-fill-color', 'visibility', 'pointer-events', 'direction']));
        if (\in_array($textStyle['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true) && false !== strpbrk($text, "\t\r\n") || 'pre-line' === ($textStyle['white-space'] ?? '') && str_contains($text, "\t") && false !== strpbrk($text, "\r\n")) {
            $textStyle['-renderer-preserved-breaks'] = $style['-renderer-preserved-breaks'] = '1';
        }
        $placeholder = null;
        $placeholderStyle = [];
        if ('' === $text && $node->hasAttribute('placeholder') && ControlValue::supportsPlaceholder($node)) {
            $placeholderStyle = BoxBuilder::decorationStyle(array_replace($textStyle, $this->generated->pseudoStyle($node, 'placeholder', $host)), $textStyle);
            if ('none' !== ($placeholderStyle['display'] ?? 'inline')) {
                $placeholder = $node->getAttribute('placeholder') ?? '';
                if ('input' === $node->localName && Namespaces::HTML === $node->namespaceURI) {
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
        array_splice($children, $before, 0, [new Box($node, $valueDisplay, $valueStyle, [], $text, null, $selection)]);
        if ('input' === $node->localName && isset($state['completion']) && \is_string($state['completion']) && '' !== $state['completion']) {
            $suggestionStyle = BoxBuilder::decorationStyle(array_replace($textStyle, $this->generated->pseudoStyle($node, 'suggestion', $host)), $textStyle);
            if ('none' !== ($suggestionStyle['display'] ?? 'inline')) {
                array_splice($children, $before + 1, 0, [new Box($node, 'inline', $suggestionStyle, [], $state['completion'], null, null, 'suggestion')]);
            }
        }

        if (null !== $placeholder) {
            array_splice($children, $before + 1, 0, [new Box($node, 'inline', $placeholderStyle, [], $placeholder, null, null, 'placeholder')]);
        }

        return $children;
    }

    public function picker(\Dom\Element $node, array $style, array $state, int $depth, BoxBuildHost $host): ?Box
    {
        $pickerStyle = array_replace(['display' => 'block', 'position' => 'fixed', 'left' => '0', 'top' => '0', 'box-sizing' => 'border-box', 'width' => 'max-content', 'min-width' => '100%', 'max-height' => '50vh', 'overflow-y' => 'auto', 'border-width' => '1px', 'border-style' => 'solid', 'border-color' => $style['color'] ?? '#000000'], $this->generated->pseudoStyle($node, 'picker', $host));
        if ('input' === $node->localName) {
            $pickerStyle += ['background-color' => 'Canvas', 'color' => 'CanvasText'];
        }
        unset($pickerStyle['--html-scroll-y']);
        if (isset($state['picker-scroll-y']) && \is_float($state['picker-scroll-y']) && is_finite($state['picker-scroll-y'])) {
            $pickerStyle['--html-scroll-y'] = (string) max(0.0, $state['picker-scroll-y']);
        }
        if ('none' === ($pickerStyle['display'] ?? 'block')) {
            return null;
        }
        $options = [];
        if ('input' === $node->localName) {
            $suggestionStyle = array_replace(array_intersect_key($style, array_flip(BoxBuilder::INHERITED_INLINE)), ['display' => 'block', 'white-space' => 'nowrap', 'color' => 'CanvasText'], $this->generated->pseudoStyle($node, 'suggestion', $host));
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
            $options = $this->options($node, $style, $depth, $host);
        }

        return new Box($node, 'block', $pickerStyle, $options, null, null, null, 'picker', $state['picker-layer']);
    }

    public function rememberOptionBody(\Dom\Node $node, string $display, Box $box): void
    {
        if ($node instanceof \Dom\Element && 'option' === $node->localName && Namespaces::HTML === $node->namespaceURI && 'none' !== $display && !$node->hasAttribute('label') && null !== $node->firstElementChild) {
            $this->optionSources ??= new \SplObjectStorage();
            $record = $this->optionSources[$node] ?? [];
            $record['body'] = $box;
            $this->optionSources[$node] = $record;
        }
    }

    private static function contentSizedControl(\Dom\Element $node, array $style): bool
    {
        return Namespaces::HTML === $node->namespaceURI && \in_array($node->localName, ['input', 'textarea'], true) && 'content' === strtolower(trim($style['field-sizing'] ?? 'fixed'));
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
        $defaults = ['border-width' => '1px', 'border-style' => 'solid', 'border-color' => 'currentColor', 'padding' => '2px', 'min-height' => 'input' === $node->localName && 'range' === $type && Namespaces::HTML === $node->namespaceURI && 'horizontal-tb' === ($style['writing-mode'] ?? 'horizontal-tb') ? '0' : '1lh'];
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
                $rows = ControlValue::positiveInteger($node->getAttribute('rows')) ?? 2;
                $defaults += ['height' => $rows.'lh'];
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
                    $rows = min(1000, SelectOptions::displaySize($node));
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
        if (\in_array($node->localName, ['input', 'textarea', 'select'], true) && !\in_array($type, ['checkbox', 'radio', 'button', 'submit', 'reset', 'image', 'range'], true)) {
            // A width that the host prefers is the one of the whole control
            foreach (null === $preferredWidth ? ['width', 'height', 'min-height'] : ['height', 'min-height'] as $property) {
                if (isset($defaults[$property]) && (!isset($style[$property]) || $style[$property] !== $result[$property])) {
                    $result = self::contentSize($result, $property);
                }
            }
        }

        return $result;
    }

    /**
     * Marks a default size as one of the content of a control, that box-sizing does not change.
     *
     * @param array<string, string> $style
     *
     * @return array<string, string>
     */
    private static function contentSize(array $style, string $property): array
    {
        if ('border-box' === ($style['box-sizing'] ?? '')) {
            $style['-renderer-content-sizes'] = ltrim(($style['-renderer-content-sizes'] ?? '').' '.$property);
        }

        return $style;
    }

    private static function numericControlStyle(array $style, bool $range): array
    {
        return array_replace(['width' => '10em', 'height' => $range && 'horizontal-tb' === ($style['writing-mode'] ?? 'horizontal-tb') ? 'auto' : '1em', 'position' => 'relative'], $style);
    }

    private function selectRows(\Dom\Element $select, BoxBuildHost $host): bool
    {
        $state = $this->states[$select] ?? [];
        $displayed = 'none' !== (($this->styles[$select] ?? [])['display'] ?? 'block') && !isset($this->anonymousGroups[$select]);
        $open = ($state['picker-open'] ?? false) && isset($state['picker-layer']) && \is_int($state['picker-layer']);

        return $displayed && (SelectOptions::isListBox($select) || $open && 'none' !== ($this->generated->pseudoStyle($select, 'picker', $host)['display'] ?? 'block'));
    }

    /** @return \Generator<int, \Dom\Element> */
    private function paintOptions(\Dom\Element $select): \Generator
    {
        if (Namespaces::HTML !== $select->namespaceURI) {
            return;
        }
        $node = $select->firstElementChild;
        while (null !== $node && $select->contains($node)) {
            $option = null;
            $descend = false;
            if (Namespaces::HTML === $node->namespaceURI && 'none' !== (($this->styles[$node] ?? [])['display'] ?? 'block') && 'select' !== $node->localName) {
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

    private function optionRow(\Dom\Element $option, BoxBuildHost $host): bool
    {
        $select = $option->closest('select');
        if (null === $select || Namespaces::HTML !== $select->namespaceURI) {
            return false;
        }
        $this->optionSources ??= new \SplObjectStorage();
        $record = $this->optionSources[$select] ?? [];
        if (!isset($record['rowsPrepared'])) {
            $record['rowsPrepared'] = true;
            if ($this->selectRows($select, $host)) {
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

    /** @return list<Box> */
    private function options(\Dom\Element $select, array $inherited, int $depth, BoxBuildHost $host): array
    {
        if (null !== $rows = ($this->optionSources[$select] ?? [])['rows'] ?? null) {
            return $rows;
        }
        $options = [];
        foreach ($this->paintOptions($select) as $option) {
            if ('none' !== (($this->styles[$option] ?? [])['display'] ?? 'block')) {
                $options[] = $this->option($option, $select, $inherited, $depth, $host);
            }
        }

        return $options;
    }

    private function option(\Dom\Element $option, \Dom\Element $select, array $inherited, int $depth, BoxBuildHost $host): Box
    {
        $style = $this->styles[$option] ?? [];
        $native = Namespaces::HTML === $option->namespaceURI;
        $rich = $native && !$option->hasAttribute('label') && null !== $option->firstElementChild;
        $authored = $native && \array_key_exists('content', $this->resolver->getCascadeRecord($option)['pseudos']['checkmark']['declarations'] ?? []);
        $record = $this->optionSources[$option] ?? null;
        if ($rich && !isset($record['body']) || $authored && !isset($record['visited'])) {
            $optionDepth = $depth + 1;
            for ($parent = $option->parentElement; null !== $parent && $parent !== $select; $parent = $parent->parentElement) {
                ++$optionDepth;
            }
            $source = $host->buildOption($option, $inherited, $optionDepth);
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
}
