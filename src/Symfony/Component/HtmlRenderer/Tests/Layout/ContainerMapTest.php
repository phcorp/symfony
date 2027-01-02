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

        $this->assertTrue($map->readsTheSameIn($this->map([$container, ['style' => ['container-type' => 'inline-size'], 'width' => 100.0]], [$paragraph, ['style' => ['color' => 'blue'], 'scroll' => []]])), 'A value that was not looked up changed');
        $this->assertFalse($map->readsTheSameIn($this->map([$container, ['style' => ['container-type' => 'inline-size'], 'width' => 120.0]], [$paragraph, ['style' => ['color' => 'black'], 'scroll' => []]])), 'A looked-up entry changed');
        $this->assertFalse($map->readsTheSameIn($this->map([$container, ['style' => ['container-type' => 'inline-size'], 'width' => 100.0]], [$paragraph, ['style' => ['color' => 'black'], 'scroll' => ['target-current' => true]]])), 'A looked-up value changed');
        $this->assertFalse($map->readsTheSameIn($this->map([$container, ['style' => ['container-type' => 'inline-size'], 'width' => 100.0]], [$paragraph, ['style' => ['color' => 'black'], 'scroll' => []]], [$other, ['style' => []]])), 'An element looked up in vain came');
        $this->assertFalse($map->readsTheSameIn($this->map([$container, ['style' => ['container-type' => 'inline-size'], 'width' => 100]], [$paragraph, ['scroll' => []]])), 'An integer is not the float it equals');
    }

    /**
     * Each test looked up through every element of a deep tree kept an answer for each element it passed: what the map
     * keeps grows with the elements, not with the tests times the depth.
     */
    public function testNearestElementsKeepAnswersInProportionToTheElements()
    {
        $kept = [];
        foreach ([32, 64] as $depth) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html>'.str_repeat('<div>', $depth).'<p id="leaf"></p>');
            $map = new ContainerMap();
            for ($test = 0; $test < $depth; ++$test) {
                $this->assertNull($map->nearest($document->getElementById('leaf'), 'test '.$test, static fn (\Dom\Element $element): bool => null !== $map->value($element, 'style')));
            }
            $kept[] = array_sum(\array_map(\count(...), new \ReflectionProperty(ContainerMap::class, 'nearest')->getValue($map)));
        }

        $this->assertGreaterThan(0, $kept[0]);
        $this->assertLessThan(2.5 * $kept[0], $kept[1]);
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
