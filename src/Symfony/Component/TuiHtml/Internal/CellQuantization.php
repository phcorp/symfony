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

/**
 * Rounds used device-space advances; no CSS parsing or unit resolution.
 *
 * @experimental
 *
 * @internal
 */
final class CellQuantization
{
    public const MAX_CELLS = 10000;

    public static function quantize(float $cells, bool $whole = false): int
    {
        if (is_nan($cells)) {
            return 0;
        }
        $cells = max(-self::MAX_CELLS, min(self::MAX_CELLS, $cells));
        if ($whole) {
            return (int) ($cells < 0 ? -floor(-$cells + .25) : floor($cells + .25));
        }
        $rounded = (int) round($cells);

        return 0 === $rounded && $cells > 0 ? 1 : $rounded;
    }
}
