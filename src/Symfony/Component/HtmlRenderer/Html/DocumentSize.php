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

/** @internal */
final class DocumentSize
{
    public static function assert(int $bytes, int $limit): void
    {
        if ($bytes > $limit) {
            throw new LengthException('The document exceeds the configured size limit.');
        }
    }

    public static function serialize(\Dom\HTMLDocument $document, int $limit): string
    {
        $serialized = $document->saveHtml();
        self::assert(\strlen($serialized), $limit);

        return $serialized;
    }

    public static function parsedLimit(int $maxBytes, int $sourceBytes, int $serializedBytes): int
    {
        $overhead = min(max(0, $serializedBytes - $sourceBytes), intdiv($sourceBytes, 4) + 1024);

        return $maxBytes > \PHP_INT_MAX - $overhead ? \PHP_INT_MAX : $maxBytes + $overhead;
    }
}
