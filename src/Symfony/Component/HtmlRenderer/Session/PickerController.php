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
use Symfony\Component\HtmlRenderer\Form\Datalist;
use Symfony\Component\HtmlRenderer\Form\SelectOptions;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\HtmlRenderer\Text\Utf16;

/** @internal */
final class PickerController
{
    /** @var \SplObjectStorage<\Dom\Element, list<string>> */
    private \SplObjectStorage $suggestions;
    /** @var \SplObjectStorage<\Dom\Element, \Dom\Element> */
    private \SplObjectStorage $options;
    /** @var \SplObjectStorage<\Dom\Element, float> */
    private \SplObjectStorage $scroll;
    /** @var array{owner: \Dom\Element, active: string, all: bool, pressed: ?string}|null */
    private ?array $suggestionPicker = null;

    public function __construct(private readonly Composition $composition, private readonly FormState $form, private readonly TopLayer $topLayer, private readonly int $maxTextBytes)
    {
        $this->suggestions = new \SplObjectStorage();
        $this->options = new \SplObjectStorage();
        $this->scroll = new \SplObjectStorage();
    }

    /**
     * @param list<string>|null $suggestions
     */
    public function setSuggestions(\Dom\Element $input, ?array $suggestions): bool
    {
        if (null !== $suggestions) {
            if (\count($suggestions) > 2000) {
                throw new LengthException('An input cannot retain more than 2000 suggestions.');
            }
            $bytes = 0;
            $owned = [];
            foreach ($suggestions as $suggestion) {
                if (!\is_string($suggestion) || 1 !== preg_match('//u', $suggestion)) {
                    throw new InvalidArgumentException('Suggestions must be valid UTF-8 strings.');
                }
                if (\strlen($suggestion) > $this->maxTextBytes - $bytes) {
                    throw new LengthException('Suggestions exceed the configured text size limit.');
                }
                $bytes += \strlen($suggestion);
                $owned[] = $suggestion;
            }
            $suggestions = $owned;
        }
        if ($suggestions === ($this->suggestions[$input] ?? null)) {
            return false;
        }
        if (null === $suggestions) {
            unset($this->suggestions[$input]);
        } else {
            $this->suggestions[$input] = $suggestions;
        }

        return true;
    }

    public function completion(\Dom\Element $input): ?string
    {
        return Datalist::completion($input, $this->form->rawValue($input), $this->suggestions[$input] ?? null);
    }

    public function activeCompletion(\Dom\Element $input): ?string
    {
        if ('input' !== $input->localName || null === $completion = $this->completion($input)) {
            return null;
        }
        $value = $this->form->rawValue($input);
        $maxLength = trim($input->getAttribute('maxlength') ?? '');
        if (ctype_digit($maxLength) && Utf16::length($value) >= (int) $maxLength || \strlen($value) + \strlen($completion) > $this->maxTextBytes) {
            return null;
        }
        [$anchor, $caret] = $this->form->editor($input)->getSelection();

        return $anchor === $caret && $caret === preg_match_all('/\\X/u', $value) ? $completion : null;
    }

    public function hasSuggestionSource(\Dom\Element $input): bool
    {
        return Datalist::hasSource($input, $this->suggestions[$input] ?? null);
    }

    /** @return list<string> */
    public function suggestionMatches(\Dom\Element $input, bool $all = false): array
    {
        return Datalist::matches($input, $this->form->rawValue($input), $this->suggestions[$input] ?? null, $all || $this->isSuggestionPicker($input) && $this->suggestionPicker['all']);
    }

    /**
     * @psalm-assert-if-true !null $this->suggestionPicker
     */
    public function isSuggestionPicker(\Dom\Element $input): bool
    {
        return ($this->suggestionPicker['owner'] ?? null) === $input;
    }

    public function isPickerLayer(\Dom\Element $layer): bool
    {
        return 'select' === $layer->localName || $this->isSuggestionPicker($layer);
    }

    public function suggestionOwner(): ?\Dom\Element
    {
        return $this->suggestionPicker['owner'] ?? null;
    }

    public function activeSuggestion(): ?string
    {
        return $this->suggestionPicker['active'] ?? null;
    }

    public function pressedSuggestion(): ?string
    {
        return $this->suggestionPicker['pressed'] ?? null;
    }

