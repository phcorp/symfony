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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\Length;
use Symfony\Component\HtmlRenderer\Css\PropertySyntax;

final class LengthDimensionTest extends TestCase
{
    public function testTypedLengthValidationDoesNotChangeTheDefaultNumericMode()
    {
        $resolve = self::primitive(...);
        $this->assertSame(2.0, Length::evaluate('calc(2)', $resolve));
        $this->assertNull(Length::evaluate('calc(2)', $resolve, null, 'length'));
        $this->assertSame(0.0, Length::evaluate('0', $resolve, null, 'length'));
        $this->assertNull(Length::evaluate('calc(0)', $resolve, null, 'length'));
        $this->assertSame(6.0, Length::evaluate('calc(2px * 3px)', $resolve));
        $this->assertNull(Length::evaluate('calc(2px * 3px)', $resolve, null, 'length'));
        $this->assertSame(6.0, Length::evaluate('calc(2px * 3px / 1px)', $resolve, null, 'length'));
    }

    public function testTheSameDepthAndValueBudgetsApplyToTypedEvaluation()
    {
        $this->assertSame(1.0, Length::evaluate(str_repeat('calc(', 64).'1px'.str_repeat(')', 64), self::primitive(...), null, 'length'));
        $this->assertNull(Length::evaluate(str_repeat('calc(', 65).'1px'.str_repeat(')', 65), self::primitive(...), null, 'length'));
        $calls = 0;
        $resolve = static function (string $value) use (&$calls): ?float {
            ++$calls;

            return self::primitive($value);
        };
        $this->assertNull(Length::evaluate(str_repeat(' ', 65536).'1px', $resolve, null, 'length'));
        $this->assertSame(0, $calls);
    }

    private static function primitive(string $value): ?float
    {
        return is_numeric($value) || PropertySyntax::matches('<length>', $value) ? (float) $value : null;
    }
}
