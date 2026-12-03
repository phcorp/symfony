<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Internal;

use Symfony\Component\Tui\Widget\Util\StringUtils;

/** @internal OSC 8 terminal protocol; contains no document or text layout policy. */
final class TerminalHyperlink
{
    public const FRAGMENT_LINK = 'tui-fragment';

    public static function opening(string $href, string $id): ?string
    {
        $target = StringUtils::stripControlBytes(StringUtils::sanitizeUtf8(trim($href)));
        if (preg_match('~^(?:https?|mailto|file|ftp|sftp|ssh):~i', $target)) {
            return "\x1b]8;id=".$id.';'.$target."\x07";
        }
        if (null !== $fragment = FragmentLink::target($href)) {
            return "\x1b]8;".self::FRAGMENT_LINK.':id='.$id.';'.$fragment."\x07";
        }

        return null;
    }
}
