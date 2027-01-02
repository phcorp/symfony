<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Html;

use Symfony\Component\Gui\Mapper\Node;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\HtmlRenderer\RenderSession;

/**
 * The native controls of a document, placed where its layout puts them.
 *
 * Like in browsers, a control is native as long as the document does not style
 * its border nor its background, nor says appearance: none. It is drawn with
 * the document too, and works the same, when something native cannot follow:
 * when it is turned, translucent, or under something else.
 *
 * @internal
 */
final class SurfaceControls
{
    /** The opacity of what a native control stands for: none, and not one a document gives */
    public const HIDDEN_OPACITY = 0.0009765625;

    private const TEXT_TYPES = ['text' => true, 'search' => true, 'email' => true, 'url' => true, 'tel' => true, 'password' => true, 'number' => true];
    private const BUTTON_TYPES = ['submit' => 'Submit', 'reset' => 'Reset', 'button' => ''];

    /** @var array<string, \Dom\Element> The elements of the native controls, by key */
    private array $elements = [];
    /** @var \SplObjectStorage<\Dom\Element, string> Their keys; it keeps the elements, whose objects are not the same otherwise */
    private \SplObjectStorage $keys;
    private int $lastKey = 0;
    /** @var 'light'|'dark' */
    private string $scheme = 'light';

    /**
     * @param \Closure(string): bool $hasCapability
     */
    public function __construct(
        private readonly RenderSession $session,
        private readonly \Closure $hasCapability,
    ) {
        $this->keys = new \SplObjectStorage();
    }

    /**
     * Chooses the controls that are native, and hides what the document draws for them.
     *
     * @param 'light'|'dark' $scheme
     *
     * @return RenderingResult The rendering without them
     */
    public function synchronize(RenderingResult $result, float $width, float $height, string $scheme): RenderingResult
    {
        $this->scheme = $scheme;
        /** @var \SplObjectStorage<\Dom\Element, string> $native */
        $native = new \SplObjectStorage();
        foreach ($this->session->getDocument()->querySelectorAll('input, select, textarea, button') as $element) {
            if ($this->session->containsElement($element) && $result->hasBounds($element) && null !== $this->kind($element) && $this->isNative($element, $result, $width, $height)) {
                $native[$element] = $this->keys->offsetExists($element) ? $this->keys[$element] : 'c'.++$this->lastKey;
            }
        }
        foreach ($this->keys as $element) {
            if (!$native->offsetExists($element) && $this->session->containsElement($element)) {
                $this->session->setUserAgentStyle($element, []);
            }
        }
        $this->keys = $native;
        $this->elements = [];
        foreach ($native as $element) {
            $this->session->setUserAgentStyle($element, ['opacity' => (string) self::HIDDEN_OPACITY]);
            $this->elements[$native[$element]] = $element;
        }

        return $this->session->render();
    }

    /**
     * @return list<Node>
     */
    public function nodes(RenderingResult $result, float $width, float $height, bool $disabled = false): array
    {
        $nodes = [];
        foreach ($this->elements as $key => $element) {
            $box = $result->getBounds($element)[0];
            $clip = $this->visiblePart($element, $box, $result, $width, $height);
            $style = $result->getComputedStyle($element);
            $kind = $this->kind($element);
            if (null === $kind || null === $clip) {
                continue;
            }
            $frame = self::numbers($box);
            $nodes[] = new Node($kind, [
                'frame' => $frame,
                'clip' => $frame === ($clip = self::numbers($clip)) ? null : $clip,
                'font' => HostTextMeasurer::describe(new FontStyle($style['font-family'] ?? 'system-ui', (float) ($style['font-size'] ?? 13), 0.0, (float) ($style['font-weight'] ?? 400), style: $style['font-style'] ?? 'normal')),
                'label' => $this->label($element),
                'disabled' => $disabled || $this->isDisabled($element) ?: null,
            ] + $this->props($kind, $element), key: $key);
        }

        return $nodes;
    }

    public function getElement(string $key): ?\Dom\Element
    {
        return $this->elements[$key] ?? null;
    }

    public function getKey(\Dom\Element $element): ?string
    {
        return $this->keys->offsetExists($element) ? $this->keys[$element] : null;
    }

    /**
     * @return list<\Dom\Element>
     */
    public static function options(\Dom\Element $select): array
    {
        return iterator_to_array($select->querySelectorAll('option'), false);
    }

    public static function optionValue(\Dom\Element $option): string
    {
        return $option->getAttribute('value') ?? self::text($option);
    }

