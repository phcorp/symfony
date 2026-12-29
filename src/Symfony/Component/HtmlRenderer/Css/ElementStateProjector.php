<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Css;

use Symfony\Component\HtmlRenderer\Form\ConstraintValidator;
use Symfony\Component\HtmlRenderer\Form\ControlState;
use Symfony\Component\HtmlRenderer\Form\ControlValue;
use Symfony\Component\HtmlRenderer\Form\NumericControl;
use Symfony\Component\HtmlRenderer\Form\Submission;
use Symfony\Component\HtmlRenderer\Html\LanguageDirection;
use Symfony\Component\HtmlRenderer\Html\Namespaces;
use Symfony\Component\HtmlRenderer\Layout\ContainerMap;

/**
 * @internal
 */
final class ElementStateProjector
{
    public function __construct(
        private readonly string $defaultDirection,
    ) {
    }

    /**
     * @param list<array{\Dom\Element, array}> $states
     * @param list<\Dom\Element>               $originals
     * @param list<\Dom\Element>               $mirrors
     *
     * @return array{\WeakMap, \WeakMap}
     */
    public function project(array $states, \Dom\Document $document, array $originals, array $mirrors, bool $mixedNamespaces, ?\SplObjectStorage $identities, ?ContainerMap $containerMap, bool $hasScrollControls): array
    {
        $owners = new \WeakMap();
        $elementStates = self::propagated($states);
        $visuals = new \SplObjectStorage();
        if (null !== $identities) {
            foreach ($originals as $element) {
                $visuals[$identities[$element] ?? $element] = $element;
            }
        }
        [$radioValidity, $radioIndeterminate] = self::radioGroupStates($document, $elementStates, $identities, $visuals);
        $defaultButtons = Submission::defaultButtons(\array_map(static fn (\Dom\Element $element): \Dom\Element => $identities[$element] ?? $element, iterator_to_array($document->querySelectorAll('button, input'))));
        $invalidContainers = new \WeakMap();
        $languages = new \WeakMap();
        foreach ($mirrors as $index => $element) {
            $original = $originals[$index];
            $owners[$element] = $original;
            if ($mixedNamespaces) {
                $element->removeAttribute(Selector::HTML_ATTRIBUTE);
                if (Namespaces::HTML === $element->namespaceURI) {
                    $element->setAttribute(Selector::HTML_ATTRIBUTE, '');
                }
            }
            $this->reflectLanguage($element, $original, $elementStates[$original] ?? [], $languages);

            if (isset(($elementStates[$original] ?? [])['class-list'])) {
                $classes = ($elementStates[$original] ?? [])['class-list'];
                if (!$classes && !$original->hasAttribute('class')) {
                    $element->removeAttribute('class');
                } else {
                    $element->setAttribute('class', implode(' ', $classes));
                }
            }
            $state = array_filter($elementStates[$original] ?? [], static fn ($key) => \is_int($key), \ARRAY_FILTER_USE_KEY);
            if ((($elementStates[$original] ?? [])['picker-open'] ?? false) || (Namespaces::HTML === $original->namespaceURI && \in_array($original->localName, ['details', 'dialog'], true) && $original->hasAttribute('open'))) {
                $state[] = 'open';
            }
            $disabled = ControlState::isDisabled($original);
            if ($radioIndeterminate[$original] ?? false) {
                $state[] = 'indeterminate';
            }
            if ('meter' === $original->localName) {
                $state[] = NumericControl::meter($original)['region'];
            } elseif ('progress' === $original->localName && NumericControl::progress($original)['indeterminate']) {
                $state[] = 'indeterminate';
            }

            if (Namespaces::HTML === $original->namespaceURI && \in_array($original->localName, ['button', 'input', 'select', 'textarea', 'fieldset', 'option', 'optgroup'], true)) {
                $state[] = $disabled ? 'disabled' : 'enabled';
            }
            if (null !== $containerMap && $hasScrollControls && null !== $containerStyle = $containerMap->value($original, 'style')) {
                array_push($state, ...self::enabledScrollButtons($containerStyle, $containerMap, $original));
            }
            if ($containerMap?->value($original, 'target-current') ?? false) {
                $state[] = 'target-current';
            }
            $control = \in_array($element->localName, ['input', 'textarea', 'select'], true);
            $type = strtolower($element->getAttribute('type') ?? 'text');
            $textControl = 'textarea' === $element->localName || 'input' === $element->localName && \in_array($type, ['text', 'search', 'tel', 'url', 'email', 'password', 'number', 'date', 'time', 'datetime-local', 'month', 'week'], true);
            $readOnly = $textControl && $element->hasAttribute('readonly');
            $state[] = $textControl && !$disabled && !$readOnly ? 'read-write' : 'read-only';
            if ($control) {
                $state[] = $element->hasAttribute('required') ? 'required' : 'optional';
                $value = ($elementStates[$original] ?? [])['value'] ?? ControlValue::initial($original);
                if ($element->hasAttribute('placeholder') && '' === $value && ControlValue::supportsPlaceholder($element)) {
                    $state[] = 'placeholder-shown';
                }
                if (!$disabled && !$readOnly && !('input' === $element->localName && ($element->hasAttribute('readonly') || \in_array($type, ['hidden', 'button', 'submit', 'reset', 'image'], true)))) {
                    [$valid, $inRange] = ConstraintValidator::control($original, $value, ($elementStates[$original] ?? [])['checked'] ?? $original->hasAttribute('checked'), ($elementStates[$original] ?? [])['selected-values'] ?? null, $radioValidity[$original] ?? null, ($elementStates[$original] ?? [])['placeholder-selected'] ?? null, isset(($elementStates[$original] ?? [])['value-edited']));
                    $state[] = $valid ? 'valid' : 'invalid';
                    if (($elementStates[$original] ?? [])['user-interacted'] ?? false) {
                        $state[] = $valid ? 'user-valid' : 'user-invalid';
                    }
                    if (!$valid) {
                        self::markInvalidContainers($original, $identities, $visuals, $invalidContainers);
                    }
                    if (null !== $inRange) {
                        $state[] = $inRange ? 'in-range' : 'out-of-range';
                    }
                }
            }
            if (Namespaces::HTML === $element->namespaceURI && !$disabled && ('button' === $element->localName && Submission::isSubmitButton($original) || 'input' === $element->localName && 'submit' === $type && !$element->hasAttribute('readonly'))) {
                $state[] = 'valid';
            }
            if (Namespaces::HTML === $element->namespaceURI && ('option' === $element->localName || 'input' === $element->localName && \in_array($type, ['checkbox', 'radio'], true)) && (($elementStates[$original] ?? [])['checked'] ?? ('option' === $element->localName ? $element->hasAttribute('selected') : $element->hasAttribute('checked')))) {
                $state[] = 'checked';
            }
            $native = $identities[$original] ?? $original;
            $defaultButton = \in_array($element->localName, ['button', 'input'], true) && Submission::isSubmitButton($native) && null !== ($owner = ControlState::formOwner($native)) && ($defaultButtons['buttons'][spl_object_id($owner)] ?? null) === $native;
            if ($defaultButton || 'input' === $element->localName && \in_array($type, ['checkbox', 'radio'], true) && $element->hasAttribute('checked') || 'option' === $element->localName && $element->hasAttribute('selected')) {
                $state[] = 'default';
            }
            $element->setAttribute(Selector::STATE_ATTRIBUTE, implode(' ', $state));
        }
        foreach ($mirrors as $index => $element) {
            if (\in_array($element->localName, ['form', 'fieldset'], true)) {
                $state = $element->getAttribute(Selector::STATE_ATTRIBUTE) ?? '';
                $element->setAttribute(Selector::STATE_ATTRIBUTE, $state.' '.(isset($invalidContainers[$originals[$index]]) ? 'invalid' : 'valid'));
            }
        }

        return [$elementStates, $owners];
    }

