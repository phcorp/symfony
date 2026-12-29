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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FontSizeKeywordTest extends TestCase
{
    #[DataProvider('provideProfiles')]
    public function testAbsoluteKeywordsUseTheExplicitDeviceMedium(float $medium, array $expected)
    {
        $html = '<!doctype html><main style="font-size:40px">';
        $keywords = ['xx-small', 'x-small', 'small', 'medium', 'large', 'x-large', 'xx-large', 'xxx-large'];
        foreach ($keywords as $index => $keyword) {
            $html .= '<p id="p'.$index.'" style="font-size:'.$keyword.'">X</p>';
        }
        $session = new HtmlRenderer()->createSession($html.'</main>', new RenderingContext(400, 2000, null, null, null, new FontStyle('serif', $medium, $medium * 1.2)));
        $result = $session->render();
        foreach ($keywords as $index => $keyword) {
            $this->assertSame((float) $expected[$index], (float) $result->getComputedStyle($session->getDocument()->getElementById('p'.$index))['font-size']);
            $this->assertTrue(new CssParser()->supports('(font-size:'.$keyword.')'));
        }
    }

    public static function provideProfiles(): iterable
    {
        yield [9.0, [9, 9, 9, 9, 11, 14, 18, 27]];
        yield [10.0, [9, 9, 9, 10, 12, 15, 20, 30]];
        yield [11.0, [9, 9, 10, 11, 13, 17, 22, 33]];
        yield [12.0, [9, 9, 10, 12, 14, 18, 24, 36]];
        yield [13.0, [9, 10, 12, 13, 16, 20, 26, 39]];
        yield [14.0, [9, 10, 12, 14, 17, 21, 28, 42]];
        yield [15.0, [9, 10, 13, 15, 18, 23, 30, 45]];
        yield [16.0, [9, 10, 13, 16, 18, 24, 32, 48]];
        yield [17.0, [10.2, 12.75, 15.13, 17, 20.4, 25.5, 34, 51]];
        yield [20.0, [12, 15, 17.8, 20, 24, 30, 40, 60]];
        yield [24.0, [14.4, 18, 21.36, 24, 28.8, 36, 48, 72]];
    }

    public function testRelativeKeywordsUseTheActualParentAndReachTextPaint()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><main style="font-size:30px"><p id="small" style="font-size:smaller">X</p><p id="large" style="font-size:larger">Y</p></main>', new RenderingContext(400, 500, null, null, null, new FontStyle('serif', 20, 24)));
        $result = $session->render();
        $this->assertSame(25.0, (float) $result->getComputedStyle($session->getDocument()->getElementById('small'))['font-size']);
        $this->assertSame(36.0, (float) $result->getComputedStyle($session->getDocument()->getElementById('large'))['font-size']);
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame([25.0, 36.0], array_column($text, 'font-size'));
    }

    public function testKeywordKeyframesUseComputedLengthsBeforeInterpolation()
    {
        foreach ([[20.0, 'medium', 'xx-large', 20.0, 30.0, 40.0], [20.0, 'smaller', 'larger', 25.0, 30.5, 36.0], [16.0, 'medium', 'xx-large', 16.0, 24.0, 32.0]] as [$medium, $from, $to, $start, $middle, $end]) {
            $session = new HtmlRenderer()->createSession('<!doctype html><style>@keyframes grow{from{font-size:'.$from.'}to{font-size:'.$to.'}}p{animation:grow 1s linear both}</style><main style="font-size:30px"><p>X</p></main>', new RenderingContext(400, 500, null, null, null, new FontStyle('serif', $medium, $medium * 1.2)));
            $p = $session->getDocument()->querySelector('p');
            foreach ([$start, $middle, $end] as $index => $expected) {
                if ($index > 0) {
                    $session->advance(.5);
                }
                $result = $session->render();
                $this->assertSame($expected, (float) $result->getComputedStyle($p)['font-size']);
                $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && 'X' === $operation['text']));
                $this->assertCount(1, $text);
                $this->assertSame($expected, $text[0]['font-size']);
            }
        }
    }

    public function testKeywordTransitionsUseTheExplicitMediumAtTheirMidpoint()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><p style="font-size:medium;transition:font-size 1s linear">X</p>', new RenderingContext(400, 200, null, null, null, new FontStyle('serif', 20, 24)));
        $p = $session->getDocument()->querySelector('p');
        $session->render();
        $p->setAttribute('style', 'font-size:xx-large;transition:font-size 1s linear');
        $session->render();
        $session->advance(.5);
        $result = $session->render();
        $this->assertSame(30.0, (float) $result->getComputedStyle($p)['font-size']);
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame(30.0, $text[0]['font-size']);
    }

    public function testPseudoKeywordAnimationsReachTheirOwnTextPaint()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>@keyframes grow{from{font-size:smaller}to{font-size:larger}}p{font-size:30px}p::before{content:"B";animation:grow 1s linear both}</style><p>X</p>', new RenderingContext(400, 200, null, null, null, new FontStyle('serif', 20, 24)));
        $session->render();
        $session->advance(.5);
        $text = array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && 'B' === $operation['text']));
        $this->assertCount(1, $text);
        $this->assertSame(30.5, $text[0]['font-size']);
    }

    public function testZeroSmallAndFractionalProfilesRemainAuthoritative()
    {
        foreach ([[0.0, 'medium', 0.0], [8.0, 'xx-small', 4.8], [13.5, 'x-large', 20.25], [20.0, '0px', 0.0], [20.0, '1px', 1.0], [20.0, 'XX-LARGE', 40.0]] as [$medium, $value, $expected]) {
            $session = new HtmlRenderer()->createSession('<!doctype html><p style="font-size:'.$value.'">X</p>', new RenderingContext(400, 200, null, null, null, new FontStyle('serif', $medium, $medium * 1.2)));
            $this->assertSame($expected, (float) $session->render()->getComputedStyle($session->getDocument()->querySelector('p'))['font-size']);
        }
    }

    public function testPseudoKeywordsUseTheProfileWithoutChangingLineHeightGrammar()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>p{font-size:40px}p::before{content:"B";font-size:medium}</style><p>X</p>', new RenderingContext(400, 200, null, null, null, new FontStyle('serif', 20, 24)));
        $p = $session->getDocument()->querySelector('p');
        $text = array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && 'B' === $operation['text']));
        $this->assertCount(1, $text);
        $this->assertSame(20.0, $text[0]['font-size']);
        $this->assertFalse(new CssParser()->supports('(line-height:xx-large)'));
        $lineSession = new HtmlRenderer()->createSession('<!doctype html><p style="font-size:16px;line-height:xx-large">X</p>', new RenderingContext(400, 200, null, null, null, new FontStyle('serif', 20, 24)));
        $this->assertSame(19.2, (float) $lineSession->render()->getComputedStyle($lineSession->getDocument()->querySelector('p'))['line-height']);
    }
}