    /**
     * The kind of the native control an element has, if the host has one.
     */
    private function kind(\Dom\Element $element): ?string
    {
        if ('textarea' === $element->localName) {
            // Native ones show no placeholder
            return $element->hasAttribute('readonly') || '' !== ($element->getAttribute('placeholder') ?? '') ? null : 'textarea';
        }
        if ('button' === $element->localName) {
            return null === $element->firstElementChild && '' !== self::text($element) ? 'button' : null;
        }
        if ('select' === $element->localName) {
            // Native menus and lists have no groups, nor options that cannot be chosen
            if (null !== $element->querySelector('optgroup, hr, option[disabled]')) {
                return null;
            }
            // The document tells options apart by their value
            $values = \array_map(self::optionValue(...), self::options($element));
            if (\count($values) !== \count(array_unique($values))) {
                return null;
            }
            $list = $element->hasAttribute('multiple') || (int) $element->getAttribute('size') > 1;

            return $list ? $this->optional('listbox') : 'popup';
        }
        $type = strtolower($element->getAttribute('type') ?? 'text');
        if (isset(self::TEXT_TYPES[$type]) || !\in_array($type, ['checkbox', 'radio', 'range', 'submit', 'reset', 'button', 'image', 'file', 'color', 'hidden', 'date', 'time', 'datetime-local', 'month', 'week'], true)) {
            if ($element->hasAttribute('readonly') || $element->hasAttribute('list')) {
                return null;
            }

            return match ($type) {
                'password' => $this->optional('password'),
                'number' => $this->optional('number'),
                default => 'textfield',
            };
        }

        return match ($type) {
            'checkbox', 'radio' => 'checkbox',
            'range' => $this->optional('slider'),
            'submit', 'reset', 'button' => 'button',
            default => null,
        };
    }

    private function optional(string $kind): ?string
    {
        return ($this->hasCapability)($kind) ? $kind : null;
    }

    private function isNative(\Dom\Element $element, RenderingResult $result, float $width, float $height): bool
    {
        $style = $result->getComputedStyle($element);
        if ('none' === strtolower($style['appearance'] ?? 'auto') || \in_array($style['visibility'] ?? 'visible', ['hidden', 'collapse'], true)) {
            return false;
        }
        $hidden = (float) ($style['opacity'] ?? 1);
        if (1.0 !== $hidden && self::HIDDEN_OPACITY !== $hidden) {
            return false;
        }
        $button = 'button' === $element->localName || 'input' === $element->localName && isset(self::BUTTON_TYPES[strtolower($element->getAttribute('type') ?? '')]);
        if (!DocumentStyle::isPlainControl($style, $button, $this->scheme, 'radio' === strtolower($element->getAttribute('type') ?? ''))) {
            return false;
        }
        for ($ancestor = $element; $ancestor instanceof \Dom\Element; $ancestor = $ancestor->parentNode) {
            $style = $result->getComputedStyle($ancestor);
            foreach (['transform', 'rotate', 'scale', 'translate', 'filter', 'clip-path', 'mask-image'] as $property) {
                if (!\in_array(strtolower($style[$property] ?? 'none'), ['none', ''], true)) {
                    return false;
                }
            }
            if ($ancestor !== $element && (float) ($style['opacity'] ?? 1) < 1) {
                return false;
            }
        }

        $box = $result->getBounds($element)[0];
        if (null === $visible = $this->visiblePart($element, $box, $result, $width, $height)) {
            return true;
        }
        $inset = min(2.0, $visible->width / 4, $visible->height / 4);
        foreach ([[0.5, 0.5], [0, 0], [1, 0], [0, 1], [1, 1]] as [$x, $y]) {
            $hit = $result->getElementAt($visible->x + $inset + ($visible->width - 2 * $inset) * $x, $visible->y + $inset + ($visible->height - 2 * $inset) * $y);
            // Nothing is hit behind a modal dialog, whose backdrop dims the rest
            if (null === $hit || $hit !== $element && !$element->contains($hit) && !$hit->contains($element)) {
                return false;
            }
        }

        return true;
    }