    /**
     * Focus and hover reach the ancestors of their element as focus-within and hover.
     *
     * @param list<array{\Dom\Element, array}> $states
     */
    private static function propagated(array $states): \WeakMap
    {
        $elementStates = new \WeakMap();
        foreach ($states as [$element, $state]) {
            $elementStates[$element] = $state;
        }
        foreach ($states as [$element, $state]) {
            foreach (['focus' => 'focus-within', 'hover' => 'hover'] as $source => $propagated) {
                if (!\in_array($source, $state, true) || 'hover' === $source && 'area' === $element->localName && Namespaces::HTML === $element->namespaceURI) {
                    continue;
                }
                for ($ancestor = $element; null !== $ancestor; $ancestor = $ancestor->parentElement) {
                    $ancestorState = $elementStates[$ancestor] ?? [];
                    $ancestorState[] = $propagated;
                    $elementStates[$ancestor] = $ancestorState;
                }
            }
        }

        return $elementStates;
    }

    /**
     * Whether each radio button satisfies the required constraint of its group, and whether no button of the group is checked.
     *
     * @return array{\SplObjectStorage, \SplObjectStorage}
     */
    private static function radioGroupStates(\Dom\Document $document, \WeakMap $elementStates, ?\SplObjectStorage $identities, \SplObjectStorage $visuals): array
    {
        $nativeRadios = ControlState::radioGroups(\array_map(static fn (\Dom\Element $element): \Dom\Element => $identities[$element] ?? $element, iterator_to_array($document->querySelectorAll('input'))), static fn (\Dom\Element $element): bool => ($elementStates[$visuals[$element] ?? $element] ?? [])['checked'] ?? $element->hasAttribute('checked'));
        $radioValidity = new \SplObjectStorage();
        $radioIndeterminate = new \SplObjectStorage();
        foreach ($nativeRadios as $group) {
            foreach ($group['elements'] as $element) {
                $visual = $visuals[$element] ?? $element;
                $groupChecked = ($elementStates[$visual] ?? [])['radio-group-checked'] ?? $group['checked'];
                $radioValidity[$visual] = !$group['required'] || $groupChecked;
                $radioIndeterminate[$visual] = !$groupChecked;
            }
        }

        return [$radioValidity, $radioIndeterminate];
    }

