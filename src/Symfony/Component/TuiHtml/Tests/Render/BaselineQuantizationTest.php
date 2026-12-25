<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;

final class BaselineQuantizationTest extends TestCase
{
    #[DataProvider('positions')]
    public function testRoundingNoiseCannotMoveTheBaselineIntoAnotherRow(float $position, float $expected)
    {
        $this->assertSame($expected, new TerminalLayoutMetrics()->constrainLength($position, 'inline-baseline-position', true));
    }

    public static function positions(): iterable
    {
        yield 'negative zero noise' => [-16 * \PHP_FLOAT_EPSILON, 0.0];
        yield 'positive zero noise' => [16 * \PHP_FLOAT_EPSILON, 0.0];
        yield 'second row noise' => [32 - 16 * \PHP_FLOAT_EPSILON, 32.0];
        yield 'negative row noise' => [-32 - 32 * \PHP_FLOAT_EPSILON, -32.0];
        yield 'meaningful negative fraction' => [-0.000000000001, -16.0];
        yield 'meaningful fraction below row' => [31.999999999999, 16.0];
    }
}
