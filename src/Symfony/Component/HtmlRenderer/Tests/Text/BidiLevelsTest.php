<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Text;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Text\BidiLevels;

final class BidiLevelsTest extends TestCase
{
    public static function provideConformance(): iterable
    {
        foreach (file(__DIR__.'/../Fixtures/Bidi/BidiCharacterTest.txt', \FILE_IGNORE_NEW_LINES) ?: [] as $number => $line) {
            if ('' === $line || '#' === $line[0]) {
                continue;
            }
            [$codePoints, $direction, , $levels, $order] = explode(';', $line);
            // The paragraph level of a block comes from its direction, never from its text
            if ('2' !== $direction) {
                yield 'line '.($number + 1) => [$codePoints, (int) $direction, $levels, $order];
            }
        }
    }

    /**
     * The cases of BidiCharacterTest.txt: the levels resolved and the visual order.
     */
    #[DataProvider('provideConformance')]
    public function testConformance(string $codePoints, int $direction, string $levels, string $order)
    {
        if (\extension_loaded('intl') && version_compare(implode('.', \array_slice(\IntlChar::getUnicodeVersion(), 0, 2)), '17.0', '<')) {
            $this->markTestSkipped('The cases are of Unicode 17.');
        }
        $units = \array_map(static fn (string $hex): string => mb_chr((int) hexdec($hex)), explode(' ', $codePoints));

        $resolved = BidiLevels::resolve($units, $direction);

        $this->assertSame($levels, implode(' ', \array_map(static fn (?int $level): int|string => $level ?? 'x', $resolved)));
        $this->assertSame($order, implode(' ', BidiLevels::visualOrder(array_filter($resolved, static fn (?int $level): bool => null !== $level))));
    }

    public function testTheRulesOfTheLineApplyFromItsStartOnly()
    {
        // A tab and the spaces before it take the paragraph level in the line, not in the lines before it, its context
        $this->assertSame([2, 1, 1, 2], BidiLevels::resolve(['a', ' ', "\t", 'b'], 1));
        $this->assertSame([2, 2, 2, 2], BidiLevels::resolve(['a', ' ', "\t", 'b'], 1, 3));
        $this->assertSame([1, 1, 2, 2, 2, 1], BidiLevels::resolve(['א', ' ', 'a', ' ', 'b', ' '], 1, 2));
    }
}
