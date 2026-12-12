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

use Symfony\Component\HtmlRenderer\Html\TreeScope;
use Symfony\Component\HtmlRenderer\Resource\UrlResolver;

/** @internal Shared HTML submission rules; control state and application data mapping belong to callers. */
final class Submission
{
    public static function isSubmitButton(\Dom\Element $control): bool
    {
        $type = strtolower($control->getAttribute('type') ?? '');

        return match (strtolower($control->localName)) {
            'button' => match ($type) {
                'submit' => true,
                'button', 'reset' => false,
                default => !$control->hasAttribute('command') && !$control->hasAttribute('commandfor') && 'select' !== $control->parentElement?->localName,
            },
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
            $root = TreeScope::root($control);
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
        $root = TreeScope::root($form);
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
     * @param string|list<string>      $value The caller's current value, or an empty list for an unchecked/unsuccessful control
     * @param array{float, float}|null $point
     *
     * @return array<string|int, string|list<string>>
     */
    public static function values(\Dom\Element $control, string|array $value, ?\Dom\Element $submitter = null, ?array $point = null): array
    {
        $tag = strtolower($control->localName);
        if (null !== $control->closest('datalist') || !\in_array($tag, ['input', 'button', 'textarea', 'select'], true)) {
            return [];
        }

        $type = 'input' === $tag ? strtolower($control->getAttribute('type') ?? '') : '';
        $isButton = 'button' === $tag || \in_array($type, ['button', 'reset', 'submit', 'image'], true);
        if ($isButton && ($control !== $submitter || !self::isSubmitButton($control))) {
            return [];
        }

        $name = $control->getAttribute('name') ?? '';
        if ('input' === $tag && 'image' === $type) {
            $prefix = '' === $name ? '' : $name.'.';

            return [$prefix.'x' => (string) (int) floor($point[0] ?? 0.0), $prefix.'y' => (string) (int) floor($point[1] ?? 0.0)];
        }

        return '' !== $name && [] !== $value ? [$name => $value] : [];
    }

    /**
     * @return array{string, 'get'|'post'|'dialog'}
     */
    public static function settings(\Dom\Element $form, ?\Dom\Element $submitter = null): array
    {
        $owner = $submitter?->hasAttribute('formaction') ? $submitter : $form;
        $action = self::action($owner->getAttribute($owner === $form ? 'action' : 'formaction') ?? '', $owner);
        $method = $submitter?->getAttribute('formmethod') ?? $form->getAttribute('method') ?? '';
        $method = strtolower($method);

        return [$action, \in_array($method, ['post', 'dialog'], true) ? $method : 'get'];
    }

    private static function action(string $action, \Dom\Element $owner): string
    {
        if ('' === $action) {
            $documentUri = $owner->ownerDocument->documentURI ?? '';

            return 'about:blank' === $documentUri ? '' : $documentUri;
        }

        $base = UrlResolver::baseOf($owner);
        $reference = trim($action, " \t\n\f\r");
        if ('' !== $reference && !str_starts_with($reference, '#')) {
            return UrlResolver::resolve($reference, $base);
        }
        $base = explode('#', $base, 2)[0];

        return '' === $base || 'about:blank' === $base ? $reference : $base.$reference;
    }
}
