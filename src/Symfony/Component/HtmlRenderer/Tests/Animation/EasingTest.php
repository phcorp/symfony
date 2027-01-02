<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Animation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Animation\Easing;

final class EasingTest extends TestCase
{
    public function testSmoothEasingPreservesFractionalProgress()
    {
        $this->assertSame(0.123456, Easing::evaluate(Easing::parse('linear'), 0.123456));
        $this->assertEqualsWithDelta(0.5, Easing::evaluate(Easing::parse('cubic-bezier(0, 0, 1, 1)'), 0.5), 0.0000001);
    }

    public function testStepAndPiecewiseFunctionsRetainCssBehavior()
    {
        $this->assertSame(0.25, Easing::evaluate(Easing::parse('steps(4, end)'), 0.3));
        $this->assertSame(0.5, Easing::evaluate(Easing::parse('linear(0, 1 50%, 0)'), 0.25));
        $this->assertNull(Easing::parse('steps(1, jump-none)'));
        $this->assertNull(Easing::parse('cubic-bezier(2, 0, 1, 1)'));
    }

    public function testJumpStartStepsJumpAtTheStartOfEachStep()
    {
        $twoSteps = Easing::parse('steps(2, jump-start)');
        $this->assertSame([0.5, 0.5, 1.0, 1.0, 1.0], \array_map(static fn (float $t) => Easing::evaluate($twoSteps, $t), [0.0, 0.25, 0.5, 0.75, 1.0]));
        $this->assertSame([1.0, 1.0, 1.0], \array_map(static fn (float $t) => Easing::evaluate(Easing::parse('step-start'), $t), [0.0, 0.5, 1.0]));
        $this->assertSame([0.0, 0.0, 1.0], \array_map(static fn (float $t) => Easing::evaluate(Easing::parse('step-end'), $t), [0.0, 0.5, 1.0]));
        $this->assertSame([0.0, 0.5, 1.0, 1.0], \array_map(static fn (float $t) => Easing::evaluate(Easing::parse('steps(3, jump-none)'), $t), [0.0, 0.5, 0.9, 1.0]));
        $this->assertSame([0.25, 0.5, 1.0], \array_map(static fn (float $t) => Easing::evaluate(Easing::parse('steps(3, jump-both)'), $t), [0.0, 0.5, 1.0]));
    }
}
