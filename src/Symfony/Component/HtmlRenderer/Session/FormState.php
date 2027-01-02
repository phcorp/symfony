<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Session;

use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Form\ConstraintValidator;
use Symfony\Component\HtmlRenderer\Form\ControlState;
use Symfony\Component\HtmlRenderer\Form\ControlValue;
use Symfony\Component\HtmlRenderer\Form\NumberStepper;
use Symfony\Component\HtmlRenderer\Form\NumericControl;
use Symfony\Component\HtmlRenderer\Form\SelectOptions;
use Symfony\Component\HtmlRenderer\Form\Submission;
use Symfony\Component\HtmlRenderer\Html\TreeScope;
use Symfony\Component\HtmlRenderer\Text\TextEditor;

/** @internal */
final class FormState
{
    /** @var \SplObjectStorage<\Dom\Element, string> */
    private \SplObjectStorage $values;
    /** @var \SplObjectStorage<\Dom\Element, bool> */
    private \SplObjectStorage $checked;
    /** @var array<int, array{\Dom\Element, string, bool, \Dom\Node, ?\Dom\Element, bool, bool}> */
    private array $radioState = [];
    /** @var array<int, array{\Dom\Element, int}> */
    private array $controlEventTargets = [];
    /** @var \SplObjectStorage<\Dom\Element, list<\Dom\Element>> */
    private \SplObjectStorage $selections;
    /** @var \SplObjectStorage<\Dom\Element, TextEditor> */
    private \SplObjectStorage $editors;
    /** @var \SplObjectStorage<\Dom\Element, bool> */
    private \SplObjectStorage $interacted;
    private \SplObjectStorage $edited;
    /** @var \SplObjectStorage<\Dom\Element, bool>|null */
    private ?\SplObjectStorage $selectedOptions = null;

    public function __construct(private readonly \Dom\HTMLDocument $document, private readonly Composition $composition, private readonly int $maxTextBytes)
    {
        $this->values = new \SplObjectStorage();
        $this->checked = new \SplObjectStorage();
        $this->selections = new \SplObjectStorage();
        $this->editors = new \SplObjectStorage();
        $this->interacted = new \SplObjectStorage();
        $this->edited = new \SplObjectStorage();
    }

    /** @return list<\Dom\Element>|null */
    public static function radioGroup(\Dom\Element $radio): ?array
    {
        foreach (ControlState::radioGroups([$radio]) as $group) {
            if (\in_array($radio, $group['elements'], true)) {
                return $group['elements'];
            }
        }

        return null;
    }

    public function beginFrame(): void
    {
        $this->selectedOptions = new \SplObjectStorage();
        foreach ($this->composition->elements('select') as $select) {
            $selected = new \SplObjectStorage();
            foreach ($this->selectedOptions($select) as $option) {
                $selected[$option] = true;
            }
            foreach ($select->querySelectorAll('option') as $option) {
                $this->selectedOptions[$option] = isset($selected[$option]);
            }
        }
    }

    public function contribute(\Dom\Element $element, array &$state): void
    {
        if (isset($this->interacted[$element])) {
            $state['user-interacted'] = true;
        }
        if (isset($this->edited[$element])) {
            $state['value-edited'] = true;
        }
        if (isset($this->values[$element])) {
            $state['value'] = $this->values[$element];
        } elseif ('input' === $element->localName && \in_array(strtolower($element->getAttribute('type') ?? ''), ['file', 'color'], true)) {
            $state['value'] = $this->value($element);
        }
        if ('select' === $element->localName) {
            $options = $this->selectedOptions($element);
            $state['value'] = isset($options[0]) ? SelectOptions::value($options[0]) : '';
            $state['selection-labels'] = \array_map(SelectOptions::label(...), $options);
            $state['selected-values'] = \array_map(SelectOptions::value(...), $options);
            $state['placeholder-selected'] = $this->selectHasPlaceholder($element, $options);
        }
    }

    public function contributeChecked(\Dom\Element $element, array &$state): void
    {
        if (isset($this->selectedOptions[$element])) {
            $state['checked'] = $this->selectedOptions[$element];
        }
        if (isset($this->checked[$element])) {
            $state['checked'] = $this->checked[$element];
        }
    }

