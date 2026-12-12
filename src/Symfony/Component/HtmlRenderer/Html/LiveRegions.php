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

use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Layout\Containment;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\RenderingResult;

/** @internal Logical source notifications, not a screen-reader or speech model. */
final class LiveRegions
{
    private const RECORD_BYTES = 256;
    private const WALK_BYTES = 128;
    private const POINTER_BYTES = 32;

    /**
     * @param array<int, array{\Dom\Element, string, string, string}> $previous
     *
     * @return array{array<int, array{\Dom\Element, string, string, string}>, list<array{\Dom\Element, string, string, string}>}
     */
    public static function update(\Dom\HTMLDocument $document, RenderingResult $result, array $previous, int $budget, ?array $view = null): array
    {
        $root = $view['document'] ?? $document;
        if (null === $root->querySelector('[aria-live="polite"], [aria-live="assertive"], [role="status"]:not([aria-live]), [role="alert"]:not([aria-live]), [role="log"]:not([aria-live])')) {
            return [[], []];
        }
        $opaque = self::opaque($result->getLayout(), $budget);
        $next = $exposed = $preserved = [];
        $state = ['owner' => null, 'blocked' => false, 'visible' => true, 'style' => [], 'hash' => null];
        self::reserve($budget, self::WALK_BYTES);
        $pending = [['node' => $root, 'state' => $state, 'exit' => false]];
        while ($pending) {
            $entry = array_pop($pending);
            if ($entry['exit']) {
                if (null !== $entry['hash']) {
                    $digest = hash_final($entry['hash']);
                    if (null !== $entry['new-owner']) {
                        $next[$entry['new-owner']][3] = $digest;
                    }
                    if (null !== $entry['parent-hash']) {
                        hash_update($entry['parent-hash'], $digest);
                    }
                }
                $budget += self::WALK_BYTES;

                continue;
            }
            $node = $entry['node'];
            $state = $entry['state'];
            $source = $view['owners'][$node] ?? $node;
            if ($source instanceof \Dom\Text) {
                $raw = $source->textContent;
                if (null !== $state['hash']) {
                    hash_update($state['hash'], 'text:'.\strlen($raw).':');
                    hash_update($state['hash'], $raw);
                }
                if (null !== $state['owner'] && !$state['blocked'] && $state['visible']) {
                    self::reserve($budget, \strlen($raw));
                    self::append($next[$state['owner']][1], $raw, $state['style']);
                }
                $budget += self::WALK_BYTES;

                continue;
            }
            $newOwner = null;
            $skip = false;
            $parentHash = $state['hash'];
            if ($source instanceof \Dom\Element) {
                $style = $result->getComputedStyle($source) ?: $state['style'];
                $state['style'] = $style;
                $state['visible'] = !\in_array($style['visibility'] ?? 'visible', ['hidden', 'collapse'], true);
                $state['blocked'] = $state['blocked'] || $source->hasAttribute('inert') || 'true' === strtolower(trim($source->getAttribute('aria-hidden') ?? '')) || 'none' === ($style['display'] ?? '') || Containment::skipsContents($style);
                $skip = isset($opaque[spl_object_id($source)]) || \in_array($source->localName, ['script', 'style', 'template', 'input', 'textarea', 'select', 'img', 'svg', 'canvas', 'video', 'audio', 'iframe', 'object', 'embed'], true);
                if ($skip) {
                    $state['blocked'] = true;
                }
                $policy = self::politeness($source);
                if ($source->hasAttribute('aria-live') || \in_array($source->getAttribute('role'), ['status', 'alert', 'log'], true)) {
                    $state['owner'] = null;
                    if (null !== $policy && !$state['blocked']) {
                        self::reserve($budget, self::RECORD_BYTES);
                        $newOwner = $state['owner'] = spl_object_id($source);
                        $next[$newOwner] = [$source, '', $policy, ''];
                        $exposed[$newOwner] = $state['visible'];
                        $preserved[$newOwner] = \in_array(self::collapse($style), ['preserve', 'break-spaces', 'preserve-spaces'], true);
                    }
                }
                if (null !== $state['owner'] && !$state['blocked'] && $state['visible']) {
                    $exposed[$state['owner']] = true;
                    if ('br' === $source->localName) {
                        self::reserve($budget, 1);
                        $next[$state['owner']][1] .= "\n";
                    }
                }
            }
            $hash = null;
            if (null !== $parentHash || null !== $newOwner) {
                $hash = hash_init('xxh128');
                hash_update($hash, $source instanceof \Dom\Element ? 'element:'.$source->localName : 'node');
            }
            $state['hash'] = $hash;
            $pending[] = ['exit' => true, 'hash' => $hash, 'parent-hash' => $parentHash, 'new-owner' => $newOwner];
            if (!$skip && (!$state['blocked'] || null !== $hash)) {
                $summary = $source instanceof \Dom\Element && 'details' === $source->localName && !$source->hasAttribute('open') && $node instanceof \Dom\Element ? Details::summary($node) : null;
                $closedDetails = $source instanceof \Dom\Element && 'details' === $source->localName && !$source->hasAttribute('open');
                for ($child = $node->lastChild; null !== $child; $child = $child->previousSibling) {
                    self::reserve($budget, self::WALK_BYTES);
                    $childState = $state;
                    if ($closedDetails && $child !== $summary) {
                        $childState['blocked'] = true;
                    }
                    $pending[] = ['node' => $child, 'state' => $childState, 'exit' => false];
                }
            }
        }
        $events = [];
        foreach ($next as $id => $record) {
            if (!$exposed[$id]) {
                unset($next[$id]);

                continue;
            }
            if (!$preserved[$id]) {
                $next[$id][1] = trim($record[1]);
            }
            $old = $previous[$id] ?? null;
            if (null !== $old && $old[0] === $record[0] && $old[3] !== $record[3] && $old[1] !== $next[$id][1]) {
                self::reserve($budget, self::RECORD_BYTES);
                $events[] = [$record[0], $old[1], $next[$id][1], $record[2]];
            }
        }

        return [$next, $events];
    }

