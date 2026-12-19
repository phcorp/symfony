<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Layout\ContainerMap;

class ContainerMapTest extends TestCase
{
    public function testAFrameIsConfirmedByWhatItLookedUp()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="a"></div><p id="b"></p><p id="c"></p>');
        [$container, $paragraph, $other] = [$document->getElementById('a'), $document->getElementById('b'), $document->getElementById('c')];
        $map = $this->map([$container, ['style' => ['container-type' => 'inline-size'], 'width' => 100.0]], [$paragraph, ['style' => ['color' => 'black'], 'scroll' => []]]);
        $map[$container];
        $map->value($paragraph, 'scroll');
        isset($map[$other]);

        self::assertTrue($map->readsTheSameIn($this->map([$container, ['style' => ['container-type' => 'inline-size'], 'width' => 100.0]], [$paragraph, ['style' => ['color' => 'blue'], 'scroll' => []]])), 'A value that was not looked up changed');
        self::assertFalse($map->readsTheSameIn($this->map([$container, ['style' => ['container-type' => 'inline-size'], 'width' => 120.0]], [$paragraph, ['style' => ['color' => 'black'], 'scroll' => []]])), 'A looked-up entry changed');
        self::assertFalse($map->readsTheSameIn($this->map([$container, ['style' => ['container-type' => 'inline-size'], 'width' => 100.0]], [$paragraph, ['style' => ['color' => 'black'], 'scroll' => ['target-current' => true]]])), 'A looked-up value changed');
        self::assertFalse($map->readsTheSameIn($this->map([$container, ['style' => ['container-type' => 'inline-size'], 'width' => 100.0]], [$paragraph, ['style' => ['color' => 'black'], 'scroll' => []]], [$other, ['style' => []]])), 'An element looked up in vain came');
        self::assertFalse($map->readsTheSameIn($this->map([$container, ['style' => ['container-type' => 'inline-size'], 'width' => 100]], [$paragraph, ['scroll' => []]])), 'An integer is not the float it equals');
    }

    /**
     * @param array{\Dom\Element, array<string, mixed>} ...$entries
     */
    private function map(array ...$entries): ContainerMap
    {
        $map = new ContainerMap();
        foreach ($entries as [$element, $entry]) {
            $map[$element] = $entry;
        }

        return $map;
    }
}
