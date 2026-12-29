<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Resource;

use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;

/**
 * @internal
 */
final class LocalFile
{
    public static function read(string $file, string $href): ?string
    {
        $size = filesize($file);
        if (false === $size) {
            return null;
        }
        if ($size <= ResourceLoader::MAX_BYTES) {
            $data = file_get_contents($file, false, null, 0, ResourceLoader::MAX_BYTES + 1);
            if (false === $data) {
                return null;
            }
            if (\strlen($data) <= ResourceLoader::MAX_BYTES) {
                return $data;
            }
        }

        throw new InvalidArgumentException(\sprintf('The resource "%s" is larger than %d bytes.', $href, ResourceLoader::MAX_BYTES));
    }
}