    public function contributeRadioGroup(\Dom\Element $element, array &$state): void
    {
        if (isset($this->radioState[spl_object_id($element)])) {
            $state['radio-group-checked'] = $this->radioState[spl_object_id($element)][6];
        }
    }

    public function endFrame(): void
    {
        $this->selectedOptions = null;
    }

    public function isChecked(\Dom\Element $element): bool
    {
        return $this->checked[$element] ?? $element->hasAttribute('checked');
    }

    public function value(\Dom\Element $element): string
    {
        if ('select' === $element->localName) {
            return $this->selectedValues($element)[0] ?? '';
        }

        return isset($this->values[$element]) ? ControlValue::sanitize($element, $this->values[$element]) : ControlValue::initial($element);
    }

    public function rawValue(\Dom\Element $element): string
    {
        return $this->values[$element] ?? ControlValue::initial($element);
    }

    public function editedValue(\Dom\Element $element): string
    {
        return 'select' === $element->localName ? $this->value($element) : $this->rawValue($element);
    }

    public function editor(\Dom\Element $element): TextEditor
    {
        if ($element->ownerDocument !== $this->document || !\in_array($element->localName, ['input', 'textarea'], true)) {
            throw new InvalidArgumentException('The editing target must be a text control in this document.');
        }
        $value = $this->rawValue($element);
        if (!isset($this->editors[$element]) || $this->editors[$element]->getText() !== $value) {
            $this->editors[$element] = new TextEditor($value, $this->maxTextBytes);
            if (!isset($this->values[$element])) {
                $this->editors[$element]->setSelection(0, 0);
            }
        }

        return $this->editors[$element];
    }

    /** @return list<\Dom\Element> */
    public function selectedOptions(\Dom\Element $select): array
    {
        if (!isset($this->selections[$select])) {
            return SelectOptions::selected($select);
        }
        $selected = new \SplObjectStorage();
        foreach ($this->selections[$select] as $option) {
            $selected[$option] = true;
        }
        $result = [];
        foreach ($select->querySelectorAll('option') as $option) {
            if (isset($selected[$option])) {
                $result[] = $option;
                if (!$select->hasAttribute('multiple')) {
                    break;
                }
            }
        }

        return $result;
    }

    /** @return list<string> */
    public function selectedValues(\Dom\Element $select): array
    {
        return \array_map(SelectOptions::value(...), $this->selectedOptions($select));
    }

    /** @param list<\Dom\Element> $options */
    public function setSelectedOptions(\Dom\Element $select, array $options): void
    {
        $this->selections[$select] = $options;
    }

    public function setText(\Dom\Element $element, string $text, bool $userEdit = false): bool
    {
        if (!$this->composition->ownsSourceNode($element) || !\in_array($element->localName, ['input', 'textarea'], true) || 'input' === $element->localName && \in_array(strtolower($element->getAttribute('type') ?? 'text'), ['checkbox', 'radio', 'button', 'submit', 'reset', 'image'], true)) {
            throw new InvalidArgumentException('The value target must be a text-value input or textarea in this document.');
        }
        if (\strlen($text) > $this->maxTextBytes) {
            throw new LengthException('The edited value exceeds the configured size limit.');
        }
        if (1 !== preg_match('//u', $text)) {
            throw new InvalidArgumentException('The edited value must be valid UTF-8.');
        }
        if ('textarea' === $element->localName) {
            // Like the textarea value setter, line breaks are normalized to LF
            $text = str_replace(["\r\n", "\r"], "\n", $text);
        }
        if ('input' === $element->localName && 'range' === strtolower($element->getAttribute('type') ?? 'text')) {
            $model = NumericControl::range($element, $text);
            $text = NumberStepper::format($model['value'], $model['step'], $model['base']);
        }
        $changed = $this->rawValue($element) !== $text;
        $dirtied = !isset($this->values[$element]) || $userEdit !== isset($this->edited[$element]);
        $this->values[$element] = $text;
        if ($userEdit) {
            $this->edited[$element] = true;
        } else {
            unset($this->edited[$element]);
        }
        if ($changed) {
            unset($this->editors[$element]);
        }

        return $changed || $dirtied;
    }

