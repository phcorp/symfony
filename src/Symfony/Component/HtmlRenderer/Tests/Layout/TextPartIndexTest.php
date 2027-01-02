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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Layout\TextPartIndex;

final class TextPartIndexTest extends TestCase
{
    public function testPartsTellTheEdgesTheyShareWithTheirText()
    {
        $node = \Dom\HTMLDocument::createEmpty()->createTextNode("  ab\ncd ef");
        $parts = new TextPartIndex();

        $this->assertSame([true, false, true], $parts->edges($node, 'ab ', true));
        $this->assertSame([false, false, true], $parts->edges($node, 'cd ', true));
        $this->assertSame([false, true, true], $parts->edges($node, 'ef', true));
        $this->assertSame([false, false, false], $parts->edges($node, 'd e', true));
        $this->assertSame([true, true, true], $parts->edges($node, ' ab cd ef', false));
    }

    /**
     * Each part was looked for through the whole data of its text: a text cut into as many parts as it has words cost
     * as the square of its words.
     */
    #[DataProvider('orders')]
    public function testTheWordsOfALongTextCostInProportionToTheirNumber(bool $reversed)
    {
        $bytes = [];
        foreach ([1000, 2000] as $count) {
            $words = \array_map(static fn (int $index): string => 'w'.$index.' ', range(0, $count - 1));
            $node = \Dom\HTMLDocument::createEmpty()->createTextNode(implode('', $words));
            $parts = new TextPartIndex();
            // The lines take the parts in order, and again from the start
            foreach ([1, 2] as $pass) {
                foreach ($reversed ? array_reverse($words) : $words as $index => $word) {
                    $edges = $parts->edges($node, $word, false);
                }
            }
            $bytes[] = $parts->scannedBytes;
        }

        $this->assertLessThan(2.5 * $bytes[0], $bytes[1]);
    }

    public static function orders(): iterable
    {
        yield 'in order' => [false];
        yield 'reversed' => [true];
    }
}
