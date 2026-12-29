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
use Symfony\Component\HtmlRenderer\Animation\Timeline;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FlexFactorRangeTest extends TestCase
{
    private const MAXIMUM = '3.4028234663852886e38';

    #[DataProvider('numericFactors')]
    public function testComputedNumericFactorsSaturateBeforeLayout(string $declarations, string $property)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0}main{display:flex;width:320px}main>*{min-width:0;flex:1 1 240px;'.$declarations.'}</style><main><div id="a">a</div><div id="b">b</div></main>');
        $styles = (new StyleResolver())->resolve($document, 400, 200);
        $this->assertSame(self::MAXIMUM, $styles[$document->getElementById('a')][$property]);
        foreach ([false, true] as $session) {
            $renderer = new HtmlRenderer();
            $context = new RenderingContext(400, 200);
            $result = $session ? $renderer->createSession($document, $context)->render() : $renderer->render($document, $context);
            foreach (['a', 'b'] as $id) {
                $owner = $document->getElementById($id);
                $this->assertSame(self::MAXIMUM, $result->getComputedStyle($owner)[$property]);
                $this->assertSame(160.0, $result->getBounds($owner)[0]->width);
            }
        }
    }

    public static function numericFactors(): iterable
    {
        yield 'grow' => ['flex-grow:1e308;flex-basis:0px', 'flex-grow'];
        yield 'shrink' => ['flex-shrink:1e308', 'flex-shrink'];
        yield 'overflowing numeric literal' => ['flex-grow:1e309;flex-basis:0px', 'flex-grow'];
        yield 'variable' => ['--factor:1e308;flex-grow:var(--factor);flex-basis:0px', 'flex-grow'];
        yield 'numeric shorthand' => ['flex:1e308 1 0px', 'flex-grow'];
        yield 'whole shorthand variable' => ['--flex:1e308 1 0px;flex:var(--flex)', 'flex-grow'];
    }

    public function testOrdinaryNumericSpellingAndOrderArePreserved()
    {
        foreach (['0', '0.12345678901234567', '3.4e38', '3.4028234663852886e38', '400.0', '4e2'] as $value) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#a{color:red;flex-grow:'.$value.';background:blue;flex-shrink:'.$value.'}</style><div id="a"></div>');
            $styles = (new StyleResolver())->resolve($document, 320, 100);
            $style = $styles[$document->getElementById('a')];
            $this->assertSame($value, $style['flex-grow']);
            $this->assertSame($value, $style['flex-shrink']);
            $keys = array_flip(array_keys($style));
            $this->assertLessThan($keys['flex-grow'], $keys['color']);
            $this->assertLessThan($keys['flex-shrink'], $keys['background-color']);
        }
    }

    public function testUnequalHugeAuthoredFactorsHaveTheSameComputedRange()
    {
        $result = (new HtmlRenderer())->render('<!doctype html><style>html,body{margin:0}main{display:flex;width:320px}#a{flex:1e308 1 0px}#b{flex:1e307 1 0px}</style><main><div id="a">a</div><div id="b">b</div></main>', new RenderingContext(400, 100));
        foreach (['a', 'b'] as $id) {
            $element = $result->getDocument()->getElementById($id);
            $this->assertSame(self::MAXIMUM, $result->getComputedStyle($element)['flex-grow']);
            $this->assertSame(160.0, $result->getBounds($element)[0]->width);
        }
    }

    public function testInheritedAndPseudoFactorsPreserveDeclaredProvenance()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p{flex-grow:1e308}span{flex-grow:inherit}p::before{content:"X";flex-shrink:1e309}</style><p id="p"><span id="s">Y</span></p>');
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 320, 100);
        $p = $document->getElementById('p');
        $this->assertSame(self::MAXIMUM, $styles[$document->getElementById('s')]['flex-grow']);
        $this->assertSame(self::MAXIMUM, $resolver->getPseudoStyle($p, 'before')['flex-shrink']);
        $this->assertSame('1e308', $resolver->getCascadeRecord($p)['cascaded']['flex-grow']);
        $this->assertSame('1e308', $resolver->getCascadeRecord($p)['resolved']['flex-grow']);
        $this->assertSame('1e309', $resolver->getCascadeRecord($p, 'before')['resolved']['flex-shrink']);
    }

    #[DataProvider('animatedFactors')]
    public function testTimelineUsesComputedFactorEndpoints(string $css, bool $pseudo, bool $keyframes)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>'.$css.'</style><p id="p">Y</p>');
        $target = $document->getElementById('p');
        $resolver = new StyleResolver();
        $timeline = new Timeline();
        $resolver->resolve($document, 320, 100, [], $timeline);
        if (!$keyframes) {
            $target->setAttribute('class', 'changed');
            $resolver->resolve($document, 320, 100, [], $timeline);
        }
        $styles = $resolver->resolve($document, 320, 100, [], $timeline, .5);
        $style = $pseudo ? $resolver->getPseudoStyle($target, 'before') : $styles[$target];
        $this->assertSame((float) self::MAXIMUM / 2, (float) $style['flex-grow']);
    }

    public function testAnimatedCustomFactorIsSaturatedAfterDependencyResolution()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>@keyframes f{from,to{--factor:1e308}}p{--factor:0;flex-grow:var(--factor);animation:f 1s linear both}</style><p id="p">X</p>');
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 320, 100, [], new Timeline());
        $style = $styles[$document->getElementById('p')];
        $this->assertSame('1e308', $style['--factor']);
        $this->assertSame(self::MAXIMUM, $style['flex-grow']);
    }

    public function testOvershootingAnimationsRespectTheComputedFactorRange()
    {
        foreach ([false, true] as $pseudo) {
            $selector = $pseudo ? 'p::before' : 'p';
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>@keyframes f{from{flex-grow:0}to{flex-grow:1e308}}'.$selector.'{content:"X";animation:f 1s cubic-bezier(.5,0,.5,2) both}</style><p id="p">Y</p>');
            $target = $document->getElementById('p');
            $resolver = new StyleResolver();
            $timeline = new Timeline();
            $resolver->resolve($document, 320, 100, [], $timeline);
            $styles = $resolver->resolve($document, 320, 100, [], $timeline, .8);
            $style = $pseudo ? $resolver->getPseudoStyle($target, 'before') : $styles[$target];
            $this->assertSame(self::MAXIMUM, $style['flex-grow']);
        }
    }

    public function testAbsentFactorsStayAbsentFromPrincipalAndPseudoRecords()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p::before{content:"X"}</style><p id="p">Y</p>');
        $resolver = new StyleResolver();
        $resolver->resolve($document, 320, 100, [], new Timeline());
        $target = $document->getElementById('p');
        foreach ([null, 'before'] as $pseudo) {
            foreach (['computed', 'resolved', 'cascaded'] as $key) {
                $record = $resolver->getCascadeRecord($target, $pseudo);
                $this->assertArrayNotHasKey('flex-grow', $record[$key]);
                $this->assertArrayNotHasKey('flex-shrink', $record[$key]);
            }
        }
    }

    public function testSaturationIsIndependentOfSerializationPrecision()
    {
        $previous = ini_set('serialize_precision', '3');
        try {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p{flex-grow:1e309;flex-shrink:.12345678901234567}</style><p id="p">X</p>');
            $styles = (new StyleResolver())->resolve($document, 320, 100);
            $style = $styles[$document->getElementById('p')];
            $this->assertSame(self::MAXIMUM, $style['flex-grow']);
            $this->assertSame('.12345678901234567', $style['flex-shrink']);
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    public static function animatedFactors(): iterable
    {
        yield 'transition' => ['p{flex-grow:0;transition:flex-grow 1s linear}p.changed{flex-grow:1e308}', false, false];
        yield 'variable transition' => ['p{--f:0;flex-grow:var(--f);transition:flex-grow 1s linear}p.changed{--f:1e309}', false, false];
        yield 'pseudo transition' => ['p::before{content:"X";flex-grow:0;transition:flex-grow 1s linear}p.changed::before{flex-grow:1e308}', true, false];
        yield 'keyframes' => ['@keyframes f{from{flex-grow:0}to{flex-grow:1e308}}p{animation:f 1s linear both}', false, true];
        yield 'variable keyframe' => ['@keyframes f{from{flex-grow:0}to{flex-grow:var(--f)}}p{--f:1e309;animation:f 1s linear both}', false, true];
        yield 'pseudo keyframes' => ['@keyframes f{from{flex-grow:0}to{flex-grow:1e308}}p::before{content:"X";animation:f 1s linear both}', true, true];
    }
}