    public function commitEditor(\Dom\Element $element, TextEditor $editor): void
    {
        $this->interacted[$element] = true;
        $this->edited[$element] = true;
        $this->values[$element] = $editor->getText();
    }

    public function markInteracted(\Dom\Element $element): void
    {
        $this->interacted[$element] = true;
    }

    public function setChecked(\Dom\Element $element, bool $checked): void
    {
        if ('radio' !== strtolower($element->getAttribute('type') ?? 'text')) {
            $this->checked[$element] = $checked;

            return;
        }
        if (null === $group = self::radioGroup($element)) {
            return;
        }
        $automaticallyUnchecked = [];
        if ($checked) {
            foreach ($group as $radio) {
                if ($radio !== $element && $this->isChecked($radio)) {
                    $automaticallyUnchecked[spl_object_id($radio)] = true;
                }
                $this->checked[$radio] = $radio === $element;
            }
        } else {
            $this->checked[$element] = false;
        }
        $groupChecked = array_any($group, $this->isChecked(...));
        foreach ($group as $radio) {
            $id = spl_object_id($radio);
            $old = $this->radioState[$id] ?? null;
            $this->radioState[$id] = [$radio, $radio->getAttribute('name') ?? '', $radio->hasAttribute('checked'), TreeScope::root($radio), ControlState::formOwner($radio), $radio === $element || ($old[5] ?? false) || isset($automaticallyUnchecked[$id]), $groupChecked];
        }
    }

    public function markRadioChecked(\Dom\Element $radio, bool $tracked): void
    {
        $id = spl_object_id($radio);
        if (!$tracked || isset($this->radioState[$id])) {
            $this->radioState[$id][5] = true;
        }
    }

    public function normalizeRadios(): void
    {
        $next = [];
        foreach ($this->composition->sourceRoots() as $root) {
            foreach (ControlState::radioGroups($root) as $group) {
                $winner = null;
                $priority = -1;
                foreach ($group['elements'] as $radio) {
                    $old = $this->radioState[spl_object_id($radio)] ?? null;
                    $attribute = $radio->hasAttribute('checked');
                    $checked = $this->checked[$radio] ?? $attribute;
                    if (null !== $old && !$old[5] && $old[2] !== $attribute) {
                        $checked = $attribute;
                    }
                    $this->checked[$radio] = $checked;
                    if (!$checked) {
                        continue;
                    }
                    $current = null === $old || $old[1] !== $group['name'] || $old[3] !== $root || $old[4] !== ControlState::formOwner($radio) || !$old[5] && $old[2] !== $attribute ? 1 : 0;
                    if ($current >= $priority) {
                        $winner = $radio;
                        $priority = $current;
                    }
                }
                foreach ($group['elements'] as $radio) {
                    $id = spl_object_id($radio);
                    $old = $this->radioState[$id] ?? null;
                    $automaticallyUnchecked = $radio !== $winner && $this->checked[$radio];
                    $this->checked[$radio] = $radio === $winner;
                    $next[$id] = [$radio, $group['name'], $radio->hasAttribute('checked'), $root, ControlState::formOwner($radio), ($old[5] ?? false) || $automaticallyUnchecked, null !== $winner];
                }
            }
        }
        $this->radioState = $next;
    }

    public function reset(\Dom\Element $form): void
    {
        foreach (Submission::controls($form, 'input, textarea, select') as $element) {
            if (ControlState::formOwner($element) !== $form) {
                continue;
            }
            foreach ([$this->values, $this->checked, $this->selections, $this->editors, $this->interacted, $this->edited] as $storage) {
                unset($storage[$element]);
            }
        }
        foreach ($this->radioState as $id => $radio) {
            if (ControlState::formOwner($radio[0]) === $form) {
                $this->radioState[$id][5] = false;
            }
        }
        $this->normalizeRadios();
    }

