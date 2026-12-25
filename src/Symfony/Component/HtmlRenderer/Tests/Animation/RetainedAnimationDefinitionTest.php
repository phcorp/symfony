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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Animation\Animation;

final class RetainedAnimationDefinitionTest extends TestCase
{
    #[DataProvider('provideTimingFunctions')]
    public function testTimingFunctions(string $timing, float $input, float $expected)
    {
        $function = Animation::timing($timing);
        $this->assertNotNull($function);
        $this->assertEqualsWithDelta($expected, Animation::ease($function, $input), 1 / 64);
    }

    public static function provideTimingFunctions(): iterable
    {
        yield 'ease' => ['ease', 0.5, 0.8024];
        yield 'ease-in' => ['ease-in', 0.5, 0.3154];
        yield 'ease-out' => ['ease-out', 0.5, 0.6846];
        yield 'ease-in-out' => ['ease-in-out', 0.5, 0.5];
        yield 'cubic-bezier like ease' => ['cubic-bezier(0.25, 0.1, 0.25, 1)', 0.25, 0.4085];
        yield 'cubic-bezier overshooting' => ['cubic-bezier(.5, -1, .5, 2)', 0.75, 1.1823];
        yield 'cubic-bezier linear' => ['cubic-bezier(0, 0, 1, 1)', 0.3, 0.3];
        yield 'linear' => ['linear', 0.3, 0.3];
        yield 'linear() stops' => ['linear(0, 0.25 75%, 1)', 0.375, 0.125];
        yield 'linear() after a stop' => ['linear(0, 0.25 75%, 1)', 0.9, 0.7];
        yield 'linear() spread inputs' => ['linear(0, .2, .8, 1)', 1 / 3, 0.2];
        yield 'linear() hold between two inputs' => ['linear(0, 0.5 25% 75%, 1)', 0.5, 0.5];
        yield 'linear() input before the previous one' => ['linear(0, 1 50%, 0 20%)', 0.5, 0];
        yield 'steps jump-end' => ['steps(4)', 0.3, 0.25];
        yield 'steps jump-start' => ['steps(4, jump-start)', 0.3, 0.5];
        yield 'step-start' => ['step-start', 0.1, 1];
        yield 'steps jump-none starts at 0' => ['steps(5, jump-none)', 0.1, 0];
        yield 'steps jump-none' => ['steps(5, jump-none)', 0.5, 0.5];
        yield 'steps jump-none ends at 1' => ['steps(5, jump-none)', 0.9, 1];
        yield 'steps jump-both' => ['steps(3, jump-both)', 0.1, 0.25];
        yield 'steps jump-both last' => ['steps(3, jump-both)', 0.9, 0.75];
        yield 'steps jump-both at the end' => ['steps(3, jump-both)', 1, 1];
    }

    public function testInvalidTimingFunctions()
    {
        $this->assertNull(Animation::timing('cubic-bezier(1.5, 0, 0, 1)'), 'The abscissas are between 0 and 1.');
        $this->assertNull(Animation::timing('cubic-bezier(0, 0, 1)'));
        $this->assertNull(Animation::timing('linear(1)'), 'linear() needs two stops.');
        $this->assertNull(Animation::timing('linear(0, 1 50px)'));
        $this->assertNull(Animation::timing('steps(1, jump-none)'), 'jump-none needs two steps.');
        $this->assertNull(Animation::timing('steps(0)'));
    }

    public function testScrollDrivenAnimations()
    {
        $this->assertSame('scroll(self)', Animation::fromDeclarations(['animation' => 'grow linear', 'animation-timeline' => 'SCROLL(SELF)'])->timeline);
        $this->assertSame('--MyTimeline', Animation::fromDeclarations(['animation' => 'grow linear', 'animation-timeline' => '--MyTimeline'])->timeline);
        $this->assertSame('Grow', Animation::fromDeclarations(['animation-name' => 'Grow', 'animation-duration' => '1s'])->name);
        $animation = Animation::fromDeclarations(['animation' => 'grow linear', 'animation-timeline' => 'scroll()']);
        $this->assertNotNull($animation, 'A scroll timeline needs no duration.');
        $this->assertTrue($animation->isScrollDriven());
        $this->assertSame(0.25, $animation->progressAt(0.25));
        $this->assertSame(1.0, $animation->progressAt(1.0), 'The end of the timeline is in it.');
        $this->assertNull($animation->progressAt(1.5));
        $this->assertNull($animation->progressAt(-0.1));
        $filled = Animation::fromDeclarations(['animation' => 'grow linear both reverse', 'animation-timeline' => 'view()']);
        $this->assertSame(1.0, $filled->progressAt(-1.0), 'Before its range, filled backwards, reversed.');
        $this->assertSame(0.0, $filled->progressAt(2.0));
        $this->assertSame(0.0, Animation::fromDeclarations(['animation' => 'grow linear'])->duration, 'Without a timeline, the duration is 0s.');
        $this->assertFalse(Animation::fromDeclarations(['animation' => 'grow 1s'])->isScrollDriven());
    }

    public function testAnimationRange()
    {
        $range = static fn (array $declarations) => Animation::fromDeclarations(['animation' => 'grow', 'animation-timeline' => 'view()'] + $declarations)->range;
        $this->assertSame([['normal', 0.0], ['normal', 100.0]], $range([]));
        $this->assertSame([['entry', 0.0], ['entry', 100.0]], $range(['animation-range' => 'entry']));
        $this->assertSame([['entry', 10.0], ['exit', 90.0]], $range(['animation-range' => 'entry 10% exit 90%']));
        $this->assertSame([['normal', 20.0], ['normal', 80.0]], $range(['animation-range' => '20% 80%']));
        $this->assertSame([['cover', 50.0], ['contain', 100.0]], $range(['animation-range-start' => 'cover 50%', 'animation-range-end' => 'contain']));
    }
}
