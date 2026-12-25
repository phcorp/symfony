<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Font;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\Text\LineBreaks;

final class AtomicClusterContractTest extends TestCase
{
    #[DataProvider('provideInvalidBoundaries')]
    public function testMalformedAtomicBoundariesAreRejected(array $boundaries)
    {
        $this->expectException(\InvalidArgumentException::class);
        new TextMetrics(8, 8, 2, null, $boundaries);
    }

    public static function provideInvalidBoundaries(): iterable
    {
        yield [[]];
        yield [[1, 2]];
        yield [[0, 1, 1]];
        yield [[0, 2, 1]];
        yield [[0, 1.0]];
        yield [[0, -1]];
        yield [[1 => 0, 2 => 1]];
    }

    public function testValidatedBoundarySnapshotDoesNotRetainCallerReferences()
    {
        $end = 3;
        $metrics = new TextMetrics(8, 8, 2, null, [0, &$end]);
        $end = -1;
        $this->assertSame([0, 3], $metrics->atomicClusterBoundaries);
    }

    public function testBoundaryEndMustMatchMeasuredLogicalText()
    {
        $provider = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                return new TextMetrics(8, 8, 2, null, [0, 1000]);
            }
        };
        $this->expectException(\InvalidArgumentException::class);
        new LayoutEngine($provider)->layout(new Box(null, 'inline', [], [], 'a'), 100, 100);
    }

    public function testAtomicProviderCannotRemoveMandatoryLineBreaks()
    {
        $provider = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $count = LineBreaks::graphemeCount($text);

                return new TextMetrics($count * 8, 8, 2, null, $count ? [0, $count] : [0]);
            }
        };
        $box = new Box(null, 'block', ['white-space' => 'pre-wrap', 'overflow-wrap' => 'anywhere'], [], "ab\ncd");
        $fragment = new LayoutEngine($provider)->layout($box, 8, 100);
        $ops = new Painter($provider)->paint($fragment)->getOperations();
        $this->assertSame(['ab', 'cd'], array_column(array_values(array_filter($ops, static fn (array $op): bool => 'text' === $op['type'])), 'text'));
    }

    public function testValidatedCaretSnapshotDoesNotRetainCallerReferences()
    {
        $end = 8;
        $metrics = new TextMetrics(8, 8, 2, [0, 0.5, &$end]);
        $end = \INF;
        $this->assertSame([0, 0.5, 8], $metrics->caretPositions);
        $end = new \stdClass();
        $this->assertSame([0, 0.5, 8], $metrics->caretPositions);
    }
}
