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

use Symfony\Component\TuiHtml\Style\Density;

trait RegularCondensedDensitiesTrait
{
    public static function densities(): iterable
    {
        yield 'regular' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
