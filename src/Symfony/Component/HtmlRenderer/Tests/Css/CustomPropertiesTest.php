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
use Symfony\Component\HtmlRenderer\Animation\Timeline;
use Symfony\Component\HtmlRenderer\Css\CustomProperties;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;

class CustomPropertiesTest extends TestCase
{
    public function testDependentTraversalDistinguishesAnEmptySeedFromFalseValuedSeeds()
    {
        $inputs = ['width' => 'var(--seed)', 'margin' => 'var(--missing,var(--seed))', 'unused' => 'var(--present,var(--seed))', '--alias' => 'var(--seed)', 'height' => 'var(--alias)'];
        $available = ['--seed' => '1px', '--present' => '2px', '--alias' => '1px'];
        $this->assertSame([], CustomProperties::dependents($inputs, $available, []));
        $this->assertSame(['--seed' => false, 'width' => true, 'margin' => true, '--alias' => true, 'height' => true], CustomProperties::dependents($inputs, $available, ['--seed' => false]));
    }

    public function testAnIdleTimelinePreservesStandaloneComputedStyles()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><style>section{--ink:blue;--size:12.5px;color:var(--ink);font-size:var(--size)}p{margin:1.25px 2.5px;border:1px solid currentColor}p::before{content:"Prefix";color:var(--ink)}</style><section><p>First</p><p>Second</p></section>');
        $plain = new StyleResolver();
        $timed = new StyleResolver();
        $without = $plain->resolve($document, 400, 200);
        $with = $timed->resolve($document, 400, 200, [], new Timeline(), 0);
        foreach ($without as $element) {
            $this->assertSame($without[$element], $with[$element]);
            $this->assertSame($plain->getPseudoStyle($element, 'before'), $timed->getPseudoStyle($element, 'before'));
        }
    }

    public function testResolvingLeavesNoGarbageForTheCycleCollector()
    {
        $properties = ['--a' => 'var(--b)', '--b' => 'var(--c, 1px)', '--c' => '2px', '--d' => 'var(--e)', '--e' => 'var(--d)', 'width' => 'var(--a)'];
        gc_collect_cycles();
        $this->assertSame(['--a' => '2px', '--b' => '2px', '--c' => '2px', 'width' => '2px'], CustomProperties::resolve($properties));
        $this->assertSame('2px', CustomProperties::substitute('var(--a)', $properties));
        $this->assertSame(0, gc_collect_cycles());
    }

    public function testAChainLongerThanTheDepthLimitIsInvalidUpToItsLeaf()
    {
        $properties = ['--leaf' => '1px'];
        for ($i = 0; $i < 40; ++$i) {
            $properties['--c'.$i] = 'var('.(0 === $i ? '--leaf' : '--c'.($i - 1)).')';
        }
        $resolved = CustomProperties::resolve(array_reverse($properties));
        $this->assertSame('1px', $resolved['--leaf']);
        $this->assertSame('1px', $resolved['--c0']);
        $this->assertArrayNotHasKey('--c39', $resolved);
    }

    public function testQuotedParenthesesDoNotTerminateVariableFallbacks()
    {
        $this->assertSame('"a)b"', CustomProperties::substitute('var(--missing,"a)b")', []));
        $this->assertSame('"var(--missing)"', CustomProperties::substitute('"var(--missing)"', []));
    }

    public function testInvalidDependencyUsesConsumerFallbackAndKeepsTokensSeparate()
    {
        $this->assertSame('red', CustomProperties::substitute('var(--a, red)', ['--a' => 'var(--missing)']));
        $this->assertSame('1px solid', CustomProperties::substitute('var(--a)var(--b)', ['--a' => '1px', '--b' => 'solid']));
    }
}
