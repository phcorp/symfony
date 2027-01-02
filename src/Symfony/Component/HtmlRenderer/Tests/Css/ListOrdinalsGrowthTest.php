<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\ListOrdinals;

final class ListOrdinalsGrowthTest extends TestCase
{
    /**
     * Each item finds its nearest list through the lists its ancestors found, and each list numbers its items once:
     * numbering every item of nested lists, or of a list whose items are nested in other elements, reads and writes a
     * number of entries linear in the elements, however deep they nest and however many items each level holds.
     */
    #[DataProvider('provideLists')]
    public function testNumberingEveryItemIsLinearInTheElements(string $level, int $depth, int $items, bool $deeper)
    {
        $work = [];
        foreach ([1, 2] as $scale) {
            [$depthAt, $itemsAt] = $deeper ? [$depth * $scale, $items] : [$depth, $items * $scale];
            $html = '%s';
            for ($i = 0; $i < $depthAt; ++$i) {
                $html = \sprintf($html, \sprintf($level, str_repeat('<li>a</li>', $itemsAt)));
            }
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><body><ol>'.\sprintf($html, '').'</ol>', \LIBXML_NOERROR);
            $counter = new \ArrayObject(['work' => 0]);
            $cache = ['lists' => self::countingStorage($counter)];
            $listItem = static function () use ($counter): bool {
                ++$counter['work'];

                return false;
            };
            $lists = iterator_to_array($document->querySelectorAll('ol'));
            $ordinals = [];
            foreach ($document->querySelectorAll('li') as $item) {
                $this->assertSame(['counter-increment' => ['list-item' => 1]], ListOrdinals::counterDirectives($item, ['display' => 'list-item'], $cache));
                $ordinals[array_search($item->parentElement->closest('ol'), $lists, true)][] = ListOrdinals::of($item, $cache, self::countingStorage($counter), $listItem);
            }
            foreach ($ordinals as $list) {
                $this->assertSame(range(1, \count($list)), $list);
            }
            $work[] = $counter['work'];
        }

        $this->assertLessThan(2.5 * $work[0], $work[1], json_encode($work));
    }

    public static function provideLists(): iterable
    {
        yield 'nested lists, deeper' => ['%s<li><ol>%%s</ol></li>', 60, 3, true];
        yield 'nested lists, longer' => ['%s<li><ol>%%s</ol></li>', 10, 60, false];
        yield 'wrapped items, deeper' => ['%s<div>%%s</div>', 60, 3, true];
        yield 'wrapped items, longer' => ['%s<div>%%s</div>', 10, 60, false];
    }

    private static function countingStorage(\ArrayObject $counter): \SplObjectStorage
    {
        return new class($counter) extends \SplObjectStorage {
            public function __construct(private \ArrayObject $counter)
            {
            }

            public function offsetExists($object): bool
            {
                ++$this->counter['work'];

                return parent::offsetExists($object);
            }

            public function offsetSet($object, mixed $info = null): void
            {
                ++$this->counter['work'];
                parent::offsetSet($object, $info);
            }
        };
    }
}