    public function markSubmitted(\Dom\Element $form): void
    {
        foreach (Submission::controls($form, 'input, textarea, select') as $element) {
            if (!ControlState::isDisabled($element)) {
                $this->interacted[$element] = true;
            }
        }
    }

    /**
     * @param array{float, float}|null $submitterPoint
     *
     * @return array{?\Dom\Element, array<string, string|list<string>>}
     */
    public function submission(\Dom\Element $form, ?\Dom\Element $submitter, ?array $submitterPoint): array
    {
        $values = [];
        $radioValidity = ControlState::radioValidity(Submission::controls($form, 'input'), $this->isChecked(...));
        foreach (Submission::controls($form) as $element) {
            if (ControlState::isDisabled($element)) {
                continue;
            }
            $type = \in_array($element->localName, ['input', 'button'], true) ? strtolower($element->getAttribute('type') ?? '') : '';
            $value = $this->value($element);
            if (!$form->hasAttribute('novalidate') && !$submitter?->hasAttribute('formnovalidate')) {
                $valid = ConstraintValidator::control($element, $this->values[$element] ?? $value, $this->isChecked($element), 'select' === $element->localName ? $this->selectedValues($element) : null, $radioValidity[$element] ?? null, 'select' === $element->localName ? $this->selectHasPlaceholder($element, $this->selectedOptions($element)) : null, isset($this->edited[$element]))[0];
                if (!$valid) {
                    return [$element, []];
                }
            }
            if (\in_array($type, ['checkbox', 'radio'])) {
                if (!$this->isChecked($element)) {
                    continue;
                }
                $value = $element->getAttribute('value') ?? 'on';
            }
            if ('select' === $element->localName) {
                $selected = \array_map(SelectOptions::value(...), array_values(array_filter($this->selectedOptions($element), static fn (\Dom\Element $option): bool => !ControlState::isDisabled($option))));
                if (!$selected) {
                    continue;
                }
                $value = $element->hasAttribute('multiple') ? $selected : $selected[0];
            }
            foreach (Submission::values($element, $value, $submitter, $element === $submitter ? $submitterPoint : null) as $name => $submitted) {
                if (isset($values[$name])) {
                    $values[$name] = [...(array) $values[$name], ...(array) $submitted];
                } else {
                    $values[$name] = $submitted;
                }
            }
        }

        return [null, $values];
    }

    public function isControlEventTarget(\Dom\Element $element): bool
    {
        return isset($this->controlEventTargets[spl_object_id($element)]);
    }

    public function retainControlEventTarget(\Dom\Element $element): void
    {
        $id = spl_object_id($element);
        $entry = $this->controlEventTargets[$id] ?? [$element, 0];
        ++$entry[1];
        $this->controlEventTargets[$id] = $entry;
    }

    public function releaseControlEventTarget(\Dom\Element $element): void
    {
        $id = spl_object_id($element);
        if (0 === --$this->controlEventTargets[$id][1]) {
            unset($this->controlEventTargets[$id]);
            if (!$this->composition->ownsSourceNode($element)) {
                unset($this->checked[$element], $this->radioState[$id]);
            }
        }
    }

    /** @return array<int, array{\Dom\Element, int}> */
    public function controlEventTargets(): array
    {
        return $this->controlEventTargets;
    }

    public function pruneDetached(): void
    {
        foreach ([$this->values, $this->checked, $this->selections, $this->editors, $this->interacted, $this->edited] as $storage) {
            $detached = [];
            foreach ($storage as $element) {
                if (!$this->composition->ownsSourceNode($element) && !($storage === $this->checked && isset($this->controlEventTargets[spl_object_id($element)]))) {
                    $detached[] = $element;
                }
            }
            foreach ($detached as $element) {
                unset($storage[$element]);
            }
        }
    }

    /** @param list<\Dom\Element> $selected */
    private function selectHasPlaceholder(\Dom\Element $select, array $selected): bool
    {
        $first = $select->querySelector('option');

        return null !== $first && $first->parentElement === $select && '' === SelectOptions::value($first) && \in_array($first, $selected, true);
    }
}
