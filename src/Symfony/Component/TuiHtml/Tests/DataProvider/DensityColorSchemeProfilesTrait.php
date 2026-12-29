<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\DataProvider;

use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;

trait DensityColorSchemeProfilesTrait
{
    public static function profiles(): iterable
    {
        foreach (Density::cases() as $density) {
            foreach (ColorScheme::cases() as $scheme) {
                yield $density->value.' '.$scheme->value => [$density, $scheme];
            }
        }
    }
}
