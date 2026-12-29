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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\Text\LineBreaks;

final class AtomicClusterWrappingTest extends TestCase
{
    #[DataProvider('provideBreaks')]
    public function testEmergencyWrappingKeepsAnAtomicMeasuredGlyph(array $breaks)
    {
        $measurer = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                [$positions, $clusters] = match ($text) {
                    'a1/2b' => [[0.0, 8.0, 8.0, 8.0, 16.0, 24.0], [0, 1, 4, 5]],
                    'a1/2' => [[0.0, 8.0, 8.0, 8.0, 16.0], [0, 1, 4]],
                    '1/2b' => [[0.0, 0.0, 0.0, 8.0, 16.0], [0, 3, 4]],
                    '1/2' => [[0.0, 0.0, 0.0, 8.0], [0, 3]],
                    default => [null, null],
                };

                return new TextMetrics(LineBreaks::graphemeCount(str_replace('1/2', 'X', $text)) * 8, 8, 2, $positions, $clusters);
            }
        };
        $box = new Box(null, 'block', $breaks + ['font-size' => '16px', 'line-height' => '16px', 'width' => '16px'], [], 'a1/2b');
        $fragment = new LayoutEngine($measurer)->layout($box, 16, 100);
        $operations = new Painter($measurer)->paint($fragment)->getOperations();
        $text = array_values(array_filter($operations, static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(['a1/2', 'b'], array_column($text, 'text'));
        $this->assertSame([16.0, 8.0], array_column($text, 'width'));
    }

    public static function provideBreaks(): iterable
    {
        yield 'overflow-wrap:anywhere' => [['overflow-wrap' => 'anywhere']];
        yield 'word-break:break-all' => [['word-break' => 'break-all']];
    }
}
