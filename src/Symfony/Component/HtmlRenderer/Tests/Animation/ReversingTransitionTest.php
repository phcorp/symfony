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
use Symfony\Component\HtmlRenderer\Animation\Timeline;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ReversingTransitionTest extends TestCase
{
    #[DataProvider('provideReversals')]
    public function testReversalsUseTheRemainingValueDistance(string $base, string $activeStyle, array $steps, bool $pseudo)
    {
        $selector = $pseudo ? '#box::before' : '#box';
        $active = $pseudo ? '#box.active::before' : '#box.active';
        $other = $pseudo ? '#box.other::before' : '#box.other';
        $session = new HtmlRenderer()->createSession('<!doctype html><style>'.$selector.'{content:"X";display:block;opacity:0;transition:opacity .25s linear;'.$base.'}'.$active.'{opacity:1;'.$activeStyle.'}'.$other.'{opacity:.75}</style><div id="box">X</div>', new RenderingContext(100, 100));
        $element = $session->getDocument()->getElementById('box');
        $session->render();
        foreach ($steps as [$class, $samples]) {
            $element->className = $class;
            $session->render();
            foreach ($samples as [$delta, $expected]) {
                $session->advance($delta);
                $result = $session->render();
                if ($pseudo) {
                    $find = static function ($fragment) use (&$find, $element): ?float {
                        if ($fragment->node === $element && 'before' === $fragment->pseudoElement) {
                            return (float) $fragment->style['opacity'];
                        }
                        foreach ($fragment->children as $child) {
                            if (null !== $value = $find($child)) {
                                return $value;
                            }
                        }

                        return null;
                    };
                    $value = $find($result->getLayout());
                    $this->assertNotNull($value);
                    $this->assertArrayNotHasKey('opacity', $result->getComputedStyle($element));
                } else {
                    $value = (float) $result->getComputedStyle($element)['opacity'];
                }
                $this->assertEqualsWithDelta($expected, $value, 1e-9);
                $this->assertSame($element, $result->getDocument()->getElementById('box'));
            }
        }
        $this->assertFalse($session->isAnimating());
    }

    public function testSimultaneousPrincipalAndPseudoReversalsKeepTheirOwnValueHistory()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>#box{opacity:0;transition:opacity 1s linear}#box::before{content:"X";display:block;opacity:0;transition:opacity .25s linear}#box.active,#box.active::before{opacity:1}</style><div id="box">X</div>', new RenderingContext(100, 100));
        $box = $session->getDocument()->getElementById('box');
        $session->render();
        $box->className = 'active';
        $session->render();
        $session->advance(.125);
        $this->assertSame(.125, (float) $session->render()->getComputedStyle($box)['opacity']);
        $box->removeAttribute('class');
        $session->render();
        $session->advance(.0625);
        $result = $session->render();
        $this->assertSame(.0625, (float) $result->getComputedStyle($box)['opacity']);
        $opacities = array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'push-opacity' === $operation['type']), 'opacity');
        $this->assertContains(.0625, $opacities);
        $this->assertContains(.25, $opacities);
        $session->advance(.0625);
        $this->assertSame(0., (float) $session->render()->getComputedStyle($box)['opacity']);
        $this->assertFalse($session->isAnimating());
    }

    public function testTinyPositiveReversalProgressDoesNotRoundToAnImmediateCompletion()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>X</p>');
        $element = $document->querySelector('p');
        $timeline = new Timeline();
        $base = ['opacity' => '0', 'transition' => 'opacity 1s linear'];
        $active = ['opacity' => '1', 'transition' => 'opacity 1s linear'];
        $timeline->apply($element, $base, [], 0.);
        $timeline->apply($element, $active, [], 0.);
        $timeline->apply($element, $base, [], 1e-17);
        $this->assertTrue($timeline->hasPendingFrames(1e-17));
        $this->assertEqualsWithDelta(5e-18, (float) $timeline->apply($element, $base, [], 1.5e-17)['opacity'], 1e-32);
        $this->assertFalse($timeline->hasPendingFrames(2e-17));
    }

    public function testUnderflowingReversedDurationKeepsTheExistingZeroDurationPolicy()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p>X</p>');
        $element = $document->querySelector('p');
        $timeline = new Timeline();
        $base = ['opacity' => '0', 'transition' => 'opacity 1s linear .125s'];
        $active = ['opacity' => '1', 'transition' => 'opacity 1s linear .125s'];
        $timeline->apply($element, $base, [], 0.);
        $timeline->apply($element, $active, [], 0.);
        $base['transition'] = 'opacity 0.'.str_repeat('0', 323).'5s linear .125s';
        $this->assertSame('0', $timeline->apply($element, $base, [], .625)['opacity']);
        $this->assertFalse($timeline->hasPendingFrames(.625));
    }

    public static function provideReversals(): iterable
    {
        $cases = [
            'first' => ['', '', [['active', [[0., 0.], [.125, .5]]], ['', [[0., .5], [.0625, .25], [.0625, 0.]]]]],
            'repeated' => ['', '', [['active', [[0., 0.], [.125, .5]]], ['', [[0., .5], [.03125, .375]]], ['active', [[0., .375], [.078125, .6875], [.078125, 1.]]]]],
            'new duration' => ['transition-duration:.5s', 'transition-duration:.25s', [['active', [[0., 0.], [.125, .5]]], ['', [[0., .5], [.125, .25], [.125, 0.]]]]],
            'positive delay' => ['transition-delay:.125s', '', [['active', [[0., 0.], [.125, 0.], [.125, .5]]], ['', [[0., .5], [.125, .5], [.0625, .25], [.0625, 0.]]]]],
            'negative delay' => ['transition-delay:-.0625s', '', [['active', [[0., .25], [.0625, .5]]], ['', [[0., .375], [.03125, .25], [.0625, 0.], [.03125, 0.]]]]],
            'cancel before delay' => ['transition-delay:.125s', '', [['active', [[0., 0.], [.0625, 0.]]], ['', [[0., 0.], [.125, 0.], [.125, 0.]]]]],
            'third target' => ['', '', [['active', [[0., 0.], [.125, .5]]], ['other', [[0., .5], [.125, .625], [.125, .75]]]]],
        ];
        foreach ($cases as $name => $case) {
            foreach ([false, true] as $pseudo) {
                yield $name.' pseudo'.(int) $pseudo => [...$case, $pseudo];
            }
        }
    }
}