    public function pressSuggestion(string $suggestion): void
    {
        if (null !== $this->suggestionPicker) {
            $this->suggestionPicker['pressed'] = $suggestion;
            $this->suggestionPicker['active'] = $suggestion;
        }
    }

    public function releaseSuggestion(): ?string
    {
        if (null === $this->suggestionPicker) {
            return null;
        }
        $pressed = $this->suggestionPicker['pressed'];
        $this->suggestionPicker['pressed'] = null;

        return $pressed;
    }

    public function setActiveSuggestion(string $suggestion): bool
    {
        if (null === $this->suggestionPicker || $this->suggestionPicker['active'] === $suggestion) {
            return false;
        }
        $this->suggestionPicker['active'] = $suggestion;

        return true;
    }

    public function moveSuggestion(\Dom\Element $input, bool $backward): ?string
    {
        $matches = $this->suggestionMatches($input);
        if (!$matches || !$this->isSuggestionPicker($input)) {
            return null;
        }
        $index = array_search($this->suggestionPicker['active'], $matches, true);
        $index = false === $index ? 0 : $index;
        $index = ($index + ($backward ? -1 : 1) + \count($matches)) % \count($matches);

        return $this->suggestionPicker['active'] = $matches[$index];
    }

    public function restartSuggestions(\Dom\Element $input): bool
    {
        if (!$this->isSuggestionPicker($input)) {
            return false;
        }
        $this->suggestionPicker['all'] = false;
        $this->suggestionPicker['pressed'] = null;
        $matches = $this->suggestionMatches($input);
        if (!$matches) {
            return false;
        }
        $this->suggestionPicker['active'] = $matches[0];
        $this->scroll[$input] = 0.0;

        return true;
    }

    public function refreshSuggestionLayer(\Dom\Element $layer, bool $eligible): bool
    {
        if (!$this->isSuggestionPicker($layer)) {
            return false;
        }
        if (!$eligible || !$matches = $this->suggestionMatches($layer)) {
            unset($this->scroll[$layer]);

            return false;
        }
        if (!\in_array($this->suggestionPicker['active'], $matches, true)) {
            $this->suggestionPicker['active'] = $matches[0];
        }
        if (!\in_array($this->suggestionPicker['pressed'], $matches, true)) {
            $this->suggestionPicker['pressed'] = null;
        }

        return true;
    }

    public function activeOption(\Dom\Element $select): ?\Dom\Element
    {
        return $this->options[$select] ?? null;
    }

    public function setActiveOption(\Dom\Element $select, \Dom\Element $option): void
    {
        $this->options[$select] = $option;
    }

    public function activateListBox(\Dom\Element $select): void
    {
        $options = SelectOptions::options($select);
        if (!\in_array($this->options[$select] ?? null, $options, true)) {
            $active = $this->form->selectedOptions($select)[0] ?? ($options[0] ?? null);
            if (null !== $active) {
                $this->options[$select] = $active;
            }
        }
    }

    /**
     * @param \Closure(): RenderingResult $render
     */
    public function moveOption(\Dom\Element $select, string $key, \Closure $render): ?\Dom\Element
    {
        $options = SelectOptions::options($select);
        if (!$options) {
            return null;
        }
        $index = array_search($this->options[$select] ?? null, $options, true);
        $index = false === $index ? 0 : $index;
        $index = match ($key) {
            'Home' => 0,
            'End' => \count($options) - 1,
            'ArrowUp' => ($index - 1 + \count($options)) % \count($options),
            'PageUp', 'ArrowLeft' => $this->pageOptionIndex($select, $options, $index, true, true, $render()),
            'PageDown', 'ArrowRight' => $this->pageOptionIndex($select, $options, $index, false, true, $render()),
            default => ($index + 1) % \count($options),
        };

        return $this->options[$select] = $options[$index];
    }

    /** @param list<\Dom\Element> $options */
    public function pageOptionIndex(\Dom\Element $select, array $options, int $index, bool $backward, bool $picker, RenderingResult $result): int
    {
        $geometry = $result->getScrollGeometry($select, $picker ? 'picker' : null);
        $visible = [];
        if (null !== $geometry) {
            foreach ($options as $position => $option) {
                $bounds = $result->getBounds($option)[0] ?? null;
                if (null !== $bounds && $bounds->y >= $geometry->port->y - 1e-9 && $bounds->y + $bounds->height <= $geometry->port->y + $geometry->port->height + 1e-9) {
                    $visible[] = $position;
                }
            }
        }
        $next = $visible ? ($backward ? min($visible) - 1 : max($visible) + 1) : $index + ($backward ? -1 : 1);

        return max(0, min(\count($options) - 1, $next));
    }

