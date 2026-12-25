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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class QuotesDeclarationTest extends TestCase
{
    #[DataProvider('provideInvalidValues')]
    public function testInvalidHigherPriorityValuePreservesThePriorValidPairs(string $value)
    {
        $this->assertSame('[a]', self::text('<style>q {quotes:"[" "]"} #q {quotes:'.$value.'}</style><p><q id="q">a</q></p>'));
    }

    public static function provideInvalidValues(): iterable
    {
        yield 'one string' => ['"only one"'];
        yield 'one string containing literal var text' => ['"var(--x)"'];
        yield 'three strings' => ['"a" "b" "c"'];
        yield 'unknown keyword' => ['bogus'];
        yield 'match-parent is not a quotes keyword' => ['match-parent'];
        yield 'extra number' => ['"a" "b" 2'];
    }

    #[DataProvider('provideValidValues')]
    public function testExistingValidPairsKeywordsAndCssWideValuesKeepTheirRenderedMeaning(string $value, string $expected)
    {
        $this->assertSame($expected, self::text('<style>main {quotes:"[" "]"} q {quotes:'.$value.'}</style><main lang="en"><q>a</q></main>'));
    }

    public static function provideValidValues(): iterable
    {
        yield 'pairs' => ['"(" ")"', '(a)'];
        yield 'pair containing literal var text' => ['"var(--x)" "end"', 'var(--x)aend'];
        yield 'none' => ['none', 'a'];
        yield 'auto' => ['auto', '“a”'];
        yield 'inherit' => ['inherit', '[a]'];
        yield 'unset' => ['unset', '[a]'];
        yield 'initial' => ['initial', '“a”'];
        yield 'revert' => ['revert', '[a]'];
        yield 'revert-layer' => ['revert-layer', '[a]'];
        yield 'escaped strings' => ['"\\5b " "\\5d "', '[a]'];
    }

    public function testAResolvedVariableIsValidatedAsTheSameQuotesGrammar()
    {
        $this->assertSame('[a]', self::text('<style>q {--marks:"[" "]";quotes:var(--marks)}</style><p><q>a</q></p>'));
        $this->assertSame('{a}', self::text('<style>main {quotes:"{" "}"} q {quotes:"[" "]"} #q {--marks:"only one";quotes:var(--marks)}</style><main><q id="q">a</q></main>'));
    }

    public function testAdditionalPairsAreUsedForNestedQuotes()
    {
        $this->assertSame('[a(b)c]', self::text('<style>q {quotes:"[" "]" "(" ")"}</style><p><q>a<q>b</q>c</q></p>'));
    }

    #[DataProvider('provideSupportValues')]
    public function testSupportsUsesTheSameAcceptedQuotesGrammar(string $value, bool $supported)
    {
        $this->assertSame($supported, new \Symfony\Component\HtmlRenderer\Css\CssParser()->supports('(quotes: '.$value.')'));
    }

    public static function provideSupportValues(): iterable
    {
        foreach (self::provideValidValues() as $name => [$value]) {
            yield 'valid '.$name => [$value, true];
        }
        foreach (self::provideInvalidValues() as $name => [$value]) {
            yield 'invalid '.$name => [$value, false];
        }
        yield 'pending variable' => ['var(--marks)', true];
    }

    private static function text(string $html): string
    {
        $result = new HtmlRenderer()->render('<!doctype html>'.$html, new RenderingContext(800, 400));

        return implode('', array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text'));
    }
}
