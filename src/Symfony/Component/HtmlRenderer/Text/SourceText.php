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

use Symfony\Component\HtmlRenderer\Layout\Box;

/** @internal */
final class SourceText
{
    /**
     * @param list<Box>                      $children
     * @param \SplObjectStorage<Box, string> $sourceTexts
     *
     * @return array{string, list<array{Box, string, int}>}
     */
    public static function collect(array $children, \SplObjectStorage $sourceTexts): array
    {
        $source = '';
        $texts = [];
        self::append($children, $sourceTexts, $source, $texts);

        return [$source, $texts];
    }

    /**
     * @param list<Box>                      $boxes
     * @param \SplObjectStorage<Box, string> $sourceTexts
     * @param list<array{Box, string, int}>  $texts
     */
    private static function append(array $boxes, \SplObjectStorage $sourceTexts, string &$source, array &$texts): void
    {
        foreach ($boxes as $box) {
            if ('line-break' === $box->display) {
                $source .= "\n";
            } elseif (null === $box->pseudoElement && null === $box->topLayer && \in_array($box->display, ['inline', 'contents'], true)) {
                if (isset($sourceTexts[$box])) {
                    $text = $sourceTexts[$box];
                    $texts[] = [$box, $text, \strlen($source)];
                    $source .= $text;
                } else {
                    self::append($box->children, $sourceTexts, $source, $texts);
                }
            } else {
                $source .= "\0";
            }
        }
    }
}
