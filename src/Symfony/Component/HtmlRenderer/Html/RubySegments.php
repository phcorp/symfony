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

/** @internal */
final class RubySegments
{
    /**
     * Pairs the children of a ruby box like Chrome: each annotation takes the bases since the one before it, none when it
     * follows one, and the bases after the last annotation go without one; rb and rtc elements are plain bases.
     *
     * @return list<array{list<int>, int|null}>
     */
    public static function pair(array $roles, array $blank = []): array
    {
        $segments = [];
        $bases = [];
        foreach ($roles as $i => $role) {
            if (($blank[$i] ?? false) || 'none' === $role) {
                continue;
            }
            if ('ruby-text' === $role) {
                $segments[] = [$bases, $i];
                $bases = [];
                continue;
            }
            $bases[] = $i;
        }
        if ($bases) {
            $segments[] = [$bases, null];
        }

        return $segments;
    }
}
