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
final class TextIndent
{
    /** @return array{string, bool, bool}|null */
    public static function parse(string $value): ?array
    {
        $length = null;
        $flags = [];
        foreach (ValueTokenizer::split(trim($value)) as $part) {
            $keyword = strtolower($part);
            if (\in_array($keyword, ['hanging', 'each-line'], true)) {
                if (isset($flags[$keyword])) {
                    return null;
                }
                $flags[$keyword] = true;
            } elseif (null !== $length) {
                return null;
            } else {
                $length = $part;
            }
        }

        return null === $length ? null : [$length, isset($flags['hanging']), isset($flags['each-line'])];
    }
}