    /**
     * What the boxes that scroll, and the surface, leave seen of a control.
     */
    private function visiblePart(\Dom\Element $element, Rect $box, RenderingResult $result, float $width, float $height): ?Rect
    {
        [$left, $top, $right, $bottom] = [max(0.0, $box->x), max(0.0, $box->y), min($width, $box->x + $box->width), min($height, $box->y + $box->height)];
        for ($ancestor = $element->parentNode; $ancestor instanceof \Dom\Element && !\in_array($ancestor->localName, ['body', 'html'], true); $ancestor = $ancestor->parentNode) {
            $style = $result->getComputedStyle($ancestor);
            $x = $style['overflow-x'] ?? $style['overflow'] ?? 'visible';
            $y = $style['overflow-y'] ?? $style['overflow'] ?? 'visible';
            if ('visible' === $x && 'visible' === $y || !$result->hasBounds($ancestor)) {
                continue;
            }
            $outer = $result->getBounds($ancestor)[0];
            if ('visible' !== $x) {
                $left = max($left, $outer->x + (float) ($style['border-left-width'] ?? 0));
                $right = min($right, $outer->x + $outer->width - (float) ($style['border-right-width'] ?? 0));
            }
            if ('visible' !== $y) {
                $top = max($top, $outer->y + (float) ($style['border-top-width'] ?? 0));
                $bottom = min($bottom, $outer->y + $outer->height - (float) ($style['border-bottom-width'] ?? 0));
            }
        }

        return $right - $left > 0 && $bottom - $top > 0 ? new Rect($left, $top, $right - $left, $bottom - $top) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function props(string $kind, \Dom\Element $element): array
    {
        $number = static fn (string $name): int|float|null => is_numeric($value = trim($element->getAttribute($name) ?? '')) ? $value + 0 : null;

        $placeholder = preg_replace('/[\r\n]+/', ' ', $element->getAttribute('placeholder') ?? '');
        $placeholder = '' !== $placeholder ? $placeholder : null;

        return match ($kind) {
            'textfield', 'password', 'textarea' => [
                'value' => $this->session->getValue($element),
                'placeholder' => 'textarea' === $kind ? null : $placeholder,
                'maxLength' => ctype_digit($length = $element->getAttribute('maxlength') ?? '') ? (int) $length : null,
            ],
            'number' => ['value' => $this->session->getValue($element), 'placeholder' => $placeholder, 'min' => $number('min'), 'max' => $number('max'), 'step' => ($number('step') ?? 1) > 0 ? $number('step') : null],
            'slider' => ['value' => is_numeric($value = $this->session->getValue($element)) ? $value + 0 : 0, 'min' => $number('min') ?? 0, 'max' => $number('max') ?? 100, 'step' => ($number('step') ?? 1) > 0 ? $number('step') : null],
            'checkbox' => [
                'checked' => $this->session->isChecked($element),
                'group' => 'radio' === strtolower($element->getAttribute('type') ?? '') ? 'radio-'.($element->getAttribute('name') ?? '').'-'.(null !== ($form = $element->closest('form')) ? $form->getNodePath() : '') : null,
            ],
            'button' => ['text' => $this->buttonText($element)],
            default => $this->choices($kind, $element),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function choices(string $kind, \Dom\Element $select): array
    {
        $selected = $this->session->getSelectedValues($select);
        $choices = $indexes = [];
        foreach (self::options($select) as $index => $option) {
            $label = $option->getAttribute('label') ?? '';
            $choices[] = '' !== $label ? $label : self::text($option);
            if (\in_array(self::optionValue($option), $selected, true)) {
                $indexes[] = $index;
            }
        }
        if ('popup' === $kind) {
            return ['choices' => $choices, 'selected' => $indexes[0] ?? null];
        }
        $multiple = $select->hasAttribute('multiple');

        return ['choices' => $choices, 'selected' => $multiple ? $indexes : \array_slice($indexes, 0, 1), 'multiple' => $multiple ?: null];
    }

    private function buttonText(\Dom\Element $button): string
    {
        return 'button' === $button->localName ? self::text($button) : $button->getAttribute('value') ?? self::BUTTON_TYPES[strtolower($button->getAttribute('type') ?? '')] ?? '';
    }

    /**
     * The name of a control for assistive technologies.
     */
    private function label(\Dom\Element $element): ?string
    {
        $label = trim($element->getAttribute('aria-label') ?? '');
        if ('' === $label && '' !== $id = $element->getAttribute('id') ?? '') {
            foreach ($this->session->getDocument()->querySelectorAll('label[for]') as $candidate) {
                if ($id === $candidate->getAttribute('for')) {
                    $label = self::text($candidate);
                    break;
                }
            }
        }
        if ('' === $label && null !== $parent = $element->closest('label')) {
            $label = self::text($parent);
        }
        foreach (['title', 'placeholder'] as $attribute) {
            $label = '' !== $label ? $label : trim($element->getAttribute($attribute) ?? '');
        }

        return '' !== $label ? $label : null;
    }

    private function isDisabled(\Dom\Element $element): bool
    {
        if ($element->hasAttribute('disabled')) {
            return true;
        }
        $fieldset = $element->closest('fieldset[disabled]');
        $legend = $fieldset?->querySelector(':scope > legend');

        return null !== $fieldset && (null === $legend || !$legend->contains($element));
    }

    private static function text(\Dom\Node $node): string
    {
        return trim(preg_replace('/\s+/u', ' ', $node->textContent ?? '') ?? '');
    }

    /**
     * @return list<int|float>
     */
    private static function numbers(Rect $rect): array
    {
        return \array_map(static fn (float $value): int|float => floor($value) === $value ? (int) $value : $value, [round($rect->x, 2), round($rect->y, 2), round($rect->width, 2), round($rect->height, 2)]);
    }
}
