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
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class InitialTransitionTest extends TestCase
{
    #[DataProvider('provideDefaults')]
    public function testAbsentInitialValuesAnimateWithoutPersistingInjectedDefaults(string $property, float $delay, bool $pseudo)
    {
        $selector = $pseudo ? '#box::before' : '#box';
        $active = $pseudo ? '#box.active::before' : '#box.active';
        $target = 'opacity' === $property ? '0' : 'blue';
        $html = '<!doctype html><style>html,body{margin:0}'.$selector.'{content:"X";display:block;width:16px;height:16px;transition:'.$property.' .25s linear '.$delay.'s}'.$active.'{'.$property.':'.$target.'}</style><div id="box">X</div>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(100, 100));
        $element = $session->getDocument()->getElementById('box');
        $initial = $session->render();
        $this->assertArrayNotHasKey($property, self::subjectStyle($initial, $element, $pseudo));
        $this->assertFalse($session->isAnimating());
        $element->className = 'active';
        $source = $session->getDocument()->saveHtml();
        self::assertLevel($property, self::subjectStyle($session->render(), $element, $pseudo)[$property], 0.);
        $this->assertTrue($session->isAnimating());
        $session->advance($delay);
        self::assertLevel($property, self::subjectStyle($session->render(), $element, $pseudo)[$property], 0.);
        $session->advance(.125);
        $middle = $session->render();
        self::assertLevel($property, self::subjectStyle($middle, $element, $pseudo)[$property], .5);
        $operations = $middle->getDisplayList()->getOperations();
        if ('opacity' === $property) {
            $this->assertContains(.5, array_column(array_filter($operations, static fn (array $operation) => 'push-opacity' === $operation['type']), 'opacity'));
        } else {
            $colors = array_column(array_filter($operations, static fn (array $operation) => 'rectangle' === $operation['type']), 'color');
            $this->assertTrue(array_any($colors, static fn (string $color) => null !== ($parsed = ColorValue::parse($color)) && .5 === $parsed[1] && [0., 0., 1.] === $parsed[0]));
        }
        $session->advance(.125);
        self::assertLevel($property, self::subjectStyle($session->render(), $element, $pseudo)[$property], 1.);
        $this->assertFalse($session->isAnimating());
        $this->assertSame($source, $session->getDocument()->saveHtml());
        $element->removeAttribute('class');
        $reverse = self::subjectStyle($session->render(), $element, $pseudo);
        $this->assertArrayHasKey($property, $reverse);
        self::assertLevel($property, $reverse[$property], 1.);
        $session->advance($delay);
        self::assertLevel($property, self::subjectStyle($session->render(), $element, $pseudo)[$property], 1.);
        $session->advance(.125);
        self::assertLevel($property, self::subjectStyle($session->render(), $element, $pseudo)[$property], .5);
        $session->advance(.125);
        $final = $session->render();
        $this->assertArrayNotHasKey($property, self::subjectStyle($final, $element, $pseudo));
        $this->assertFalse($session->isAnimating());
        $this->assertSame($element, $session->getDocument()->getElementById('box'));
    }

    public function testUnknownAndUnrelatedMissingDefaultsAreNotInjectedOrAnimated()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>div{transition:all 1s linear}.active{padding-left:10px;--custom:value}</style><div></div>', new RenderingContext(100, 100));
        $element = $session->getDocument()->querySelector('div');
        $initial = $session->render()->getComputedStyle($element);
        $this->assertArrayNotHasKey('opacity', $initial);
        $this->assertArrayNotHasKey('background-color', $initial);
        $element->className = 'active';
        $style = $session->render()->getComputedStyle($element);
        // Like Chrome, padding-left transitions from its initial value
        $this->assertSame('0px', $style['padding-left']);
        $this->assertSame('value', $style['--custom']);
        $this->assertArrayNotHasKey('opacity', $style);
        $this->assertArrayNotHasKey('background-color', $style);
        $this->assertTrue($session->isAnimating());
        $session->advance(1);
        $style = $session->render()->getComputedStyle($element);
        $this->assertSame('10px', $style['padding-left']);
        $this->assertArrayNotHasKey('opacity', $style);
        $this->assertFalse($session->isAnimating());
    }

    public static function provideDefaults(): iterable
    {
        foreach (['background-color', 'opacity'] as $property) {
            foreach ([0., .125] as $delay) {
                foreach ([false, true] as $pseudo) {
                    yield $property.' delay'.$delay.' pseudo'.(int) $pseudo => [$property, $delay, $pseudo];
                }
            }
        }
    }

    private static function assertLevel(string $property, string $value, float $progress): void
    {
        if ('opacity' === $property) {
            self::assertEqualsWithDelta(1. - $progress, (float) $value, 1e-9);
        } else {
            $color = ColorValue::parse($value);
            self::assertNotNull($color);
            self::assertEqualsWithDelta($progress, $color[1], 1e-9);
            if ($progress > 0.) {
                self::assertSame([0., 0., 1.], $color[0]);
            }
        }
    }

    private static function subjectStyle(RenderingResult $result, \Dom\Element $element, bool $pseudo): array
    {
        if (!$pseudo) {
            return $result->getComputedStyle($element);
        }
        $find = static function ($fragment) use (&$find, $element): ?array {
            if ($fragment->node === $element && 'before' === $fragment->pseudoElement) {
                return $fragment->style;
            }
            foreach ($fragment->children as $child) {
                if (null !== $style = $find($child)) {
                    return $style;
                }
            }

            return null;
        };

        return $find($result->getLayout()) ?? throw new \LogicException('The original generated before box is missing.');
    }
}
