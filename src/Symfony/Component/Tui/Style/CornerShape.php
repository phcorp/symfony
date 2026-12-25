<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Style;

/**
 * The shape of a corner of a border, like CSS border-radius and corner-shape.
 *
 * @experimental
 */
enum CornerShape: string
{
    /** A light corner drawn rounded, like ╭ */
    case Round = 'round';
    /** A corner drawn as a diagonal line, like ╱ */
    case Bevel = 'bevel';
}
