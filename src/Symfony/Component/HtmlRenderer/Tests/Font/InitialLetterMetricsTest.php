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

final class InitialLetterMetricsTest extends TestCase
{
    public function testVisibleInkDoesNotReplaceTypographicAdvanceOrCapHeight()
    {
        $ink = new Rect(-1.25, -11.5, 8.75, 14.25);
        $metrics = new TextMetrics(12, 15, 4, null, null, 19, null, 10.5, $ink);
        self::assertSame(12.0, $metrics->width);
        self::assertSame(15.0, $metrics->ascent);
        self::assertSame(4.0, $metrics->descent);
        self::assertSame(10.5, $metrics->capHeight);
        self::assertSame($ink, $metrics->inkBounds);
    }

    public function testExistingProvidersNeedNotReportInkOrCapHeight()
    {
        $metrics = new TextMetrics(12, 15, 4);
        self::assertNull($metrics->capHeight);
        self::assertNull($metrics->inkBounds);
    }

    #[DataProvider('invalidCapHeights')]
    public function testInvalidCapHeightIsRejected(float $height)
    {
        $this->expectException(\InvalidArgumentException::class);
        new TextMetrics(12, 15, 4, null, null, null, null, $height);
    }

    public static function invalidCapHeights(): iterable
    {
        yield [-.1];
        yield [\INF];
        yield [-\INF];
        yield [\NAN];
    }
}
