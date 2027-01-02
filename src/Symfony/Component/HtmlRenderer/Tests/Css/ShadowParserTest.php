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
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\Css\Length;
use Symfony\Component\HtmlRenderer\Css\PropertySyntax;
use Symfony\Component\HtmlRenderer\Css\ShadowParser;

class ShadowParserTest extends TestCase
{
    public function testLayersPreserveOrderRawFunctionsAndOmittedColor()
    {
        $layers = ShadowParser::parse('inset color-mix(in srgb, currentColor 50%, white) -2px 3em calc(2px + 1px) -4px, 0 1px', self::length(...), self::color(...));

        $this->assertSame([
            ['x' => '-2px', 'y' => '3em', 'blur' => 'calc(2px + 1px)', 'spread' => '-4px', 'color' => 'color-mix(in srgb, currentColor 50%, white)', 'inset' => true],
            ['x' => '0', 'y' => '1px', 'blur' => '0', 'spread' => '0', 'color' => null, 'inset' => false],
        ], $layers);
    }

    public function testTextLayersKeepLateColorExpressionsAndFixedBoxFields()
    {
        $this->assertSame([
            ['x' => '1px', 'y' => '-2px', 'blur' => '3px', 'spread' => '0', 'color' => 'light-dark(currentColor, blue)', 'inset' => false],
        ], ShadowParser::parse('1px -2px 3px light-dark(currentColor, blue)', self::length(...), self::color(...), true));
        $this->assertSame([], ShadowParser::parse(' NONE ', self::length(...), self::color(...)));
    }

    #[DataProvider('invalidValues')]
    public function testInvalidLayerRejectsTheEntireList(string $value, bool $text)
    {
        $this->assertNull(ShadowParser::parse($value, self::length(...), self::color(...), $text));
    }

    public static function invalidValues(): iterable
    {
        yield ['1px', false];
        yield ['1px 2px -3px', false];
        yield ['1px 2px 3px 4px 5px', false];
        yield ['1px red 2px', false];
        yield ['1px inset 2px', false];
        yield ['inset inset 1px 2px', false];
        yield ['red blue 1px 2px', false];
        yield ['1% 2px', false];
        yield ['0 0, red', false];
        yield ['0 0,', false];
        yield [',0 0', false];
        yield ['0 0,,1px 1px', false];
        yield ['none,0 0', false];
        yield ['0 0 inset', true];
        yield ['0 0 0 0', true];
        yield ['', false];
    }

    public function testBoundsRejectBeforeCallingValidators()
    {
        $calls = 0;
        $validator = static function () use (&$calls): bool {
            ++$calls;

            return true;
        };
        $this->assertNull(ShadowParser::parse(str_repeat('x', 65537), $validator, $validator));
        $this->assertNull(ShadowParser::parse(implode(',', array_fill(0, 129, '0 0')), $validator, $validator));
        $this->assertSame(0, $calls);
        $this->assertCount(128, ShadowParser::parse(implode(',', array_fill(0, 128, '0 0')), self::length(...), self::color(...)));
    }

    public function testRequiredValidatorsOwnLengthAndColorPolicy()
    {
        $length = static fn (string $value, bool $nonNegative): bool => \in_array($value, ['device-unit', 'device-blur'], true);
        $color = static fn (string $value): bool => 'terminal-default' === $value;
        $this->assertSame('terminal-default', ShadowParser::parse('device-unit device-unit device-blur terminal-default', $length, $color)[0]['color']);
        $this->assertNull(ShadowParser::parse('device-unit device-unit red', $length, $color));
    }

    private static function length(string $value, bool $nonNegative): bool
    {
        if (!PropertySyntax::matches('<length>', $value)) {
            return false;
        }
        if (!$nonNegative) {
            return true;
        }
        $number = Length::evaluate($value, static fn (string $part): ?float => preg_match('/^(-?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+))(?:px|em)?$/', $part, $match) ? (float) $match[1] : null);

        return null !== $number && $number >= 0;
    }

    private static function color(string $value): bool
    {
        return \is_array(ColorValue::parse($value, 'light', static fn (string $color): array|false => 'currentcolor' === $color ? [[1.0, 0.0, 0.0], 1.0] : false));
    }
}
