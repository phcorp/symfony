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
use Symfony\Component\HtmlRenderer\Css\Declaration;
use Symfony\Component\HtmlRenderer\Css\DeclarationExpander;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class EmptyClipPathTest extends TestCase
{
    #[DataProvider('provideShapes')]
    public function testEmptyShapesClipPaintAndHitsWithoutRemovingNativeLayout(string $value, bool $empty)
    {
        $s = (new HtmlRenderer())->createSession('<!doctype html><style>html,body{margin:0}#under{position:absolute;left:0;top:0;width:200px;height:100px;background:blue}#target{position:absolute;left:4.25px;top:8.75px;width:96px;height:32px;background:red;clip-path:'.$value.'}</style><div id="under"></div><div id="target"></div>', new RenderingContext(480, 240, null, null, null, null, [], ''));
        $d = $s->getDocument();
        $target = $d->getElementById('target');
        $source = $d->saveHtml();
        $r = $s->render();
        $this->assertSame($empty ? 'under' : 'target', $r->getElementAt(52.25, 24.75)?->id);
        $b = $r->getBounds($target)[0];
        $this->assertSame([4.25, 8.75, 96.0, 32.0], [$b->x, $b->y, $b->width, $b->height]);
        $clips = array_values(array_filter($r->getDisplayList()->getOperations(), static fn ($op) => 'push-clip' === $op['type'] && (($op['width'] ?? 1) <= 0 || ($op['height'] ?? 1) <= 0)));
        $this->assertSame($empty, (bool) $clips);
        $this->assertSame($target, $d->getElementById('target'));
        $this->assertSame($source, $d->saveHtml());
    }

    public static function provideShapes(): iterable
    {
        foreach (['inset(50%)', 'inset(0 50%)', 'inset(20% 0 80% 0)', 'inset(calc(25% + 25%))', 'inset(50% round 8px / 4px)', 'rect(0 0 0 0)', 'rect(0 0% 100% 0%)', 'rect(0 0 0 0 round 4px)'] as $v) {
            yield $v => [$v, true];
        }
        foreach (['none', 'inset(25%)', 'rect(0 96px 32px 0)', 'circle(40%)', 'inset(50%) margin-box'] as $v) {
            yield $v => [$v, false];
        }
    }

    #[DataProvider('provideInvalidShapes')]
    public function testMalformedRecognizedShapesCannotReplaceAnEarlierValidClip(string $value)
    {
        $this->assertSame([], DeclarationExpander::expand(new Declaration('clip-path', $value)));
        $s = (new HtmlRenderer())->createSession('<!doctype html><style>#target{width:96px;height:32px;clip-path:inset(50%);clip-path:'.$value.'}</style><div id="target"></div>', new RenderingContext(200, 100));
        $r = $s->render();
        $this->assertSame('inset(50%)', $r->getComputedStyle($s->getDocument()->getElementById('target'))['clip-path']);
    }

    public static function provideInvalidShapes(): iterable
    {
        foreach (['inset', 'rect', 'inset (50%)', 'rect (0 0 0 0)', 'inset(auto)', 'inset(50% round 1px / / 2px)', 'inset(50% round bogus)', 'inset(50% round -1px)', 'inset(50% round 1px /)', 'inset(50% round 1px / 2px / 3px)', 'rect(0,0,0,0)', 'rect(0 10 20 0)', 'inset(50%) bogus-box', 'bogus-box inset(50%)', 'inset(50% 0 0 0 0)'] as $v) {
            yield $v => [$v];
        }
    }

    public function testClippingPreservesFocusAndLayoutAcrossMutationAndPositionedChildren()
    {
        $session = (new HtmlRenderer())->createSession(
            '<!doctype html><style>html,body{margin:0}'
            .'#under{position:absolute;width:200px;height:100px;background:blue}'
            .'#owner{position:absolute;width:100px;height:50px;clip:rect(0 100px 50px 0);clip-path:inset(50%)}'
            .'#child{position:absolute;left:120px;top:10px;width:30px;height:20px;background:red}</style>'
            .'<div id="under"></div><div id="owner"><input id="field"><div id="child"></div></div>',
            new RenderingContext(240, 120),
        );
        $document = $session->getDocument();
        $field = $document->getElementById('field');
        $owner = $document->getElementById('owner');
        $child = $document->getElementById('child');
        $session->focus($field);
        $result = $session->render();
        $this->assertSame($field, $session->getFocusedElement());
        $this->assertNotEmpty($result->getBounds($field));
        $this->assertSame('under', $result->getElementAt(130, 15)?->id);
        $this->assertNotSame($child, $result->getElementAt(130, 15));
        $owner->setAttribute('style', 'clip:auto;clip-path:none');
        $result = $session->render();
        $this->assertSame($child, $result->getElementAt(130, 15));
        $this->assertSame($field, $session->getFocusedElement());
        $owner->setAttribute('style', 'clip:auto;clip-path:rect(0 0 0 0)');
        $this->assertSame('under', $session->render()->getElementAt(130, 15)?->id);
    }

    #[DataProvider('provideReferenceBoxes')]
    public function testReferenceBoxesResolveBeforeDetectingEmptyShapes(string $box, string $shape, bool $empty)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>html,body{margin:0}#under{position:absolute;width:200px;height:100px}#target{position:absolute;width:80px;height:40px;padding:10px;border:5px solid;clip-path:'.$box.' '.$shape.'}</style><div id="under"></div><div id="target"></div>', new RenderingContext(240, 120, null, null, null, null, [], ''));
        $this->assertSame($empty ? 'under' : 'target', $session->render()->getElementAt(20, 20)?->id);
    }

    public static function provideReferenceBoxes(): iterable
    {
        foreach (['border-box', 'padding-box', 'content-box'] as $box) {
            yield $box.' empty' => [$box, 'inset(50%)', true];
            yield $box.' nonempty' => [$box, 'inset(25%)', false];
            yield $box.' reference size' => [$box, 'inset(20px)', 'content-box' === $box];
        }
    }

    public function testOtherValidShapesRemainAdmittedWithoutClaimingTheirPaintSupport()
    {
        foreach (['circle(40%)', 'url("inset(50%)")', 'url("inset")', 'shape(from 0 0, line to 100% 100%)', 'polygon(0 0, 100% 0, 0 100%)', 'none', 'inset(0 round 1px 2px 3px 4px / 5% 6%)', 'rect(auto auto auto auto)'] as $value) {
            $this->assertCount(1, DeclarationExpander::expand(new Declaration('clip-path', $value)));
        }
    }

    public function testTheWholePathValueIsBoundedBeforeTokenizationOrValidation()
    {
        $queries = 0;
        $validate = static function (string $part, bool $negative) use (&$queries): bool {
            ++$queries;

            return true;
        };
        foreach (['circle('.str_repeat(' ', 65530).')', str_repeat('none ', 14000)] as $value) {
            $this->assertNull(\Symfony\Component\HtmlRenderer\Css\RectClipParser::parsePath($value, $validate));
            $this->assertSame([], DeclarationExpander::expand(new Declaration('clip-path', $value)));
        }
        $this->assertNull(\Symfony\Component\HtmlRenderer\Css\RectClipParser::parsePath(str_repeat(' ', 65537), $validate));
        $this->assertSame(0, $queries);
        $this->assertSame([], \Symfony\Component\HtmlRenderer\Css\RectClipParser::parsePath('circle(40%)', $validate));
        $this->assertSame([], \Symfony\Component\HtmlRenderer\Css\RectClipParser::parsePath('circle('.str_repeat(' ', 65528).')', $validate));
    }
}
