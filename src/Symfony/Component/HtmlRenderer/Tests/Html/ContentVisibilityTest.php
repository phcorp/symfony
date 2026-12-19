<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Html;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

class ContentVisibilityTest extends TestCase
{
    public function testHiddenContentsLeaveOwnerBorderPaddingAndBackground()
    {
        $result = $this->render('<style>#w{content-visibility:hidden;border:2px solid red;padding:3px;background:blue}#child{height:40px}#w::before,#w::after{content:"generated"}</style><div id="w"><div id="child">hidden</div></div><div id="after">after</div>');
        $document = $result->getDocument();
        $owner = $document->getElementById('w');
        self::assertSame(10.0, $result->getBounds($owner)[0]->height);
        self::assertSame(10.0, $result->getBounds($document->getElementById('after'))[0]->y);
        self::assertSame([], $result->getBounds($document->getElementById('child')));
        self::assertSame($owner, $result->hitTest(4, 4));
        self::assertSame(['after'], $this->texts($result));
        self::assertSame('hidden', $result->getComputedStyle($owner)['content-visibility']);
        self::assertNotEmpty(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'rectangle' === ($operation['type'] ?? null) && 'blue' === ($operation['color'] ?? null)));
    }

    public function testHiddenContentsUseExistingIntrinsicFallbackWithoutReplacingExplicitHeight()
    {
        $result = $this->render('<style>.hidden{display:inline-block;content-visibility:hidden;contain-intrinsic-size:31px 23px;padding:3px;border:2px solid}#explicit{height:35px}</style><div id="fallback" class="hidden">long hidden text</div><div id="explicit" class="hidden">hidden</div>');
        $document = $result->getDocument();
        $fallback = $result->getBounds($document->getElementById('fallback'))[0];
        self::assertSame(41.0, $fallback->width);
        self::assertSame(33.0, $fallback->height);
        self::assertSame(45.0, $result->getBounds($document->getElementById('explicit'))[0]->height);
        self::assertSame([], $this->texts($result));
    }

    public function testVisibleMutationRestoresSameNativeSubtree()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>html,body{margin:0}#w{content-visibility:hidden}#child{height:40px}</style><div id="w"><div id="child">restored</div></div>', new RenderingContext(200, 200));
        $document = $session->getDocument();
        $child = $document->getElementById('child');
        self::assertSame([], $this->texts($session->render()));
        $document->getElementById('w')->setAttribute('style', 'content-visibility:visible');
        $visible = $session->render();
        self::assertSame($child, $document->getElementById('child'));
        self::assertSame(['restored'], $this->texts($visible));
        self::assertSame(40.0, $visible->getBounds($child)[0]->height);
        $document->getElementById('w')->setAttribute('style', 'content-visibility:hidden');
        self::assertSame([], $this->texts($session->render()));
    }

    public function testNonAtomicInlineContentsAndTableKeepTheirContentsVisible()
    {
        foreach (['<span style="display:inline">visible</span>', '<div style="display:contents">visible</div>', '<table><tr><td>visible</td></tr></table>'] as $markup) {
            $markup = str_replace(['<span ', '<div ', '<table>'], ['<span id="w" ', '<div id="w" ', '<table id="w">'], $markup);
            $result = $this->render('<style>#w{content-visibility:hidden}</style>'.$markup);
            self::assertSame(['visible'], $this->texts($result));
        }
    }

    public function testImagePresentationalDimensionsSurviveSkippedPixels()
    {
        $result = $this->render('<img id="w" width="20" height="15" style="content-visibility:hidden" src="data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%2220%22 height=%2215%22/%3E">');
        $bounds = $result->getBounds($result->getDocument()->getElementById('w'))[0];
        self::assertSame(20.0, $bounds->width);
        self::assertSame(15.0, $bounds->height);
        self::assertSame([], array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'image' === ($operation['type'] ?? null))));
    }

    public function testSkippedSubtreeDoesNotResolveNativeContentAndLeavesTabOrder()
    {
        $resolved = [];
        $context = new RenderingContext(200, 200, null, null, null, null, [], null, [], null, static function (\Dom\Element $element, array $style) use (&$resolved): null {
            $resolved[] = $element->id;

            return null;
        });
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>html,body{margin:0}#w{content-visibility:hidden}</style><div id="w"><input id="hidden" value="hidden"></div><input id="visible" value="visible">', $context);
        $session->render();
        self::assertContains('w', $resolved);
        self::assertNotContains('hidden', $resolved);
        self::assertTrue($session->focusNext());
        self::assertSame('visible', $session->getFocusedElement()?->id);
    }

    public function testHiddenKeywordIsCaseInsensitive()
    {
        self::assertSame([], $this->texts($this->render('<div style="content-visibility:HIDDEN">hidden</div>')));
    }

    public function testSkippedControlsRetainDefaultAndAuthoredSizingWithoutTheirLabels()
    {
        $result = $this->render('<style>input,textarea,button,select{font-size:16px;line-height:16px;border:1px solid;padding:2px;content-visibility:hidden}#explicit{width:50px;height:30px}</style><input id="input" value="hidden"><textarea id="textarea">hidden</textarea><button id="button">hidden label</button><input id="explicit" value="hidden">');
        $document = $result->getDocument();
        foreach (['input' => [166.0, 22.0], 'textarea' => [166.0, 38.0], 'button' => [6.0, 6.0], 'explicit' => [56.0, 36.0]] as $id => [$width, $height]) {
            $bounds = $result->getBounds($document->getElementById($id))[0];
            self::assertSame($width, $bounds->width, $id);
            self::assertSame($height, $bounds->height, $id);
        }
        self::assertSame([], $this->texts($result));
    }

    public function testNaturalImageIsZeroSizedButInlinePresentationalDimensionsRemain()
    {
        $source = 'data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%2220%22 height=%2215%22/%3E';
        $result = $this->render('<img id="natural" style="content-visibility:hidden" src="'.$source.'"><img id="sized" style="display:inline;content-visibility:hidden" width="20" height="15" src="'.$source.'">');
        $document = $result->getDocument();
        $natural = $result->getBounds($document->getElementById('natural'))[0];
        self::assertSame(0.0, $natural->width);
        self::assertSame(0.0, $natural->height);
        $sized = $result->getBounds($document->getElementById('sized'))[0];
        self::assertSame(20.0, $sized->width);
        self::assertSame(15.0, $sized->height);
        self::assertSame([], array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => \in_array($operation['type'] ?? '', ['image', 'svg'], true))));
    }

    public function testInlineReplacementSkipsNaturalContentButRetainsAuthoredGeometry()
    {
        $provider = new class implements \Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface {
            public function getIntrinsicSize(): \Symfony\Component\HtmlRenderer\Content\IntrinsicSize
            {
                throw new \LogicException('Skipped natural sizing must not query opaque content.');
            }

            public function layout(float $width, float $availableHeight): \Symfony\Component\HtmlRenderer\Content\ContentLayout
            {
                throw new \LogicException('Skipped content must not be laid out.');
            }
        };
        $context = new RenderingContext(200, 200, null, null, null, null, [], null, [], null, static fn (\Dom\Element $element, array $style): ?\Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface => 'w' === $element->id ? $provider : null);
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>html,body{margin:0}</style><span id="w" style="display:inline;content-visibility:hidden;width:20px;height:15px">hidden</span>', $context);
        $result = $session->render();
        $bounds = $result->getBounds($session->getDocument()->getElementById('w'))[0];
        self::assertSame(20.0, $bounds->width);
        self::assertSame(15.0, $bounds->height);
        self::assertSame([], $this->texts($result));
        foreach (['input type="range"', 'progress', 'textarea'] as $tag) {
            $session = (new HtmlRenderer())->createSession('<!doctype html><'.$tag.' id="w" style="content-visibility:hidden"></'.explode(' ', $tag)[0].'>', $context);
            $bounds = $session->render()->getBounds($session->getDocument()->getElementById('w'))[0];
            self::assertSame(0.0, $bounds->width, $tag);
            self::assertSame(0.0, $bounds->height, $tag);
        }
    }

    public function testOrdinaryTextareaStillIgnoresAnInputTypeAttribute()
    {
        self::assertSame(['visible'], $this->texts($this->render('<textarea type="password">visible</textarea>')));
    }

    public function testInputHiddenTypeRemainsAbsentAndAuthoredPickerIconRemains()
    {
        $result = $this->render('<style>select{width:40px;height:20px;content-visibility:hidden}select::picker-icon{content:"v"}</style><input id="hidden" type="hidden" style="content-visibility:hidden" value="hidden"><select><option>hidden label</option></select>');
        self::assertSame([], $result->getBounds($result->getDocument()->getElementById('hidden')));
        self::assertSame(['v'], $this->texts($result));
    }

    public function testSkippedControlAutoDimensionsStillUseTheirNativeDefaults()
    {
        $result = $this->render('<style>input,textarea{font-size:16px;line-height:16px;border:1px solid;padding:2px;content-visibility:hidden;width:auto;height:auto}</style><input id="input"><textarea id="textarea"></textarea>');
        foreach (['input' => 22.0, 'textarea' => 38.0] as $id => $height) {
            $bounds = $result->getBounds($result->getDocument()->getElementById($id))[0];
            self::assertSame(166.0, $bounds->width, $id);
            self::assertSame($height, $bounds->height, $id);
        }
        self::assertSame('auto', $result->getComputedStyle($result->getDocument()->getElementById('input'))['width']);
    }

    public function testHiddenInlineSvgRetainsItsOwnDimensionsWithoutPaintingChildren()
    {
        $result = $this->render('<svg id="svg" width="20" height="15" style="content-visibility:hidden"><rect width="20" height="15" fill="red"/></svg>');
        $svg = $result->getDocument()->querySelector('svg');
        self::assertInstanceOf(\Dom\Element::class, $svg);
        self::assertSame('http://www.w3.org/2000/svg', $svg->namespaceURI);
        self::assertSame('20px', $result->getComputedStyle($svg)['width']);
        self::assertSame('15px', $result->getComputedStyle($svg)['height']);
        $bounds = $result->getBounds($svg)[0];
        self::assertSame(20.0, $bounds->width);
        self::assertSame(15.0, $bounds->height);
        self::assertSame([], array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => \in_array($operation['type'] ?? '', ['image', 'svg'], true))));
    }

    public function testHiddenInlineSvgNaturalAndViewBoxSizesAreSuppressed()
    {
        foreach (['', 'viewBox="0 0 20 15"'] as $attributes) {
            $result = $this->render('<svg '.$attributes.' style="content-visibility:hidden"><rect width="20" height="15" fill="red"/></svg>');
            $bounds = $result->getBounds($result->getDocument()->querySelector('svg'))[0];
            self::assertSame(0.0, $bounds->width, $attributes);
            self::assertSame(0.0, $bounds->height, $attributes);
            self::assertSame([], array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => \in_array($operation['type'] ?? '', ['image', 'svg'], true))));
        }
    }

    private function render(string $html): RenderingResult
    {
        return (new HtmlRenderer())->createSession('<!doctype html><style>html,body{margin:0}</style>'.$html, new RenderingContext(200, 200))->render();
    }

    private function texts(RenderingResult $result): array
    {
        return array_values(array_map(static fn (array $operation): string => $operation['text'], array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === ($operation['type'] ?? null))));
    }
}
