<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Content\ContentLayout;
use Symfony\Component\HtmlRenderer\Content\IntrinsicSize;
use Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\HtmlRenderer\Tests\BrowserReference\SolidPaintSampler;
use Symfony\Component\HtmlRenderer\Text\TextSelection;

final class VisibilityCollapseTest extends TestCase
{
    #[DataProvider('provideChildren')]
    public function testNonTableCollapseHidesOwnPaintAndHitsButAllowsVisibleChildren(bool $visible)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0}</style><div id="owner" style="visibility:collapse;background:red;width:80px;height:40px"><div id="child" style="'.($visible ? 'visibility:visible;' : '').'background:blue;width:20px;height:20px"></div></div><div id="after">After</div>');
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $this->assertSame(40.0, $result->getBounds($document->getElementById('owner'))[0]->height);
        $this->assertSame(40.0, $result->getBounds($document->getElementById('after'))[0]->y);
        $this->assertSame([255, 255, 255, 255], SolidPaintSampler::sample($result->getDisplayList(), 40.0, 30.0));
        $this->assertNotSame($document->getElementById('owner'), $result->getElementAt(40.0, 30.0));
        $this->assertSame($visible ? [0, 0, 255, 255] : [255, 255, 255, 255], SolidPaintSampler::sample($result->getDisplayList(), 5.0, 5.0));
        if ($visible) {
            $this->assertSame($document->getElementById('child'), $result->getElementAt(5.0, 5.0));
        } else {
            $this->assertNotSame($document->getElementById('child'), $result->getElementAt(5.0, 5.0));
        }
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideChildren(): iterable
    {
        yield 'inherited collapse' => [false];
        yield 'visible override' => [true];
    }

    public function testCollapsedTextDoesNotExposeCaretPositions()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><input>');
        $element = $document->querySelector('input');
        foreach (['visible', 'collapse'] as $visibility) {
            $box = new Box($element, 'inline-block', ['font-size' => '16px', 'line-height' => '16px', 'width' => '100px', 'visibility' => $visibility], [], 'text', null, new TextSelection(0, 0));
            $layout = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 100, 100);
            $display = (new Painter())->paint($layout);
            $result = new RenderingResult($document, new \SplObjectStorage(), $layout, $display);
            if ('collapse' === $visibility) {
                $this->assertNull($result->getTextPosition($element, 1.0, 1.0));
                $this->assertNotContains('text', array_column($display->getOperations(), 'type'));
            } else {
                $this->assertNotNull($result->getTextPosition($element, 1.0, 1.0));
                $this->assertContains('text', array_column($display->getOperations(), 'type'));
            }
        }
    }

    public function testCollapsedReplacedContentDoesNotExposePaintOrEmbeddedPointerWitnesses()
    {
        $provider = new class implements ReplacedContentInterface {
            public function getIntrinsicSize(): IntrinsicSize
            {
                return new IntrinsicSize(20, 20, 20);
            }

            public function layout(float $width, float $availableHeight): ContentLayout
            {
                return new ContentLayout(20, new DisplayList([['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 20.0, 'height' => 20.0, 'color' => 'blue']]));
            }
        };
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0}custom-view{display:block;visibility:collapse}</style><custom-view id="content"></custom-view>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(100, 100, null, null, null, null, [], '', [], null, static fn (\Dom\Element $element) => 'custom-view' === $element->localName ? $provider : null));
        $this->assertSame(20.0, $result->getBounds($document->getElementById('content'))[0]->height);
        $this->assertFalse($result->isContentPointVisible($document->getElementById('content'), 5.0, 5.0));
        $this->assertSame([255, 255, 255, 255], SolidPaintSampler::sample($result->getDisplayList(), 5.0, 5.0));
    }

    public function testCollapsedTextDoesNotContributeToTheAncestorsBackgroundTextMask()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0}body{font:16px/16px monospace}</style><div style="background:blue;background-clip:text;color:transparent"><span style="visibility:collapse">hidden</span><span>shown</span></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $masks = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => isset($op['text-mask'])));
        $this->assertCount(1, $masks);
        $this->assertSame(['shown'], array_column($masks[0]['text-mask'], 'text'));
    }

    #[DataProvider('provideRowGroups')]
    public function testCollapsedRowGroupShadowsFollowTheirComputedDisplayRole(string $tag, string $display, bool $shadow)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0}td{padding:0;width:80px;height:20px}</style><table style="border-spacing:0"><'.$tag.' id="group" style="display:'.$display.';visibility:collapse;box-shadow:0 0 8px 4px red"><tr><td style="visibility:visible;background:blue"></td></tr></'.$tag.'></table>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $this->assertSame(0.0, $result->getBounds($document->getElementById('group'))[0]->height);
        $this->assertSame($shadow, array_any($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'box-shadow' === $op['type'] && 0.0 === $op['height']), 'Chrome paints only ordinary row-group shadows at their collapsed zero-height geometry.');
    }

    public static function provideRowGroups(): iterable
    {
        yield 'ordinary row group' => ['tbody', 'table-row-group', true];
        yield 'header group' => ['thead', 'table-header-group', false];
        yield 'footer group' => ['tfoot', 'table-footer-group', false];
        yield 'header changed to ordinary group' => ['thead', 'table-row-group', true];
        yield 'ordinary group changed to header' => ['tbody', 'table-header-group', false];
    }
}
