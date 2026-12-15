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
use Symfony\Component\HtmlRenderer\Css\CssParser;

final class SupportsBorderColorTest extends TestCase
{
    #[DataProvider('provideBorderColors')]
    public function testSupportsUsesTheImplementedBorderColorGrammar(string $value, bool $expected)
    {
        $this->assertSame($expected, new CssParser()->supports('(border-color: '.$value.')'));
        $this->assertCount($expected ? 1 : 0, new CssParser()->parse('@supports (border-color: '.$value.') { p {color:red} }'));
    }

    public static function provideBorderColors(): iterable
    {
        yield 'current foreground' => ['currentcolor', true];
        yield 'mixed case' => ['CurrentColor', true];
        yield 'four sides' => ['currentcolor red #fff rgb(0 0 0 / .5)', true];
        yield 'invalid keyword' => ['currentcolor invalid', false];
        yield 'invalid color operand' => ['red bogus', false];
        yield 'too many sides' => ['red red red red red', false];
    }
}
