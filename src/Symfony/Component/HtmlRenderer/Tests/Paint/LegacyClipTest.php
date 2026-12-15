<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Paint;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Paint\PaintOrder;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class LegacyClipTest extends TestCase
{
    #[DataProvider('positions')]
    public function testClipAppliesToPositionedPaintingAndHitTesting(string $position, bool $applies)
    {
        $result = (new HtmlRenderer())->render('<!doctype html><style>html,body{margin:0}#box{position:'.$position.';left:10px;top:20px;width:40px;height:30px;box-sizing:border-box;border:2px solid red;background:blue;clip:rect(5px,30px,20px,10px)}</style><div id="box"><b>Text</b></div>', new RenderingContext(200, 200));
        $box = $result->getDocument()->getElementById('box');
        $steps = array_values(array_filter(PaintOrder::build($result->getLayout()), static fn (array $step) => $step['fragment']->node === $box && 'background' === $step['type']));
        $this->assertNotEmpty($steps);
        $this->assertSame($applies, (bool) $steps[0]['clips']);
        if ($applies) {
            $rect = $steps[0]['clips'][0]['rect'];
            $this->assertEquals([20.0, 25.0, 20.0, 15.0], [$rect->x, $rect->y, $rect->width, $rect->height]);
            $this->assertNotSame($box, $result->getElementAt(11, 21));
            $this->assertSame($box, $result->getElementAt(25, 35)?->closest('#box'));
        }
    }

    #[DataProvider('rectangles')]
    public function testRectSidesUseExistingFloatLengthsAndAutoEdges(string $value, ?array $expected)
    {
        $result = (new HtmlRenderer())->render('<!doctype html><style>html,body{margin:0}</style><div id="box" style="position:absolute;left:10px;top:20px;width:40px;height:30px;font-size:20px;clip:'.$value.';background:blue"><span>Text</span></div>', new RenderingContext(200, 200));
        $box = $result->getDocument()->getElementById('box');
        $steps = array_values(array_filter(PaintOrder::build($result->getLayout()), static fn (array $step) => $step['fragment']->node === $box && 'background' === $step['type']));
        $clip = $steps[0]['fragment']->clip;
        $this->assertEquals($expected, null === $clip ? null : [$clip->x, $clip->y, $clip->width, $clip->height]);
        if (null !== $expected) {
            $owner = $steps[0]['fragment'];
            foreach (PaintOrder::build($result->getLayout()) as $step) {
                if ($step['fragment']->node === $box || $step['fragment']->node?->parentElement === $box || $step['fragment']->node?->parentElement?->parentElement === $box) {
                    $this->assertCount(1, array_filter($step['clips'], static fn (array $record) => $record['owner'] === $owner));
                }
            }
        }
    }

    public static function rectangles(): iterable
    {
        yield 'auto' => ['auto', null];
        yield 'automatic sides' => ['rect(auto,auto,auto,auto)', [0, 0, 40, 30]];
        yield 'whitespace syntax' => ['rect(5px 30px 20px 10px)', [10, 5, 20, 15]];
        yield 'relative math' => ['rect(calc(.5em + .25px), auto, calc(1em + .5px), -1.25px)', [-1.25, 10.25, 41.25, 10.25]];
        yield 'inverted empty rectangle' => ['rect(20px, 5px, 10px, 15px)', [15, 20, 0, 0]];
        yield 'zero numbers' => ['rect(0.0,0e0,-0,0)', [0, 0, 0, 0]];
        yield 'percentage invalid' => ['rect(0,50%,20px,0)', null];
        yield 'unitless nonzero invalid' => ['rect(0,30,20,0)', null];
    }

    public function testTranslatedClipIntersectsAncestorOverflowAndHitRegion()
    {
        $result = (new HtmlRenderer())->render('<!doctype html><style>html,body{margin:0}main{position:relative;width:70px;height:50px;overflow:hidden}#box{position:absolute;left:10px;top:20px;width:40px;height:30px;transform:translateX(40px);clip:rect(5px,30px,20px,10px);background:blue}</style><main><div id="box"><span>Text</span></div></main>', new RenderingContext(200, 200));
        $box = $result->getDocument()->getElementById('box');
        $this->assertSame($box, $result->getElementAt(65, 35)?->closest('#box'));
        $this->assertNotSame($box, $result->getElementAt(75, 35)?->closest('#box'));
        $this->assertNotSame($box, $result->getElementAt(51, 21)?->closest('#box'));
        $steps = array_values(array_filter(PaintOrder::build($result->getLayout()), static fn (array $step) => $step['fragment']->node === $box && 'background' === $step['type']));
        $this->assertCount(2, $steps[0]['clips']);
        $this->assertSame(40.0, $steps[0]['clips'][1]['matrix'][4]);
    }

    public function testAbsentAndAutoClipKeepTheSameDisplayList()
    {
        $renderer = new HtmlRenderer();
        $context = new RenderingContext(200, 200);
        $plain = $renderer->render('<!doctype html><div style="position:absolute;background:blue">Text</div>', $context);
        $auto = $renderer->render('<!doctype html><div style="position:absolute;background:blue;clip:auto">Text</div>', $context);
        $this->assertSame($plain->getDisplayList()->getOperations(), $auto->getDisplayList()->getOperations());
    }

    #[DataProvider('invalidRectangles')]
    public function testInvalidLaterDeclarationDoesNotEraseThePreviousClip(string $invalid)
    {
        $result = (new HtmlRenderer())->render('<!doctype html><div id="box" style="position:absolute;width:40px;height:30px;clip:rect(0,20px,20px,0);clip:'.$invalid.'">Text</div>', new RenderingContext(200, 200));
        $box = $result->getDocument()->getElementById('box');
        $this->assertSame('rect(0px, 20px, 20px, 0px)', $result->getComputedStyle($box)['clip']);
    }

    public static function invalidRectangles(): iterable
    {
        yield 'percentage' => ['rect(0,50%,20px,0)'];
        yield 'nonzero unitless' => ['rect(0,20,20px,0)'];
        yield 'three sides' => ['rect(0,20px,20px)'];
        yield 'unknown function' => ['ellipse(0,20px,20px,0)'];
    }

    public function testVariablesResolveBeforeValidationAndInvalidComputedValuesUseInitialAuto()
    {
        $renderer = new HtmlRenderer();
        $context = new RenderingContext(200, 200);
        $valid = $renderer->render('<!doctype html><div id="box" style="position:absolute;width:40px;height:30px;--shape:rect(0,20px,20px,0);clip:var(--shape)">Text</div>', $context);
        $this->assertSame('rect(0px, 20px, 20px, 0px)', $valid->getComputedStyle($valid->getDocument()->getElementById('box'))['clip']);
        $invalid = $renderer->render('<!doctype html><div id="box" style="position:absolute;width:40px;height:30px;--shape:rect(0,50%,20px,0);clip:rect(0,20px,20px,0);clip:var(--shape)">Text</div>', $context);
        $box = $invalid->getDocument()->getElementById('box');
        $this->assertSame('auto', $invalid->getComputedStyle($box)['clip'] ?? 'auto');
        $steps = array_values(array_filter(PaintOrder::build($invalid->getLayout()), static fn (array $step) => $step['fragment']->node === $box));
        $this->assertNull($steps[0]['fragment']->clip);
    }

    public function testRelativeComputedClipIsInheritedAtItsDeclaringFontSize()
    {
        $result = (new HtmlRenderer())->render('<!doctype html><style>html,body{margin:0}#parent{position:absolute;font-size:20px;width:100px;height:100px;clip:rect(1em,4em,4em,0)}#child{position:absolute;font-size:10px;width:100px;height:100px;clip:inherit;background:blue}</style><div id="parent"><div id="child">Child</div></div>', new RenderingContext(200, 200));
        foreach (['parent', 'child'] as $id) {
            $element = $result->getDocument()->getElementById($id);
            $this->assertSame('rect(20px, 80px, 80px, 0px)', $result->getComputedStyle($element)['clip']);
        }
    }

    public function testTransitionTargetsUseComputedOriginBeforeComparingDifferentFonts()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><div id="box" style="position:absolute;font-size:20px;clip:rect(1em,4em,4em,0);transition:clip 1s linear">Text</div>', new RenderingContext(200, 200));
        $box = $session->getDocument()->getElementById('box');
        $session->render();
        $session->advance(.2);
        $box->setAttribute('style', 'position:absolute;font-size:10px;clip:rect(2em,8em,8em,0);transition:clip 1s linear');
        $session->render();
        $session->advance(.5);
        $this->assertSame('rect(20px, 80px, 80px, 0px)', $session->render()->getComputedStyle($box)['clip']);
        $this->assertFalse($session->isAnimating());
    }

    public function testAnimatedFontAndVariableClipUseTheFinalFontWithoutChangingTheSource()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>@keyframes grow{from{font-size:20px}to{font-size:40px}}#box{position:absolute;animation:grow 1s linear both;--shape:rect(1em,4em,4em,0);clip:var(--shape)}</style><div id="box">Text</div>', new RenderingContext(200, 200));
        $box = $session->getDocument()->getElementById('box');
        $session->render();
        $session->advance(.5);
        $this->assertSame('rect(30px, 120px, 120px, 0px)', $session->render()->getComputedStyle($box)['clip']);
        $this->assertStringContainsString('clip:var(--shape)', $session->getDocument()->querySelector('style')->textContent);
    }

    public static function positions(): iterable
    {
        yield 'absolute' => ['absolute', true];
        yield 'fixed' => ['fixed', true];
        yield 'relative' => ['relative', false];
        yield 'static' => ['static', false];
    }
}
