<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\BrowserReference;

final class PixelComparison
{
    public static function matches(array $actual, array $probe): bool
    {
        $expected = $probe['rgba'];
        if ($actual === $expected) {
            return true;
        }
        $control = $probe['opacityControl'] ?? null;
        if (null === $control || 'isolated-solid-group' !== ($control['kind'] ?? null) || $control['opacity'] <= 0 || $control['opacity'] >= 1 || $control['isolated'] !== $expected || $actual[3] !== $expected[3]) {
            return false;
        }
        // Chrome Canvas must independently reproduce the DOM screenshot before a
        // one-byte RGB rounding allowance applies to this fractional group probe.
        foreach ([0, 1, 2] as $channel) {
            if (abs($actual[$channel] - $expected[$channel]) > 1) {
                return false;
            }
        }

        return true;
    }
}
