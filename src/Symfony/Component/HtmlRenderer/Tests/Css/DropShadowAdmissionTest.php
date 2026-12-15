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

final class DropShadowAdmissionTest extends TestCase
{
    #[DataProvider('provideInvalidShadows')]
    public function testInvalidLiteralPreservesTheEarlierWinningFilter(string $invalid)
    {
        foreach ([false, true] as $important) {
            $suffix = $important ? '!important' : '';
            foreach (['invert(1)'.$suffix.';filter:'.$invalid.$suffix, $invalid.$suffix.';filter:invert(1)'.$suffix] as $filter) {
                $result = new HtmlRenderer()->render('<!doctype html><p style="filter:'.$filter.'">X</p>', new RenderingContext(200, 100));
                $style = $result->getComputedStyle($result->getDocument()->querySelector('p'));
                $this->assertSame('invert(1)', $style['filter']);
                $ops = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'push-filter' === $op['type']));
                $this->assertSame([['invert', 1.0]], $ops[0]['functions']);
            }
        }
    }

    public static function provideInvalidShadows(): iterable
    {
        yield ['drop-shadow(1px 2px 3px 4px red)'];
        yield ['drop-shadow(inset 1px 2px red)'];
        yield ['drop-shadow(1px 2px red, 3px 4px blue)'];
        yield ['drop-shadow(1px 2px -3px red)'];
        yield ['drop-shadow(10% 0 red)'];
        yield ['drop-shadow(1 2 red)'];
        yield ['drop-shadow(calc(1 + 1) 0 red)'];
        yield ['drop-shadow(1px 2px red)junk'];
        yield ['drop-shadow ()'];
    }

    public function testPendingVariablesRemainPendingAndInvalidComputedValuesDoNotReviveLosers()
    {
        $result = new HtmlRenderer()->render('<!doctype html><p id="bad" style="filter:invert(1);--f:drop-shadow(1px 2px 3px 4px red);filter:var(--f)">X</p><p id="good" style="filter:invert(1);--f:drop-shadow(1px 2px red);filter:var(--f)">Y</p>', new RenderingContext(200, 100));
        $this->assertArrayNotHasKey('filter', $result->getComputedStyle($result->getDocument()->getElementById('bad')));
        $this->assertStringStartsWith('drop-shadow(1px 2px 0px ', $result->getComputedStyle($result->getDocument()->getElementById('good'))['filter']);
    }

    public function testPseudoLiteralFallbackAndMathematicalBlurUseTheSameAdmission()
    {
        $doc = \Dom\HTMLDocument::createFromString('<!doctype html><style>p::before{content:"X";filter:invert(1);filter:drop-shadow(1px 2px 3px 4px red)}p{filter:drop-shadow(1px 2px calc(-3px) red)}</style><p>Y</p>');
        $p = $doc->querySelector('p');
        $resolver = new \Symfony\Component\HtmlRenderer\Css\StyleResolver();
        $styles = $resolver->resolve($doc, 200, 100);
        $this->assertSame('invert(1)', $resolver->getPseudoStyle($p, 'before')['filter']);
        $this->assertStringStartsWith('drop-shadow(1px 2px 0px ', $styles[$p]['filter']);
    }

    public function testAdmissionBoundsPreserveTheEarlierDeclaration()
    {
        foreach ([127, 128, 129] as $count) {
            $filter = implode(' ', array_fill(0, $count, 'drop-shadow(1px 0 red)'));
            $result = new HtmlRenderer()->render('<!doctype html><p style="filter:invert(1);filter:'.$filter.'">X</p>', new RenderingContext(200, 100));
            $computed = $result->getComputedStyle($result->getDocument()->querySelector('p'))['filter'];
            if ($count <= 128) {
                $this->assertSame($count, substr_count($computed, 'drop-shadow('));
            } else {
                $this->assertSame('invert(1)', $computed);
            }
        }
        foreach ([65536, 65537] as $bytes) {
            $prefix = 'drop-shadow(1px ';
            $suffix = '0 red)';
            $filter = $prefix.str_repeat(' ', $bytes - \strlen($prefix) - \strlen($suffix)).$suffix;
            $result = new HtmlRenderer()->render('<!doctype html><p style="filter:invert(1);filter:'.$filter.'">X</p>', new RenderingContext(200, 100));
            $computed = $result->getComputedStyle($result->getDocument()->querySelector('p'))['filter'];
            if (65536 === $bytes) {
                $this->assertStringStartsWith('drop-shadow(', $computed);
            } else {
                $this->assertSame('invert(1)', $computed);
            }
        }
    }

    public function testWidePendingAndLegacyUnitlessAdmissionRemainDistinct()
    {
        $pending = new \Symfony\Component\HtmlRenderer\Css\Declaration('filter', 'var(--f)');
        $this->assertSame('var(--f)', \Symfony\Component\HtmlRenderer\Css\DeclarationExpander::expand($pending)[0]->value);
        $inside = new \Symfony\Component\HtmlRenderer\Css\Declaration('filter', 'drop-shadow(var(--x) 2px red)');
        $this->assertSame($inside->value, \Symfony\Component\HtmlRenderer\Css\DeclarationExpander::expand($inside)[0]->value);
        foreach (['inherit', 'initial', 'unset', 'revert', 'revert-layer'] as $wide) {
            $expanded = \Symfony\Component\HtmlRenderer\Css\DeclarationExpander::expand(new \Symfony\Component\HtmlRenderer\Css\Declaration('filter', $wide));
            $this->assertSame($wide, $expanded[0]->value);
        }
        $bare = new \Symfony\Component\HtmlRenderer\Css\Declaration('filter', 'drop-shadow(1 2 red)');
        $this->assertSame([], \Symfony\Component\HtmlRenderer\Css\DeclarationExpander::expand($bare));
        $this->assertSame($bare->value, \Symfony\Component\HtmlRenderer\Css\DeclarationExpander::expand($bare, null, true)[0]->value);
        $colors = 'brightness(.12345678901234567) invert(.25)';
        $this->assertSame($colors, \Symfony\Component\HtmlRenderer\Css\DeclarationExpander::expand(new \Symfony\Component\HtmlRenderer\Css\Declaration('filter', $colors))[0]->value);
    }
}
