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
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\Geometry\Rect;

final class GlyphDirectionMetricsTest extends TestCase
{
    #[DataProvider('directions')]
    public function testResolvedDirectionIsIndependentOfCaretAffinity(string $direction)
    {
        $bounds = new Rect(8, 0, 8, 16);
        $clusters = [['start' => 0, 'end' => 1, 'bounds' => $bounds, 'direction' => $direction]];
        $metrics = new TextMetrics(16, 12, 4, [8, 0], null, null, $clusters);
        $this->assertArrayHasKey('direction', $metrics->glyphClusters[0]);
        $clusters[0]['direction'] = 'changed';
        $this->assertSame($direction, $metrics->glyphClusters[0]['direction']);
        $this->assertSame([8, 0], $metrics->caretPositions);
        $this->assertSame($bounds, $metrics->glyphClusters[0]['bounds']);
    }

    public static function directions(): iterable
    {
        yield 'left to right' => ['ltr'];
        yield 'right to left' => ['rtl'];
    }

    #[DataProvider('invalidDirections')]
    public function testUnknownDirectionsAreRejected(mixed $direction)
    {
        $this->expectException(\InvalidArgumentException::class);
        new TextMetrics(8, 12, 4, null, null, null, [['start' => 0, 'end' => 1, 'bounds' => new Rect(0, 0, 8, 16), 'direction' => $direction]]);
    }

    public static function invalidDirections(): iterable
    {
        yield [null];
        yield [''];
        yield ['auto'];
        yield [1];
        yield [[]];
    }
}
