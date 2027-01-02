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

use Symfony\Component\HtmlRenderer\Css\Length;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Form\ConstraintValidator;
use Symfony\Component\HtmlRenderer\Form\ControlState;
use Symfony\Component\HtmlRenderer\Form\ControlValue;
use Symfony\Component\HtmlRenderer\Form\NumericControl;
use Symfony\Component\HtmlRenderer\Form\SelectOptions;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Text\TextSelection;
use Symfony\Component\HtmlRenderer\Text\TextTransform;

/**
 * @internal
 */
final class ControlBoxes
{
    // The families named first whose average character width Chrome distrusts, its kFontFamiliesWithInvalidCharWidth
    private const INVALID_AVERAGE_FAMILIES = [
        'american typewriter', 'arial hebrew', 'chalkboard', 'cochin', 'corsiva hebrew', 'courier', 'euphemia ucas', 'geneva', 'gill sans', 'hei', 'helvetica', 'hoefler text',
        'inaimathi', 'kai', 'lucida grande', 'marker felt', 'monaco', 'mshtakan', 'new peninim mt', 'osaka', 'raanana', 'stheiti', 'symbol', 'times', 'apple braille',
        'apple ligothic', 'apple lisung', 'apple symbols', 'applegothic', 'applemyungjo', '#gungseo', '#headlinea', '#pcmyungjo', '#pilgi',
    ];

    // The most characters of a field whose zeros are measured as one run, see fieldCharacter()
    private const MEASURED_ZEROS = 1000;
    // The properties of the defaults of controlStyle() whose author declarations take them away
    private const AUTHORED_EDGES = [
        'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
        'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style', 'border-top-color', 'border-right-color', 'border-bottom-color',
        'border-left-color', 'min-height',
    ];
    private const AUTHORED_SIZES = [...self::AUTHORED_EDGES, 'width', 'height'];
    // The properties whose author declarations take the native look of a button-like input away
    private const NATIVE_BUTTON_LOOK = [
        'background-color', 'background-image', 'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width', 'border-top-style',
        'border-right-style', 'border-bottom-style', 'border-left-style', 'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color',
        'border-top-left-radius', 'border-top-right-radius', 'border-bottom-right-radius', 'border-bottom-left-radius',
    ];

    /** @var \SplObjectStorage<\Dom\Element, array{body?: Box, checkmark?: Box, checked?: bool, selectionPrepared?: true, visited?: true, row?: true, rowsPrepared?: true, grouped?: true, rows?: list<Box>}>|null */
    private ?\SplObjectStorage $optionSources = null;

    /**
     * @param \SplObjectStorage<\Dom\Element, array<string, string>>   $styles
     * @param \SplObjectStorage<\Dom\Element, array<array-key, mixed>> $states
     * @param \SplObjectStorage<\Dom\Node, list<mixed>>|null           $anonymousGroups
     */
    public function __construct(private readonly \SplObjectStorage $styles, private readonly \SplObjectStorage $states, private readonly StyleResolver $resolver, private readonly GeneratedContent $generated, private readonly ?\SplObjectStorage $anonymousGroups, private readonly float $resolution = 1.0)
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

    /**
     * Like Chrome, a list box shows as many rows as its size, has no padding of its own and sits on the bottom of the text of its line.
     *
     * @param array<string, string> $style
     *
     * @return array<string, string>
     */
    private function listBoxStyle(\Dom\Element $node, array $style, BoxBuildHostInterface $host): array
    {
        $style['-renderer-list-box-rows'] = (string) min(1000, SelectOptions::displaySize($node));
        // The paddings a stylesheet gives a drop-down, that its label width marks, are none of a list box
        if (isset($style['--html-option-label-width'])) {
            unset($style['--html-option-label-width']);
            foreach (['padding-top', 'padding-right', 'padding-bottom', 'padding-left'] as $padding) {
                if (!$host->read('author', $node, $padding)) {
                    $style[$padding] = '0px';
                }
            }
        }
        $style += ['overflow-y' => 'auto'];
        if (isset($style['--html-list-box-item-extra']) && !$host->read('author', $node, 'vertical-align')) {
            $style['vertical-align'] = 'text-bottom';
        }
        // nor the minimum height of a control: its rows size it, and nothing under size containment
        if (isset($style['--html-list-box-item-extra']) && !$host->read('author', $node, 'min-height')) {
            unset($style['min-height']);
        }

        return $style;
    }