    /** Reflects the inherited language and direction of an element on its mirror, for :lang() and :dir(). */
    private function reflectLanguage(\Dom\Element $element, \Dom\Element $original, array $elementState, \WeakMap $languages): void
    {
        $attributes = [];
        foreach ($original->attributes as $attribute) {
            $attributes[$attribute->name] = $attribute->value;
        }
        [$parentLanguage, $parentDirection] = null !== $original->parentElement ? ($languages[$original->parentElement] ?? ['', $this->defaultDirection]) : ['', $this->defaultDirection];
        [$language, $direction] = LanguageDirection::resolve($attributes, $parentLanguage, $parentDirection, 'auto' === strtolower(trim($attributes['dir'] ?? '')) ? ($elementState['value'] ?? (\in_array($original->localName, ['input', 'textarea'], true) ? ControlValue::initial($original) : $original->textContent)) : null);
        $languages[$original] = [$language, $direction];
        $element->removeAttribute(Selector::LANG_ATTRIBUTE);
        $element->removeAttribute(Selector::DIR_ATTRIBUTE);
        foreach (LanguageDirection::attributes($language, $direction) as $name => $value) {
            $element->setAttribute($name, $value);
        }
    }

    /**
     * The scroll buttons of a scroll container that can scroll toward their side.
     *
     * @return list<string>
     */
    private static function enabledScrollButtons(array $containerStyle, ContainerMap $containerMap, \Dom\Element $element): array
    {
        $states = [];
        // Like Chrome, the buttons of a scroll container, hidden ones included, and of the root, which the viewport scrolls, are
        // enabled toward the sides it can scroll to; the scroll state of other boxes is not looked up
        if ($element === $element->ownerDocument->documentElement || array_diff([ComputedValues::overflowAxis($containerStyle, false), ComputedValues::overflowAxis($containerStyle, true)], ['visible', 'clip'])) {
            $scrollable = $containerMap->value($element, 'scroll', 'scrollable');
            foreach (['up' => 'top', 'down' => 'bottom', 'left' => 'left', 'right' => 'right'] as $direction => $side) {
                if (\in_array($side, $scrollable ?? [], true)) {
                    $states[] = 'scroll-button-'.$direction.'-enabled';
                }
            }
        }

        return $states;
    }

    /** An invalid control makes its form and the fieldsets around it invalid. */
    private static function markInvalidContainers(\Dom\Element $original, ?\SplObjectStorage $identities, \SplObjectStorage $visuals, \WeakMap $invalidContainers): void
    {
        if (null !== $nativeOwner = ControlState::formOwner($identities[$original] ?? $original)) {
            if (null !== $owner = $visuals[$nativeOwner] ?? (null === $identities ? $nativeOwner : null)) {
                $invalidContainers[$owner] = true;
            }
        }
        for ($ancestor = ($identities[$original] ?? $original)->parentElement; null !== $ancestor; $ancestor = $ancestor->parentElement) {
            if ('fieldset' === $ancestor->localName && null !== $visual = $visuals[$ancestor] ?? (null === $identities ? $ancestor : null)) {
                $invalidContainers[$visual] = true;
            }
        }
    }
}
