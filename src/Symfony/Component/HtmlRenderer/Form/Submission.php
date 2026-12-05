<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Form;

/** @internal Shared HTML submission rules; control state and application data mapping belong to callers. */
final class Submission
{
    public static function isSubmitButton(\Dom\Element $control): bool
    {
        $type = strtolower($control->getAttribute('type') ?? '');

        return match (strtolower($control->localName)) {
            'button' => !\in_array($type, ['button', 'reset'], true),
            'input' => \in_array($type, ['submit', 'image'], true),
            default => false,
        };
    }

    /**
     * @param iterable<\Dom\Element> $controls Controls identifying the active native tree scopes
     *
     * @return array{forms: list<\Dom\Element>, buttons: array<int, \Dom\Element>}
     */
    public static function defaultButtons(iterable $controls): array
    {
        $forms = [];
        $buttons = [];
        $scopes = [];
        foreach ($controls as $control) {
            $root = \Symfony\Component\HtmlRenderer\Html\TreeScope::root($control);
            if (isset($scopes[spl_object_id($root)]) || !$root instanceof \Dom\Document && !$root instanceof \Dom\DocumentFragment && !$root instanceof \Dom\Element) {
                continue;
            }
            $scopes[spl_object_id($root)] = $root;
            foreach ($root->querySelectorAll('button, input') as $candidate) {
                if (!self::isSubmitButton($candidate) || null === $form = ControlState::formOwner($candidate)) {
                    continue;
                }
                $id = spl_object_id($form);
                if (!isset($buttons[$id])) {
                    // Native DOM ownership does not keep PHP wrapper identities alive.
                    $forms[] = $form;
                    $buttons[$id] = $candidate;
                }
            }
        }

        return $buttons ? ['forms' => $forms, 'buttons' => $buttons] : ['forms' => [], 'buttons' => []];
    }

    /** @return iterable<\Dom\Element> */
    public static function controls(\Dom\Element $form, string $selector = 'input, textarea, select, button'): iterable
    {
        $root = \Symfony\Component\HtmlRenderer\Html\TreeScope::root($form);
        if (!$root instanceof \Dom\Document && !$root instanceof \Dom\DocumentFragment && !$root instanceof \Dom\Element) {
            return;
        }
        foreach ($root->querySelectorAll($selector) as $control) {
            if (ControlState::formOwner($control) === $form) {
                yield $control;
            }
        }
    }

    public static function blocksImplicitSubmission(\Dom\Element $control): bool
    {
        // Unknown input types use the Text state. These are the valid non-blocking states.
        return 'input' === $control->localName && !\in_array(strtolower($control->getAttribute('type') ?? 'text'), ['hidden', 'range', 'color', 'checkbox', 'radio', 'file', 'submit', 'image', 'reset', 'button'], true);
    }

    /**
     * @param string|list<string> $value The caller's current value, or an empty list for an unchecked/unsuccessful control
     *
     * @return array<string|int, string|list<string>>
     */
    public static function values(\Dom\Element $control, string|array $value, ?\Dom\Element $submitter = null): array
    {
        $tag = strtolower($control->localName);
        $type = \in_array($tag, ['input', 'button'], true) ? strtolower($control->getAttribute('type') ?? '') : '';
        if (!\in_array($tag, ['input', 'button', 'textarea', 'select'], true) || \in_array($type, ['button', 'reset'], true) || self::isSubmitButton($control) && $control !== $submitter) {
            return [];
        }
        $name = $control->getAttribute('name') ?? '';
        if ('input' === $tag && 'image' === $type) {
            $prefix = '' === $name ? '' : $name.'.';

            // Programmatic/keyboard submission has no captured image coordinate.
            return [$prefix.'x' => '0', $prefix.'y' => '0'];
        }

        return '' !== $name && [] !== $value ? [$name => $value] : [];
    }

    /**
     * @return array{string, 'get'|'post'|'dialog'}
     */
    public static function settings(\Dom\Element $form, ?\Dom\Element $submitter = null, bool $trimMethodWhitespace = false): array
    {
        $action = $submitter?->getAttribute('formaction') ?? $form->getAttribute('action') ?? '';
        $method = $submitter?->getAttribute('formmethod') ?? $form->getAttribute('method') ?? '';
        $method = strtolower($trimMethodWhitespace ? trim($method) : $method);

        return [$action, \in_array($method, ['post', 'dialog'], true) ? $method : 'get'];
    }
}
