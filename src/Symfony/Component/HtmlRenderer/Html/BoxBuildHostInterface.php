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

use Symfony\Component\HtmlRenderer\Layout\Box;

/**
 * @internal
 */
interface BoxBuildHostInterface
{
    public function read(string $kind, \Dom\Element $element, mixed $argument): mixed;

    public function impure(): void;

    /** @return array<string, string> */
    public function usedStyle(\Dom\Node $node, string $role = ''): array;

    /** @return array<string, string> */
    public function lineHeightStyle(array $style, \Dom\Element $element, ?string $role = null): array;

    public function buildOption(\Dom\Element $option, array $inherited, int $depth): Box;
}
