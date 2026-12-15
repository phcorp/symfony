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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class OpacityPercentageTest extends TestCase
{
    #[DataProvider('provideOpacities')]
    public function testOpacityUsesNumbersAndPercentagesAtTheComputedBoundary(string $value, bool $supported, float $expected)
    {
        $this->assertSame($supported, new CssParser()->supports('(opacity:'.$value.')'));
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="p" style="opacity:.7;opacity:'.$value.'">X</div>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(200, 100));
        $this->assertEqualsWithDelta($expected, (float) $result->getComputedStyle($document->getElementById('p'))['opacity'], 1e-14);
        $groups = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'push-opacity' === $operation['type']));
        $this->assertSame($expected < 1 ? [$expected] : [], array_column($groups, 'opacity'));
    }

    public static function provideOpacities(): iterable
    {
        yield ['50%', true, .5];
        yield ['200%', true, 1.0];
        yield ['-20%', true, 0.0];
        yield ['calc(50% + 10%)', true, .6];
        yield ['calc(50% / 25%)', true, 1.0];
        yield ['calc(50% + .1)', false, .7];
        yield ['calc(50% * 50%)', false, .7];
        yield ['calc(2px)', false, .7];
        yield ['half', false, .7];
        yield ['calc(infinity)', true, 1.0];
        yield ['calc(-infinity)', true, 0.0];
        yield ['calc(NaN)', true, 0.0];
    }

    public function testAnimationInterpolatesBeforeClampingAndAcrossPercentageNotation()
    {
        foreach ([['200%', '0', 1.0], ['100%', '0', .5], ['50%', '1', .75]] as [$from, $to, $expected]) {
            $session = new HtmlRenderer()->createSession('<!doctype html><style>@keyframes fade{from{opacity:'.$from.'}to{opacity:'.$to.'}}p{animation:fade 1s linear both}p::before{content:"B";animation:fade 1s linear both}</style><p>X</p>', new RenderingContext(200, 100));
            $p = $session->getDocument()->querySelector('p');
            $session->render();
            $session->advance(.5);
            $result = $session->render();
            $this->assertEqualsWithDelta($expected, (float) $result->getComputedStyle($p)['opacity'], 1e-14);
            $resolver = new \Symfony\Component\HtmlRenderer\Css\StyleResolver();
            $timeline = new \Symfony\Component\HtmlRenderer\Animation\Timeline();
            $resolver->resolve($session->getDocument(), 200, 100, [], $timeline, 0);
            $resolver->resolve($session->getDocument(), 200, 100, [], $timeline, .5);
            $this->assertEqualsWithDelta($expected, (float) $resolver->getPseudoStyle($p, 'before')['opacity'], 1e-14);
        }
    }

    public function testPseudoPercentagesReachTheirActualComputedStyles()
    {
        foreach ([['50%', '0.5'], ['200%', '1'], ['-20%', '0']] as [$value, $expected]) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p::before{content:"B";opacity:'.$value.'}</style><p>X</p>');
            $resolver = new \Symfony\Component\HtmlRenderer\Css\StyleResolver();
            $resolver->resolve($document, 200, 100);
            $this->assertSame($expected, $resolver->getPseudoStyle($document->querySelector('p'), 'before')['opacity']);
        }
    }

    public function testRawCascadeRecordsKeepThePercentageSource()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p style="opacity:50%">X</p>');
        $resolver = new \Symfony\Component\HtmlRenderer\Css\StyleResolver();
        $resolver->resolve($document, 200, 100);
        $record = $resolver->getCascadeRecord($document->querySelector('p'));
        $this->assertSame('50%', $record['cascaded']['opacity']);
        $this->assertSame('50%', $record['resolved']['opacity']);
        $this->assertSame('50%', $record['declarations']['opacity']['source-value']);
        $this->assertSame('0.5', $record['computed']['opacity']);
    }

    public function testTransitionInterpolatesPercentageAndNumericEndpoints()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><p style="opacity:50%;transition:opacity 1s linear">X</p>', new RenderingContext(200, 100));
        $p = $session->getDocument()->querySelector('p');
        $session->render();
        $p->setAttribute('style', 'opacity:1;transition:opacity 1s linear');
        $session->render();
        $session->advance(.5);
        $this->assertSame('0.75', $session->render()->getComputedStyle($p)['opacity']);
    }

    public function testExpectedNumberUsesTheExistingDimensionAlgebra()
    {
        $resolve = static fn (string $token): ?float => is_numeric($token) ? (float) $token : (str_ends_with($token, 'px') && is_numeric(substr($token, 0, -2)) ? (float) substr($token, 0, -2) : null);
        $this->assertSame(2.0, \Symfony\Component\HtmlRenderer\Css\Length::evaluate('2', $resolve, null, 'number'));
        $this->assertSame(2.0, \Symfony\Component\HtmlRenderer\Css\Length::evaluate('calc(2px / 1px)', $resolve, null, 'number'));
        $this->assertNull(\Symfony\Component\HtmlRenderer\Css\Length::evaluate('2px', $resolve, null, 'number'));
        $this->assertNull(\Symfony\Component\HtmlRenderer\Css\Length::evaluate('calc(1px + 1)', $resolve, null, 'number'));
    }

    public function testAbsentAndOrdinaryNumericOpacityKeepTheirExistingShape()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><p>X</p><i style="opacity:.5">Y</i>', new RenderingContext(200, 100));
        $result = $session->render();
        $this->assertArrayNotHasKey('opacity', $result->getComputedStyle($session->getDocument()->querySelector('p')));
        $this->assertSame('.5', $result->getComputedStyle($session->getDocument()->querySelector('i'))['opacity']);
    }
}