    public static function politeness(\Dom\Element $element): ?string
    {
        $live = $element->getAttribute('aria-live');

        return match (true) {
            'assertive' === $live, null === $live && 'alert' === $element->getAttribute('role') => 'assertive',
            'polite' === $live, null === $live && \in_array($element->getAttribute('role'), ['status', 'log'], true) => 'polite',
            default => null,
        };
    }

    /** @return array<int, \Dom\Element> */
    private static function opaque(Fragment $root, int &$budget): array
    {
        $opaque = [];
        self::reserve($budget, self::POINTER_BYTES);
        $pending = [$root];
        while ($pending) {
            $fragment = array_pop($pending);
            $budget += self::POINTER_BYTES;
            if (null !== $fragment->content && $fragment->node instanceof \Dom\Element && !isset($opaque[$id = spl_object_id($fragment->node)])) {
                self::reserve($budget, self::RECORD_BYTES);
                $opaque[$id] = $fragment->node;
            }
            foreach ($fragment->children as $child) {
                self::reserve($budget, self::POINTER_BYTES);
                $pending[] = $child;
            }
        }

        return $opaque;
    }

    private static function append(string &$text, string $raw, array $style): void
    {
        $mode = self::collapse($style);
        $raw = match ($mode) {
            'preserve', 'break-spaces' => str_replace(["\r\n", "\r"], "\n", $raw),
            'preserve-breaks' => preg_replace('/[\t\f ]+/', ' ', str_replace(["\r\n", "\r"], "\n", $raw)) ?? $raw,
            'preserve-spaces' => preg_replace('/\r\n|[\t\r\n]/', ' ', $raw) ?? $raw,
            default => preg_replace('/[\t\r\n\f ]+/', ' ', $raw) ?? $raw,
        };
        if (!\in_array($mode, ['preserve', 'break-spaces', 'preserve-spaces'], true) && str_ends_with($text, ' ') && str_starts_with($raw, ' ')) {
            $raw = substr($raw, 1);
        }
        $text .= $raw;
    }

    private static function collapse(array $style): string
    {
        return $style['white-space-collapse'] ?? match ($style['white-space'] ?? 'normal') {
            'pre', 'pre-wrap', 'break-spaces' => 'preserve',
            'pre-line' => 'preserve-breaks',
            default => 'collapse',
        };
    }

    private static function reserve(int &$remaining, int $bytes): void
    {
        if ($bytes > $remaining) {
            throw new LengthException('Live-region notifications exceed the configured text-resource limit.');
        }
        $remaining -= $bytes;
    }
}