    /** @param list<string> $matches */
    public function open(\Dom\Element $select, bool $input, array $matches, bool $all): void
    {
        if ($input) {
            $this->suggestionPicker = ['owner' => $select, 'active' => $matches[0], 'all' => $all, 'pressed' => null];
        } else {
            $options = SelectOptions::options($select);
            if ($options) {
                $this->options[$select] = $this->form->selectedOptions($select)[0] ?? $options[0];
            }
        }
        $this->scroll[$select] = 0.0;
        $this->topLayer->registerCloseWatcher($select, false);
        $this->topLayer->push($select);
    }

    public function close(\Dom\Element $select): void
    {
        unset($this->options[$select], $this->scroll[$select]);
    }

    public function forgetLayer(\Dom\Element $element): void
    {
        if ($this->isSuggestionPicker($element)) {
            $this->suggestionPicker = null;
        }
    }

    public function setScroll(\Dom\Element $element, float $offset): void
    {
        $this->scroll[$element] = $offset;
    }

    public function revealOption(\Dom\Element $select, \Dom\Element $option, RenderingResult $result): bool
    {
        return $this->revealBounds($select, $result, $result->getBounds($option)[0] ?? null);
    }

    public function revealSuggestion(\Dom\Element $input, ?string $value, RenderingResult $result): bool
    {
        $value ??= $this->suggestionPicker['active'] ?? null;
        $pending = [$result->getLayout()];
        while ($pending) {
            $fragment = array_pop($pending);
            if ($fragment->node === $input && 'suggestion' === $fragment->pseudoElement && ($fragment->style['-renderer-suggestion-value'] ?? null) === $value) {
                return $this->revealBounds($input, $result, $fragment->bounds);
            }
            foreach ($fragment->children as $child) {
                $pending[] = $child;
            }
        }

        return false;
    }

    public function contributeLayer(\Dom\Element $element, int $layer, array &$state): bool
    {
        if (!$this->isPickerLayer($element)) {
            return false;
        }
        $state['picker-open'] = true;
        $state['picker-layer'] = $layer;
        $state['picker-scroll-y'] = $this->scroll[$element] ?? 0.0;
        if ($this->isSuggestionPicker($element)) {
            $state['picker-items'] = $this->suggestionMatches($element);
            $state['picker-active-value'] = $this->suggestionPicker['active'];
        }

        return true;
    }

    public function contributeOption(\Dom\Element $element, ?\Dom\Element $focused, array &$state): void
    {
        if ('option' === $element->localName && null !== $select = $element->closest('select')) {
            if (($this->options[$select] ?? null) === $element && ($focused === $select || !SelectOptions::isListBox($select))) {
                $state[] = 'picker-active';
            }
        }
    }

    public function pruneDetached(): void
    {
        foreach ([$this->suggestions, $this->options, $this->scroll] as $storage) {
            $detached = [];
            foreach ($storage as $element) {
                if (!$this->composition->containsElement($element)) {
                    $detached[] = $element;
                }
            }
            foreach ($detached as $element) {
                unset($storage[$element]);
            }
        }
    }

    private function revealBounds(\Dom\Element $select, RenderingResult $result, ?Rect $bounds): bool
    {
        $geometry = $result->getScrollGeometry($select, 'picker');
        if (null === $geometry || null === $bounds) {
            return false;
        }
        $offset = $geometry->offsetY;
        if ($bounds->y < $geometry->port->y) {
            $offset -= $geometry->port->y - $bounds->y;
        } elseif ($bounds->y + $bounds->height > $geometry->port->y + $geometry->port->height) {
            $offset += $bounds->y + $bounds->height - $geometry->port->y - $geometry->port->height;
        }
        $offset = max(0.0, min($geometry->maxY, $offset));
        if ($offset === ($this->scroll[$select] ?? 0.0)) {
            return false;
        }
        $this->scroll[$select] = $offset;

        return true;
    }
}
