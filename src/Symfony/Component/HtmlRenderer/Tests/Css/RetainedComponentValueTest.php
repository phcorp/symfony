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
use Symfony\Component\HtmlRenderer\Css\CustomProperties;
use Symfony\Component\HtmlRenderer\Css\EnvironmentValues;
use Symfony\Component\HtmlRenderer\Css\ValueTokenizer;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;

final class RetainedComponentValueTest extends TestCase
{
    public function testSplit()
    {
        $this->assertSame(['1px', 'solid', 'rgb(1, 2, 3)'], ValueTokenizer::split(' 1px  solid rgb(1, 2, 3) '));
        $this->assertSame([], ValueTokenizer::split(''));
        $this->assertSame(['"✓ "', 'inside'], ValueTokenizer::split('"✓ " inside'), 'A string is whole.');
        $this->assertSame(["'a \\' b'", 'c'], ValueTokenizer::split("'a \\' b' c"), 'Escaped quotes stay in it.');
    }

    public function testSubstitute()
    {
        $properties = ['--a' => 'red', '--b' => 'var(--a)', '--pad' => '1 2'];
        $this->assertSame('red', CustomProperties::substitute('var(--a)', $properties));
        $this->assertSame('red', CustomProperties::substitute('var(--b)', $properties));
        $this->assertSame('1px solid red', CustomProperties::substitute('1px solid var(--a)', $properties));
        $this->assertSame('blue', CustomProperties::substitute('var(--missing, blue)', $properties));
        $this->assertSame('rgb(1, 2, 3)', CustomProperties::substitute('var(--missing, rgb(1, 2, 3))', $properties));
        // An empty fallback, like the var(--tw-ring-inset,) of the rings of Tailwind
        $this->assertSame(' 0 0 0 1px red', CustomProperties::substitute('var(--missing,) 0 0 0 1px var(--a)', $properties));
        // The fallback is all after the first comma, as written: a comma itself, or a list
        $this->assertSame('a , b', CustomProperties::substitute('a var(--missing,,) b', $properties));
        $this->assertSame('x, "y,z"', CustomProperties::substitute('var(--missing, x, "y,z")', $properties));
        $this->assertSame('red', CustomProperties::substitute('var(--missing, var(--a))', $properties));
        $this->assertSame('1 2 red', CustomProperties::substitute('var(--pad) var(--a)', $properties));
        $this->assertSame('no vars', CustomProperties::substitute('no vars', $properties));
    }

    public function testSubstituteKeepsTokensApart()
    {
        $properties = ['--width' => '1px', '--style' => 'solid', '--y' => '.5rem', '--x' => '1rem', '--n' => '2', '--rgb' => '255, 0, 0'];
        // Minified, like the var(--bs-border-width)var(--bs-border-style) of a Bootstrap build
        $this->assertSame('1px solid', CustomProperties::substitute('var(--width)var(--style)', $properties));
        $this->assertSame('.5rem 1rem', CustomProperties::substitute('var(--y)var(--x)', $properties));
        $this->assertSame('2 px', CustomProperties::substitute('var(--n)px', $properties));
        // Against punctuation, nothing is added
        $this->assertSame('calc(2*1px)', CustomProperties::substitute('calc(var(--n)*1px)', $properties));
        $this->assertSame('rgb(255, 0, 0)', CustomProperties::substitute('rgb(var(--rgb))', $properties));
    }

    public function testSubstituteUndefined()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"--missing"');
        CustomProperties::substitute('var(--missing)', []);
    }

    public function testSubstituteCycle()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cycle');
        CustomProperties::substitute('var(--a)', ['--a' => 'var(--b)', '--b' => 'var(--a)']);
    }

    public function testSubstituteStopsAValueGrowingExponentially()
    {
        // Each property uses the previous one ten times: 10^7 bytes from a few hundred, an out-of-memory error from a few more
        $properties = ['--p0' => 'xxxxxxxxxx'];
        for ($i = 1; $i <= 7; ++$i) {
            $properties['--p'.$i] = str_repeat('var(--p'.($i - 1).')', 10);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('too long');
        CustomProperties::substitute('var(--p7)', $properties);
    }

    public function testSubstituteResolvesEachCustomPropertyOnce()
    {
        // Empty values never grow: each property using the previous one twice made 2^31 substitutions
        $properties = ['--p0' => ''];
        for ($i = 1; $i <= 31; ++$i) {
            $properties['--p'.$i] = 'var(--p'.($i - 1).')var(--p'.($i - 1).')';
        }

        $this->assertSame('', CustomProperties::substitute('var(--p31)', $properties));
    }

    public function testSubstituteKeepsLongValuesUnderTheLimit()
    {
        $this->assertSame(str_repeat(str_repeat('a', 99).',', 600), CustomProperties::substitute('var(--a)', ['--a' => str_repeat('var(--b)', 600), '--b' => str_repeat('a', 99).',']));
    }

    public function testSubstituteUnclosed()
    {
        $this->expectException(InvalidArgumentException::class);
        CustomProperties::substitute('var(--a', ['--a' => 'red']);
    }

    public function testSubstituteEnvironment()
    {
        $this->assertSame('calc(0px + 2ch)', CustomProperties::substitute('calc(env(safe-area-inset-left) + 2ch)', [], self::environment(...)));
        $this->assertSame('0px', CustomProperties::substitute('env(KEYBOARD-INSET-HEIGHT, 3)', [], self::environment(...)), 'A known variable, not its fallback.');
        $this->assertSame('4ch', CustomProperties::substitute('env(titlebar-area-x, 4ch)', [], self::environment(...)));
        $this->assertSame('red', CustomProperties::substitute('env(titlebar-area-x, var(--a))', ['--a' => 'red'], self::environment(...)), 'A fallback can use var().');
        $this->assertSame('0px', CustomProperties::substitute('var(--inset)', ['--inset' => 'env(safe-area-inset-top)'], self::environment(...)), 'A custom property can use env().');
        $this->assertSame('"env(x)"', CustomProperties::substitute('"env(x)"', [], self::environment(...)), 'Not in a string.');
    }

    public function testSubstituteUnknownEnvironment()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"titlebar-area-x"');
        CustomProperties::substitute('env(titlebar-area-x)', [], self::environment(...));
    }

    private static function environment(string $value): string
    {
        return EnvironmentValues::substitute($value, static fn (string $name): ?string => \in_array($name, ['safe-area-inset-left', 'safe-area-inset-top', 'keyboard-inset-height'], true) ? '0px' : null);
    }
}