    public function skippedStyle(\Dom\Element $node, array $style, array $state, bool $projectedContent, bool $replaced, BoxBuildHostInterface $host): array
    {
        if (!$projectedContent && !$replaced && \in_array($node->localName, ['input', 'textarea', 'button', 'select'], true) && !('input' === $node->localName && 'image' === strtolower($node->getAttribute('type') ?? ''))) {
            $style = self::controlStyle($node, $style, true, self::controlPreference($state), $this->resolver->measureText(...), $this->resolver->measureGlyphAdvance(...), $this->resolver->hasHtmlUserAgent() ? $host : null, $this->resolution, \is_string($state['value'] ?? null) ? $state['value'] : null);
            // Its options skipped, a list box shows rows of the default height
            if ('select' === $node->localName && isset($style['--html-list-box-item-extra']) && SelectOptions::isListBox($node)) {
                $style = $this->listBoxStyle($node, $style, $host) + ['-renderer-list-box-default' => '1'];
            }
        }
        if (!$replaced && (\in_array($node->localName, ['progress', 'meter'], true) || 'input' === $node->localName && 'range' === strtolower($node->getAttribute('type') ?? ''))) {
            $style = self::numericControlStyle($style, 'input' === $node->localName && Namespaces::HTML === $node->namespaceURI, \in_array($node->localName, ['progress', 'meter'], true) && $this->resolver->hasHtmlUserAgent());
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

    public function pickerIcon(\Dom\Element $node, array $style, BoxBuildHostInterface $host): ?Box
    {
        if ('select' !== $node->localName || SelectOptions::isListBox($node)) {
            return null;
        }

        return $this->generated->pseudo($node, 'picker-icon', $style, $host);
    }

    public function checkmark(\Dom\Element $node, array $style, BoxBuildHostInterface $host): void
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

    public function hasGroupRows(\Dom\Element $node, string $display, BoxBuildHostInterface $host): bool
    {
        return 'optgroup' === $node->localName && Namespaces::HTML === $node->namespaceURI && 'none' !== $display && 'select' === $node->parentElement?->localName && Namespaces::HTML === $node->parentElement->namespaceURI && $this->selectRows($node->parentElement, $host);
    }

    /**
     * @param list<Box> $children
     *
     * @return list<Box>
     */
    public function groupRows(\Dom\Element $node, array $children, array $style, int $depth, BoxBuildHostInterface $host): array
    {
        foreach ($children as $index => $child) {
            if ($child->node instanceof \Dom\Element && 'option' === $child->node->localName && $child->node->parentElement === $node && null === $child->pseudoElement) {
                $children[$index] = $this->option($child->node, $node->parentElement, $style, $depth - 1, $host);
            }
        }
        $header = array_intersect_key($style, array_flip(BoxBuilder::INHERITED_INLINE));
        $header['display'] = 'block';
        $header['min-height'] = '1lh';
        if (isset($style['--html-list-box-item-extra'])) {
            // Like Chrome, the label of a group is a row like its options
            $header = array_replace($header, ['line-height' => 'normal', 'min-height' => 'round(down, 1.2em + 0.00002px, 0.015625px)', 'padding' => '0 2px '.$style['--html-list-box-item-extra'], 'white-space' => 'nowrap']);
        }
        array_unshift($children, new Box($node, 'block', $header, [], $node->getAttribute('label') ?? ''));

        return $children;
    }

    /**
     * @param list<Box> $children
     *
     * @return list<Box>
     */
    public function groupedRows(\Dom\Element $node, array $children, array $style, int $depth, BoxBuildHostInterface $host): array
    {
        if (!isset(($this->optionSources[$node] ?? [])['grouped']) || !$this->selectRows($node, $host)) {
            return $children;
        }
        $optionSources = $this->optionSources ??= new \SplObjectStorage();
        $record = $optionSources[$node];
        foreach ($children as $index => $child) {
            if ($child->node instanceof \Dom\Element && 'option' === $child->node->localName && $child->node->parentElement === $node && null === $child->pseudoElement) {
                $children[$index] = $this->option($child->node, $node, $style, $depth, $host);
            }
        }
        $record['rows'] = $children;
        $optionSources[$node] = $record;

        return $children;
    }

    /**
     * @param list<Box> $children
     *
     * @return array{string, ?string, array<string, string>, list<Box>}
     */
    public function content(\Dom\Element $node, string $display, array $style, array $state, array $children, int $depth, BoxBuildHostInterface $host): array
    {
        $text = 'button' === $node->localName ? null : ($style['--html-control-value'] ?? ControlValue::displayLabel($node) ?? ControlValue::initial($node));
        $type = strtolower($node->getAttribute('type') ?? 'text');
        if ('input' === $node->localName && 'hidden' === $type) {
            $display = 'none';
        }
        if ('input' === $node->localName && \in_array($type, ['checkbox', 'radio'], true)) {
            // Without its native look, an inline one is an empty inline box, see BoxBuilder
            $text = 'none' === ($style['appearance'] ?? 'auto') ? ('inline' === $display ? null : '') : (('1' === ($style['--html-control-checked'] ?? ($node->hasAttribute('checked') ? '1' : '0'))) ? ('checkbox' === $type ? '✓' : '●') : '');
            // and, like Chrome's, without the border of its native look, which only an author border gives back
            if ('none' === ($style['appearance'] ?? 'auto') && $this->resolver->hasHtmlUserAgent()) {
                $authored = $host->read('authored', $node, ['border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style']);
                foreach (['top', 'right', 'bottom', 'left'] as $edge) {
                    if (!\in_array('border-'.$edge.'-style', $authored, true)) {
                        $style['border-'.$edge.'-style'] = 'none';
                        $style['border-'.$edge.'-width'] = '0';
                    }
                }
            }
        }
        if ('select' === $node->localName) {
            $labels = $state['selection-labels'] ?? \array_map(SelectOptions::label(...), SelectOptions::selected($node));
            $text = implode("\n", $labels);
            if (1 !== \count($labels) && $node->hasAttribute('multiple') && !SelectOptions::isListBox($node)) {
                $text = SelectOptions::countLabel(\count($labels));
            }
            // Like Chrome, a drop-down's normal line is as tall as its font's ascent and descent, and its native
            // appearance keeps that line whatever line-height says
            if (!SelectOptions::isListBox($node) && ('none' !== ($style['appearance'] ?? 'auto') || $host->read('line-height', $node, null))) {
                $style['line-height'] = '-renderer-font-extent';
            }
            // With it, like Chrome's, it keeps the room of its arrow and around its label that the HTML user agent style sheet
            // gives as paddings past an author padding
            if (!SelectOptions::isListBox($node) && 'none' !== ($style['appearance'] ?? 'auto') && isset($style['--html-option-label-width']) && 'horizontal-tb' === ($style['writing-mode'] ?? 'horizontal-tb')) {
                $rtl = 'rtl' === ($style['direction'] ?? 'ltr');
                $authored = $host->read('authored', $node, ['padding-top', 'padding-right', 'padding-bottom', 'padding-left']);
                foreach (['padding-top' => '1px', 'padding-right' => $rtl ? '4px' : '12px', 'padding-bottom' => '1px', 'padding-left' => $rtl ? '12px' : '4px'] as $padding => $room) {
                    if (isset($style[$padding]) && \in_array($padding, $authored, true)) {
                        $style[$padding] = 'calc('.$style[$padding].' + '.$room.')';
                    }
                }
            }
            // Without its native appearance, a drop-down loses the room of its arrow, which only an author padding gives back
            if (!SelectOptions::isListBox($node) && 'none' === ($style['appearance'] ?? 'auto')) {
                foreach (['padding-top', 'padding-right', 'padding-bottom', 'padding-left'] as $padding) {
                    if (!$host->read('author', $node, $padding)) {
                        $style[$padding] = '0px';
                    }
                }
            }
        } elseif ('textarea' !== $node->localName && 'password' === $type) {
            $text = str_repeat('•', preg_match_all('/\X/u', $text));
        }
        if ('input' === $node->localName && 'color' === $type && $this->resolver->hasHtmlUserAgent()) {
            // Like Chrome, the block paddings of the swatch wrapper of a color well, 4px in the user agent style sheet, set its
            // baseline, a percentage of the width of the content box of the well; a padding in a unit this does not resolve
            // keeps that of the user agent
            $wrapper = $this->generated->pseudoStyle($node, '-webkit-color-swatch-wrapper', $host);
            $fontSize = (float) ($wrapper['font-size'] ?? 16);
            // whose style, when the wrapper has one, leaves out a padding that is initial, unset or an invalid variable: 0
            $computed = $host->read('pseudo', $node, '-webkit-color-swatch-wrapper');
            $insets = [];
            foreach (['padding-top', 'padding-bottom'] as $padding) {
                $value = trim($wrapper[$padding] ?? ($computed ? '0' : '4px'));
                if (preg_match('/^(\d+\.?\d*|\.\d+)%$/', $value, $m)) {
                    $insets[] = $m[1].'%';
                    continue;
                }
                $inset = Length::evaluate($value, static fn (string $token): ?float => preg_match('/^([+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)(px|em|pt|pc|in|cm|mm|q)?$/i', $token, $m)
                    ? ('em' === strtolower($m[2] ?? '') ? (float) $m[1] * $fontSize : Length::absolute((float) $m[1], strtolower($m[2] ?? 'px')))
                    : null, null, 'length');
                $insets[] = \sprintf('%.17H', null !== $inset && is_finite($inset) ? max(0.0, $inset) : 4.0);
            }
            $style['-renderer-swatch-insets'] = implode(' ', $insets);
        }
        $style = self::controlStyle($node, $style, false, self::controlPreference($state), $this->resolver->measureText(...), $this->resolver->measureGlyphAdvance(...), $this->resolver->hasHtmlUserAgent() ? $host : null, $this->resolution, \is_string($state['value'] ?? null) ? $state['value'] : null);
        if ('button' !== $node->localName) {
            $children = [];
        }
        if ('select' === $node->localName && SelectOptions::isListBox($node)) {
            $text = null;
            $style = $this->listBoxStyle($node, $style, $host);
            $children = $this->options($node, $style, $depth, $host);
            if (!$children || $this->hidesListItem($node)) {
                $style['-renderer-list-box-default'] = '1';
            }
        }

        return [$display, $text, $style, $children];
    }

    /**
     * @return array{array<string, string>, list<Box>}
     */
    public function numeric(\Dom\Element $node, array $style, array $state, BoxBuildHostInterface $host): array
    {
        $children = [];
        $model = match ($node->localName) {
            'progress' => NumericControl::progress($node),
            'meter' => NumericControl::meter($node),
            default => NumericControl::range($node, $state['value'] ?? null),
        };
        $style = self::numericControlStyle($style, 'input' === $node->localName && Namespaces::HTML === $node->namespaceURI, \in_array($node->localName, ['progress', 'meter'], true) && $this->resolver->hasHtmlUserAgent());
        $styled = 'input' !== $node->localName && $this->resolver->hasHtmlUserAgent();
        if ($styled && 'none' === ($style['appearance'] ?? 'auto')) {
            // Like Chrome's, one without its native look keeps the bars of its user agent style sheet, blocks as large as it
            // is: a gray bar with a green value, none when it is indeterminate, and the gradients of a meter, by the region of
            // its value. An inline one, as under all: unset, is then an inline box split around them, empty
            $value = match ($model['region'] ?? null) {
                null => ($model['indeterminate'] ?? false) ? null : ['background-color' => '#008000'],
                'optimum' => ['background-image' => 'linear-gradient(#ad7, #cea 20%, #7a3 45%, #7a3 55%)'],
                'suboptimum' => ['background-image' => 'linear-gradient(#fe7, #ffc 20%, #db3 45%, #db3 55%)'],
                default => ['background-image' => 'linear-gradient(#f77, #fcc 20%, #d44 45%, #d44 55%)'],
            };
            $bar = array_replace(['width' => '100%', 'height' => '100%', 'box-sizing' => 'border-box'], 'progress' === $node->localName ? ['background-color' => '#808080'] : ['background-image' => 'linear-gradient(#ddd, #eee 20%, #ccc 45%, #ccc 55%)'], $this->generated->pseudoStyle($node, 'bar', $host));
            $fill = null === $value ? null : array_replace(['width' => ($model['fraction'] * 100).'%', 'height' => '100%', 'box-sizing' => 'border-box'] + $value, $this->generated->pseudoStyle($node, 'bar-fill', $host));
            $fill = null === $fill || 'none' === ($fill['display'] ?? 'block') ? [] : [new Box($node, 'block', $fill, [], null, null, null, 'bar-fill')];

            return [$style, 'none' === ($bar['display'] ?? 'block') ? [] : [new Box($node, 'block', $bar, $fill, null, null, null, 'bar')]];
        }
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
    public function valueBoxes(\Dom\Element $node, array &$style, array $state, string $text, ?TextSelection $selection, array $children, int $before, BoxBuildHostInterface $host): array
    {
        // With the HTML user agent style sheet, a date or time input that is not being edited shows its value, or its
        // placeholders, as its fields do. While it has a selection, focused or edited, it shows its raw editable text, which
        // the editor, hit testing and selections work on: the field-by-field editing of Chrome's is not emulated.
        if (null === $selection && 'input' === $node->localName && Namespaces::HTML === $node->namespaceURI && $this->resolver->hasHtmlUserAgent()
            && null !== $shown = ControlValue::temporalDisplay($node, strtolower($node->getAttribute('type') ?? ''), $text)) {
            $text = $shown;
        }
        $textStyle = array_intersect_key($style, array_flip([
            'color-scheme',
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
            'text-justify',
            'word-break',
            'line-break',
            'overflow-wrap',
            'hyphens',
            'hyphenate-character',
            'hyphenate-limit-chars',
            'text-decoration-line',
            'text-decoration-style',
            'text-decoration-color',
            'text-decoration-thickness',
            '-webkit-text-fill-color',
            'visibility',
            'pointer-events',
            'direction',
        ]));
        if (\in_array($textStyle['white-space'] ?? 'normal', ['pre', 'pre-wrap', 'break-spaces'], true) && false !== strpbrk($text, "\t\r\n") || 'pre-line' === ($textStyle['white-space'] ?? '') && str_contains($text, "\t") && false !== strpbrk($text, "\r\n")) {
            $textStyle['-renderer-preserved-breaks'] = $style['-renderer-preserved-breaks'] = '1';
        }
        $placeholder = null;
        $placeholderStyle = [];
        // Like Chrome, a file input shows its button, then that no file is chosen, and no placeholder
        $fileSelector = 'input' === $node->localName && isset($style['--html-file-selector-button']) && 'file' === strtolower($node->getAttribute('type') ?? '');
        if ('' === $text && !$fileSelector && $node->hasAttribute('placeholder') && ControlValue::supportsPlaceholder($node)) {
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
            // Like Chrome, a dropdown is as wide as the widest of its options, hidden and disabled ones too, those of a group
            // indented by four spaces, and one with multiple options as the count of all its options selected, in its
            // text-transform
            $valueDisplay = 'inline-block';
            $options = iterator_to_array($node->querySelectorAll('option'), false);
            $labels = \array_map(static fn (\Dom\Element $option): string => (null !== ($group = $option->parentElement?->closest('optgroup')) && $node->contains($group) ? '    ' : '').SelectOptions::label($option), $options);
            if ($node->hasAttribute('multiple')) {
                $labels[] = SelectOptions::countLabel(\count($options));
            }
            $transform = TextTransform::keywords($style['text-transform'] ?? 'none') ?? [];
            $labels = $transform ? \array_map(static fn (string $label): string => TextTransform::apply($label, $transform), $labels) : $labels;
            $valueStyle['-renderer-option-labels'] = json_encode($labels, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
            if (isset($style['--html-option-label-width'])) {
                $valueStyle['--html-option-label-width'] = $style['--html-option-label-width'];
            }
        }
        array_splice($children, $before, 0, [new Box($node, $valueDisplay, $valueStyle, [], $text, null, $selection)]);
        if ($fileSelector) {
            $buttonStyle = array_replace(array_intersect_key($textStyle, array_flip(BoxBuilder::INHERITED_INLINE)), ['line-height' => 'normal', 'white-space' => 'pre', 'margin-inline-end' => '4px', 'padding' => '1px 6px', 'border-width' => '2px', 'border-style' => 'outset', 'border-color' => 'ButtonBorder', 'background-color' => 'ButtonFace', 'color' => 'ButtonText', 'text-align' => 'center']);
            array_splice($children, $before, 0, [new Box($node, 'inline-block', $buttonStyle, [], 'Choose File', null, null, 'file-selector-button'), new Box($node, 'inline', $textStyle, [], 'No file chosen', null, null, 'file-label')]);
        }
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

    public function picker(\Dom\Element $node, array $style, array $state, int $depth, BoxBuildHostInterface $host): ?Box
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

    /**
     * @param \Closure(string, array<string, string>): TextMetrics $measure
     * @param \Closure(string, array<string, string>): float       $advance
     */
    private static function controlStyle(\Dom\Element $node, array $style, bool $skipped, ?string $preferredWidth, \Closure $measure, \Closure $advance, ?BoxBuildHostInterface $host, float $resolution = 1.0, ?string $value = null): array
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
            if (!$content && null !== $host && 'input' === $node->localName && null === $preferredWidth && null !== $temporal = self::temporalSize($node, $type, $style, $measure, $resolution, $value)) {
                $defaults += ['width' => $temporal[0], 'height' => $temporal[1]];
            } elseif (!$content && 'select' !== $node->localName) {
                // A color is edited as its seven characters, #rrggbb
                $characters = 'input' === $node->localName && 'color' === $type ? 7 : ControlValue::preferredCharacters($node);
                // A user agent stylesheet may have a field sized by its average character like Chrome, and a textarea also
                // by an extra room, its scrollbar; its font is measured only for a width that the field takes
                $width = null;
                if (isset($style['--html-field-character']) && null === $preferredWidth && ($skipped || 'auto' === strtolower(trim($style['width'] ?? 'auto')))) {
                    [$fieldAdvance, $extra] = self::fieldCharacter($node, $style, $measure, $advance, $characters ?? 20);
                    $width = ceil(($characters ?? 20) * $fieldAdvance + $extra).'px';
                    if ('textarea' === $node->localName) {
                        $width = 'calc('.$width.' + '.($style['--html-field-extra'] ?? '0px').')';
                    }
                }
                $defaults += ['width' => $preferredWidth ?? $width ?? (null !== $characters ? $characters.'ch' : '20ch')];
            }
        }
        if ('textarea' === $node->localName) {
            $defaults += ['white-space' => 'pre-wrap'];
            if (!$content) {
                $rows = ControlValue::positiveInteger($node->getAttribute('rows')) ?? 2;
                $defaults += ['height' => $rows.'lh'];
            }
        } elseif ('select' === $node->localName && SelectOptions::isListBox($node)) {
            $defaults += ['white-space' => 'pre-wrap'];
        }
        if ('none' === ($style['appearance'] ?? 'auto') && \in_array($type, ['checkbox', 'radio'], true)) {
            unset($defaults['border-width'], $defaults['border-style'], $defaults['border-color'], $defaults['padding']);
            // With the HTML user agent style sheet, like Chrome's, it has no size of its own either
            if (null !== $host) {
                unset($defaults['width'], $defaults['height']);
            }
        }
        // With the HTML user agent style sheet (the host is given then), a checkbox or a radio button with its native look is
        // 13px wide and high like Chrome's, on each axis whose size is auto
        $native = null !== $host && \in_array($type, ['checkbox', 'radio'], true) && 'input' === $node->localName && 'none' !== ($style['appearance'] ?? 'auto');
        if ($native) {
            $defaults['width'] = $defaults['height'] = '13px';
        }
        // and like Chrome's, whose user agent style sheet and native look give them, the border, padding and minimum height
        // of a control, and the size of a checkbox without its native look, are none of a control whose author declares
        // them, also as their initial values, as all: unset does
        // An intrinsic size keyword gives a control the height and minimum height that auto does, like Chrome, but not
        // an automatic size, which a flex or grid container or the insets of a positioned box would stretch
        $intrinsicHeight = null !== $host && \in_array($keyword = strtolower(trim($style['height'] ?? 'auto')), ['min-content', 'max-content', 'fit-content'], true) ? $keyword : null;
        if (null !== $intrinsicHeight) {
            $style['height'] = 'auto';
        }
        $authored = null === $host ? [] : $host->read('authored', $node, !$native && isset($defaults['width'], $defaults['height']) && \in_array($type, ['checkbox', 'radio'], true) ? self::AUTHORED_SIZES : self::AUTHORED_EDGES);
        foreach ($authored ? ['padding' => 'padding-%s', 'border-width' => 'border-%s-width', 'border-style' => 'border-%s-style', 'border-color' => 'border-%s-color'] : [] as $shorthand => $longhand) {
            $edges = array_filter(['top', 'right', 'bottom', 'left'], static fn (string $edge): bool => !\in_array(\sprintf($longhand, $edge), $authored, true));
            if (isset($defaults[$shorthand]) && 4 !== \count($edges)) {
                foreach ($edges as $edge) {
                    $defaults[\sprintf($longhand, $edge)] = $defaults[$shorthand];
                }
                unset($defaults[$shorthand]);
            }
        }
        foreach (array_diff(array_intersect($authored, ['min-height', 'width', 'height']), null !== $intrinsicHeight ? ['height'] : []) as $property) {
            unset($defaults[$property]);
        }
        // nor has a control of a height that an author declares a minimum height, unless that height is a percentage, which
        // may be automatic
        if (null !== $host && $host->read('authored', $node, ['height']) && 'auto' !== strtolower(trim($style['height'] ?? 'auto')) && !str_contains($style['height'] ?? '', '%')) {
            unset($defaults['min-height']);
        }
        // and like Chrome's, a button-like input has no minimum height, and one without a label keeps the room of its
        // empty line as the height of its content
        $buttonInput = null !== $host && 'input' === $node->localName && \in_array($type, ['submit', 'reset', 'button'], true);
        if ($buttonInput) {
            unset($defaults['min-height']);
            // whose native look, which an author background or border takes away, lays its label out on a normal line
            if ('none' !== ($style['appearance'] ?? 'auto') && !$host->read('authored', $node, self::NATIVE_BUTTON_LOOK)) {
                $style['line-height'] = 'normal';
            }
            if ('' === ($style['--html-control-value'] ?? ControlValue::displayLabel($node))) {
                $defaults['height'] = '1lh';
            }
        }
        if ($skipped) {
            if ('button' === $node->localName || 'input' === $node->localName && \in_array($type, ['submit', 'reset', 'button'], true)) {
                unset($defaults['min-height']);
            } elseif ('input' === $node->localName && !\in_array($type, ['checkbox', 'radio'], true)) {
                $defaults += ['height' => '1lh'];
            } elseif ('select' === $node->localName) {
                unset($defaults['width']);
                if (SelectOptions::isListBox($node) && !isset($style['--html-list-box-item-extra'])) {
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
        foreach ($native ? ['width', 'height'] : [] as $dimension) {
            if ('auto' === strtolower(trim($result[$dimension]))) {
                $result[$dimension] = $defaults[$dimension];
            }
        }
        $textControl = ControlState::isTextControl($node, $type);
        if ($buttonInput && isset($defaults['height'])) {
            if ('auto' === strtolower(trim($result['height']))) {
                $result['height'] = $defaults['height'];
            }
            if ($result['height'] === $defaults['height']) {
                $result = self::contentSize($result, 'height');
            }
        }
        if (!$content && $textControl) {
            foreach (['width', 'height'] as $dimension) {
                if (isset($defaults[$dimension]) && 'auto' === strtolower(trim($result[$dimension] ?? 'auto'))) {
                    $result[$dimension] = $defaults[$dimension];
                }
            }
        }
        if ($textControl || 'select' === $node->localName) {
            // A width that the host prefers is the one of the whole control
            foreach (null === $preferredWidth ? ['width', 'height', 'min-height'] : ['height', 'min-height'] as $property) {
                if (isset($defaults[$property]) && (!isset($style[$property]) || $style[$property] !== $result[$property])) {
                    $result = self::contentSize($result, $property);
                }
            }
        }
        // so the keyword stays when no default height replaces auto
        if (null !== $intrinsicHeight && 'auto' === strtolower(trim($result['height'] ?? 'auto'))) {
            $result['height'] = $intrinsicHeight;
        }
        // Like Chrome's, the default size of a field, of a checkbox or a radio button of its native look, and the width of
        // a slider or a file chooser that the user agent style sheet gives, are natural sizes, which a flex or grid
        // container or the insets of a positioned box stretch as an automatic size
        if (null !== $host && !$content) {
            $natural = [];
            foreach ($textControl || $native ? (null === $intrinsicHeight ? ['width', 'height'] : ['width']) : [] as $dimension) {
                // which an authored size is not, even one equal to the default, unless it is automatic, as an initial or unset one is
                if (isset($defaults[$dimension], $result[$dimension]) && $result[$dimension] === $defaults[$dimension] && ('width' !== $dimension || null === $preferredWidth)
                    && (!$host->read('authored', $node, [$dimension]) || 'auto' === strtolower(trim($style[$dimension] ?? 'auto')))) {
                    $natural[] = $dimension;
                }
            }
            if ('input' === $node->localName && \in_array($type, ['range', 'file'], true)) {
                // which an automatic width, also declared, is too
                if ('auto' === strtolower(trim($style['width'] ?? 'auto'))) {
                    $result['width'] = 'range' === $type ? '129px' : 'round(up, 34ch, 1px)';
                    $natural[] = 'width';
                } elseif (!$host->read('authored', $node, ['width'])) {
                    $natural[] = 'width';
                }
            }
            if ($natural) {
                $result['-renderer-natural-sizes'] = implode(' ', $natural);
            }
            // The natural width of a field, a checkbox or a radio button of its native look, a slider, a file chooser or a
            // date or time input is, like Chrome's, its min-content and max-content width whatever its own: the width of
            // the keywords that size it by its content, and the content size below which a flex row does not shrink it
            $naturalWidth = null;
            if (null === $preferredWidth) {
                if ($native) {
                    $naturalWidth = '13px';
                } elseif ('input' === $node->localName && \in_array($type, ['range', 'file'], true)) {
                    $naturalWidth = 'range' === $type ? '129px' : 'round(up, 34ch, 1px)';
                } elseif ('input' === $node->localName && $textControl && 'color' !== $type && isset($style['--html-field-character'])
                    // whose font is measured only when the field takes that width or sizes itself by its content
                    && \in_array(strtolower(trim($style['width'] ?? 'auto')), ['auto', 'min-content', 'max-content', 'fit-content'], true)) {
                    if (null !== $temporal = self::temporalSize($node, $type, $style, $measure, $resolution, $value)) {
                        $naturalWidth = $temporal[0];
                    } else {
                        $characters = ControlValue::preferredCharacters($node) ?? 20;
                        [$characterAdvance, $extra] = self::fieldCharacter($node, $style, $measure, $advance, $characters);
                        $naturalWidth = ceil($characters * $characterAdvance + $extra).'px';
                    }
                }
            }
            if (null !== $naturalWidth) {
                $result['-renderer-natural-width'] = $naturalWidth;
                // that of a checkbox or a radio button the size of its border box
                if ($native) {
                    $result['-renderer-natural-border-box'] = '1';
                }
                if (\in_array(strtolower(trim($style['width'] ?? '')), ['min-content', 'max-content', 'fit-content'], true)) {
                    $result['width'] = $naturalWidth;
                    $result = $native ? $result : self::contentSize($result, 'width');
                }
            }
        }

        return $result;
    }

    /**
     * The natural content size of a date, time, month, week or local date and time input, as CSS lengths, like Chrome's
     * in English (United States): its fields are as wide as the widest of their placeholder and their values, the
     * largest year that its maximum allows, with a padding of 2 device pixels, which add up rounded up, beside the
     * picker indicator, as high as its line and the padding of its fields or as the indicator.
     *
     * @param array<string, string>                                $style
     * @param \Closure(string, array<string, string>): TextMetrics $measure
     *
     * @return array{string, string}|null
     */
    private static function temporalSize(\Dom\Element $node, string $type, array $style, \Closure $measure, float $resolution, ?string $value = null): ?array
    {
        if (!\in_array($type, ['date', 'datetime-local', 'month', 'week', 'time'], true)) {
            return null;
        }
        $maximum = ConstraintValidator::temporal($type, $node->getAttribute('max') ?? '');
        $year = (string) ('time' === $type ? 0 : ($maximum[0] ?? 275760));
        $date = [['mm', '12'], '/', ['dd', '31'], '/', ['yyyy', $year]];
        // with the fields of its value too, as it shows them
        $parts = ConstraintValidator::temporal($type, $value ?? $node->getAttribute('value') ?? '');
        [$seconds, $milliseconds] = ControlValue::timeFields($node, $type, null === $parts || !\in_array($type, ['time', 'datetime-local'], true) ? null : ('time' === $type ? $parts : \array_slice($parts, 3)));
        $time = [['--', '12'], ':', ['--', '59']];
        if ($seconds) {
            array_push($time, ':', ['--', '59']);
            if ($milliseconds) {
                array_push($time, '.', ['---', '999']);
            }
        }
        array_push($time, ' ', ['--', 'AM', 'PM']);
        $parts = match ($type) {
            'date' => $date,
            'datetime-local' => [...$date, ', ', ...$time],
            'month' => [['---------', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'], ' ', ['----', $year]],
            'week' => ['Week ', ['--', '53'], ', ', ['----', $year]],
            'time' => $time,
        };
        $width = 0.0;
        foreach ($parts as $part) {
            $width += \is_string($part) ? $measure($part, $style)->width : max(\array_map(static fn (string $text): float => $measure($text, $style)->width, $part)) + 2 * $resolution;
        }
        // The indicator of a time has its padding and margin of its own
        $indicator = 'time' === $type ? ['8px + ', 'round(1.05em + 6px, 0.015625px)'] : ['', 'round(1em + 4px, 0.015625px)'];

        return ['calc('.ceil($width).'px + '.$indicator[0].$indicator[1].')', 'max(1lh + 2px, '.$indicator[1].')'];
    }

    /**
     * The average character of a field and the extra room of an input, like Chrome's on macOS.
     *
     * The average character is the advance of the glyph of "x" as the font's metrics give it, unshaped (the tracking of
     * the system font makes its shaped "x" up to 0.4 px narrower or wider), rounded to whole pixels only up, and an input
     * adds the room of its widest character past it, the rounded ascent of its font. When the family named first is one
     * whose average Chrome distrusts, or when its "x" is wider than 1.7 zeros, as in fonts whose average is a full-width
     * character, it is the advance of "0", with no extra room, measured as the run of as many zeros as the field has
     * characters: Chrome rounds their whole width only up, not the advance of each.
     *
     * @param \Closure(string, array<string, string>): TextMetrics $measure
     * @param \Closure(string, array<string, string>): float       $advance
     *
     * @return array{float, float}
     */
    private static function fieldCharacter(\Dom\Element $node, array $style, \Closure $measure, \Closure $advance, int $characters): array
    {
        $family = strtolower(trim(explode(',', $style['font-family'] ?? '')[0], " \t\n\r\f'\""));
        $x = \in_array($family, self::INVALID_AVERAGE_FAMILIES, true) ? null : $advance('x', $style);
        if (null === $x || ($zero = $advance('0', $style)) > 0 && $x > 1.7 * $zero) {
            return [$characters > 1 && $characters <= self::MEASURED_ZEROS ? $measure(str_repeat('0', $characters), $style)->width / $characters : $measure('0', $style)->width, 0.0];
        }
        $average = max($x, round($x));

        return [$average, 'input' === $node->localName ? max(0.0, round($measure('', $style)->ascent) - $average) : 0.0];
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

    /**
     * @param bool $sized Whether a style sheet sizes it, as the HTML user agent style sheet does a progress bar or a meter, like
     *                    Chrome's, whose sizes an author takes away, also as initial values
     */
    private static function numericControlStyle(array $style, bool $range, bool $sized = false): array
    {
        // whose bars, without its native look, are blocks in it rather than positioned in it
        if ($sized) {
            return 'none' === ($style['appearance'] ?? 'auto') ? $style : $style + ['position' => 'relative'];
        }

        return array_replace(['width' => '10em', 'height' => $range && 'horizontal-tb' === ($style['writing-mode'] ?? 'horizontal-tb') ? 'auto' : '1em', 'position' => 'relative'], $style);
    }

    private function selectRows(\Dom\Element $select, BoxBuildHostInterface $host): bool
    {
        $state = $this->states[$select] ?? [];
        $displayed = 'none' !== (($this->styles[$select] ?? [])['display'] ?? 'block') && !isset($this->anonymousGroups[$select]);
        $open = ($state['picker-open'] ?? false) && isset($state['picker-layer']) && \is_int($state['picker-layer']);

        return $displayed && (SelectOptions::isListBox($select) || $open && 'none' !== ($this->generated->pseudoStyle($select, 'picker', $host)['display'] ?? 'block'));
    }

    /**
     * Whether an option or group of a list box is not rendered, which then counts as a default item in its height.
     */
    private function hidesListItem(\Dom\Element $select): bool
    {
        foreach ($select->querySelectorAll('option, optgroup') as $item) {
            if (Namespaces::HTML === $item->namespaceURI && $item->closest('select') === $select && 'none' === (($this->styles[$item] ?? [])['display'] ?? 'block')) {
                return true;
            }
        }

        return false;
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

    private function optionRow(\Dom\Element $option, BoxBuildHostInterface $host): bool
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
    private function options(\Dom\Element $select, array $inherited, int $depth, BoxBuildHostInterface $host): array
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

    private function option(\Dom\Element $option, \Dom\Element $select, array $inherited, int $depth, BoxBuildHostInterface $host): Box
    {
        $style = $this->styles[$option] ?? [];
        // Like Chrome, the rows of a list box keep their normal line height, with the stylesheet that gives them its extra
        if (isset($style['--html-list-box-item-extra']) && SelectOptions::isListBox($select)) {
            if (isset($style['line-height'])) {
                $style['line-height'] = 'normal';
            }
            // and indent the options of a group
            $start = 'rtl' === ($style['direction'] ?? 'ltr') ? 'padding-right' : 'padding-left';
            if ('optgroup' === $option->parentElement?->localName && !$host->read('author', $option, $start) && !$host->read('author', $option, 'padding-inline-start')) {
                $style[$start] = '20px';
            }
        }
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
