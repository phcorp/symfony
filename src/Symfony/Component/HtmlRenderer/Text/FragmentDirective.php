<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Text;

/** @internal */
final class FragmentDirective
{
    public static function patterns(string $directives): array
    {
        $patterns = [];
        foreach (explode('&', $directives) as $directive) {
            if (!str_starts_with($directive, 'text=') || '' === $directive = substr($directive, 5)) {
                continue;
            }
            $parts = \array_map(rawurldecode(...), explode(',', $directive));
            $prefix = str_ends_with($parts[0], '-') && \count($parts) > 1 ? substr(array_shift($parts), 0, -1) : null;
            $suffix = str_starts_with($parts[\count($parts) - 1], '-') && \count($parts) > 1 ? substr(array_pop($parts), 1) : null;
            if (!\in_array(\count($parts), [1, 2], true) || \in_array('', [$parts[0], $parts[1] ?? 'x', $prefix ?? 'x', $suffix ?? 'x'], true)) {
                continue;
            }
            if (array_any([...$parts, $prefix ?? '', $suffix ?? ''], static fn (string $part): bool => !preg_match('//u', $part))) {
                continue;
            }
            $words = static fn (string $text): string => str_replace(' ', '\s+', preg_quote(trim((string) preg_replace('/\s+/u', ' ', $text)), '/'));
            $target = '(?<![\p{L}\p{N}_])'.$words($parts[0]).(isset($parts[1]) ? '.*?'.$words($parts[1]) : '').'(?![\p{L}\p{N}_])';
            $patterns[] = '/'.(null !== $prefix ? $words($prefix).'\s*' : '').'('.$target.')'.(null !== $suffix ? '\s*'.$words($suffix) : '').'/isu';
            if (\count($patterns) >= 16) {
                break;
            }
        }

        return $patterns;
    }
}
