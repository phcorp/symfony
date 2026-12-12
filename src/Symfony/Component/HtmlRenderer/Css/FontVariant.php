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

/** @internal */
final class FontVariant
{
    public static function caps(string $value): ?string
    {
        $value = strtolower(trim($value));

        return \in_array($value, ['normal', 'small-caps', 'all-small-caps', 'petite-caps', 'all-petite-caps', 'unicase', 'titling-caps'], true) ? $value : null;
    }

    public static function position(string $value): ?string
    {
        $value = strtolower(trim($value));

        return \in_array($value, ['normal', 'super', 'sub'], true) ? $value : null;
    }

    /** @return list<string>|null */
    public static function numeric(string $value): ?array
    {
        $tokens = preg_split('/\s+/', strtolower(trim($value))) ?: [];
        if (['normal'] === $tokens) {
            return [];
        }
        $groups = [];
        foreach ($tokens as $token) {
            $group = match ($token) {
                'lining-nums', 'oldstyle-nums' => 'figure',
                'proportional-nums', 'tabular-nums' => 'spacing',
                'diagonal-fractions', 'stacked-fractions' => 'fraction',
                'ordinal', 'slashed-zero' => $token,
                default => null,
            };
            if (null === $group || isset($groups[$group])) {
                return null;
            }
            $groups[$group] = $token;
        }

        return array_values($groups);
    }

    /** @return array{caps?: string, position?: string, numeric?: string}|null */
    public static function parse(string $value): ?array
    {
        $tokens = preg_split('/\s+(?![^(]*\))/', strtolower(trim($value))) ?: [];
        if (['normal'] === $tokens || ['none'] === $tokens) {
            return [];
        }
        $variant = [];
        $groups = [];
        foreach ($tokens as $token) {
            if (\in_array($token, ['small-caps', 'all-small-caps', 'petite-caps', 'all-petite-caps', 'unicase', 'titling-caps'], true)) {
                if (isset($variant['caps'])) {
                    return null;
                }
                $variant['caps'] = $token;
            } elseif ('super' === $token || 'sub' === $token) {
                if (isset($variant['position'])) {
                    return null;
                }
                $variant['position'] = $token;
            } elseif (\in_array($token, ['lining-nums', 'oldstyle-nums', 'proportional-nums', 'tabular-nums', 'diagonal-fractions', 'stacked-fractions', 'ordinal', 'slashed-zero'], true)) {
                $variant['numeric'] = ltrim(($variant['numeric'] ?? '').' '.$token);
            } else {
                $group = match ($token) {
                    'common-ligatures', 'no-common-ligatures' => 'common',
                    'discretionary-ligatures', 'no-discretionary-ligatures' => 'discretionary',
                    'historical-ligatures', 'no-historical-ligatures' => 'historical',
                    'contextual', 'no-contextual' => 'contextual',
                    'jis78', 'jis83', 'jis90', 'jis04', 'simplified', 'traditional' => 'east-asian',
                    'full-width', 'proportional-width' => 'width',
                    'emoji', 'text', 'unicode' => 'emoji',
                    'historical-forms', 'ruby' => $token,
                    default => null,
                };
                if (null === $group) {
                    if (!preg_match('/^(stylistic|styleset|character-variant|swash|ornaments|annotation)\([^()]*\)$/', $token, $function)) {
                        return null;
                    }
                    $group = 'alternate-'.$function[1];
                }
                if (isset($groups[$group])) {
                    return null;
                }
                $groups[$group] = true;
            }
        }

        if (isset($variant['numeric']) && null === self::numeric($variant['numeric'])) {
            return null;
        }

        return $variant;
    }
}
