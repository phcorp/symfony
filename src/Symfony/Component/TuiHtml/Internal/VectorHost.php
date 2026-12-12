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
 * @experimental
 *
 * @internal
 */
interface VectorHost
{
    public function referenced(\Dom\Element $element): ?\Dom\Element;

    /**
     * @return array<string, string>
     */
    public function properties(\Dom\Element $element): array;

    /**
     * @return list<array{points: list<array{float, float}>, closed: bool}>|null
     */
    public function geometry(\Dom\Element $element, string $tag): ?array;

    public function step(): bool;

    public function spend(int $points): void;
}
