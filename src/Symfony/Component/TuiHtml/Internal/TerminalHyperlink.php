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

/**
 * OSC 8 terminal protocol; contains no document or text layout policy.
 *
 * @experimental
 *
 * @internal
 */
final class TerminalHyperlink
{
    public const FRAGMENT_LINK = 'tui-fragment';

    /**
     * The target of an OSC 8 hyperlink sequence ended by BEL or ST, an empty string for the one closing a link, null
     * for another sequence.
     */
    public static function hrefOf(string $code): ?string
    {
        return preg_match('/^\x1b\]8;[^;]*;(.*?)(?:\x07|\x1b\\\\)$/s', $code, $match) ? $match[1] : null;
    }

    public static function opening(string $href, string $id): ?string
    {
        $target = StringUtils::stripControlBytes(StringUtils::sanitizeUtf8(trim($href)));
        if (preg_match('~^(?:https?|mailto|file|ftp|sftp|ssh):~i', $target)) {
            return "\x1b]8;".('' === $id ? '' : 'id='.$id).';'.$target."\x07";
        }
        if (null !== $fragment = FragmentLink::target($href)) {
            return "\x1b]8;".self::FRAGMENT_LINK.':id='.$id.';'.$fragment."\x07";
        }

        return null;
    }
}
