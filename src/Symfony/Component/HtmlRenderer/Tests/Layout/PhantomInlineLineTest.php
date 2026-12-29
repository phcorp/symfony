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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class PhantomInlineLineTest extends TestCase
{
    #[DataProvider('inlineContents')]
    public function testOnlyACompletelyPhantomLineHasZeroFlowHeight(string $inline, float $top)
    {
        $result = (new HtmlRenderer())->render('<!doctype html>'.$inline.'<div id="next">X</div>', new RenderingContext(160, 160, null, null, null, new FontStyle('monospace', 16, 16), [], 'html,body,div{display:block;margin:0}span{display:inline}'));
        $this->assertSame($top, $result->getBounds($result->getDocument()->getElementById('next'))[0]->y);
        if (null !== $control = $result->getDocument()->getElementById('control')) {
            $this->assertSame('inline', $result->getComputedStyle($control)['display']);
            $this->assertArrayNotHasKey('-renderer-atomic-inline', $result->getComputedStyle($control));
        }
        $empty = $result->getDocument()->getElementById('empty');
        if (null !== $empty) {
            $this->assertNotEmpty($result->getBounds($empty));
        }
    }

    public function testEmptyCaretAndAtomicContentKeepTheirExistingLine()
    {
        $provider = new class implements \Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface {
            public function getIntrinsicSize(): \Symfony\Component\HtmlRenderer\Content\IntrinsicSize
            {
                return new \Symfony\Component\HtmlRenderer\Content\IntrinsicSize(0, 0, 0);
            }

            public function layout(float $width, float $availableHeight): \Symfony\Component\HtmlRenderer\Content\ContentLayout
            {
                return new \Symfony\Component\HtmlRenderer\Content\ContentLayout(0, new \Symfony\Component\HtmlRenderer\Paint\DisplayList());
            }
        };
        $caret = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'inline', [], [], '', null, new \Symfony\Component\HtmlRenderer\Text\TextSelection(0, 0));
        $image = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'inline', ['width' => '0px', 'height' => '0px'], [], null, new \Symfony\Component\HtmlRenderer\Resource\ImageResource('', 'image/png', 1, 1));
        $content = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'inline', [], [], null, null, null, null, null, null, null, $provider);
        foreach ([$caret, $image, $content] as $child) {
            $box = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', ['font-size' => '16px', 'line-height' => '16px'], [$child, new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', [], [], 'X')]);
            $fragment = (new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine(new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer()))->layout($box, 160, 160);
            $this->assertSame(16.0, $fragment->children[1]->bounds->y);
        }
    }

    public static function inlineContents(): iterable
    {
        foreach (['input', 'button', 'select', 'textarea', 'progress', 'meter'] as $tag) {
            yield 'zero-sized native '.$tag => ['<'.$tag.' id="control" style="display:inline;width:0;height:0;min-height:0;padding:0;border:0;vertical-align:baseline;font:inherit">'.('input' === $tag ? '' : '</'.$tag.'>'), 16.0];
        }
        yield 'empty generated pseudo' => ['<style>span::before{content:""}</style><span id="empty"></span>', 0.0];
        yield 'authored private role is ignored' => ['<span id="empty" style="-renderer-atomic-inline:1"></span>', 0.0];
        yield 'empty' => ['<span id="empty"></span>', 0.0];
        yield 'space' => ['<span id="empty"> </span>', 0.0];
        yield 'vertical padding' => ['<span id="empty" style="padding-top:4px"></span>', 0.0];
        yield 'vertical margin' => ['<span id="empty" style="margin-top:4px"></span>', 0.0];
        yield 'background' => ['<span id="empty" style="background:blue"></span>', 0.0];
        yield 'outline' => ['<span id="empty" style="outline:1px solid red"></span>', 0.0];
        yield 'horizontal padding' => ['<span id="empty" style="padding-left:4px"></span>', 16.0];
        yield 'horizontal margin' => ['<span id="empty" style="margin-left:4px"></span>', 16.0];
        yield 'border' => ['<span id="empty" style="border:1px solid red"></span>', 16.0];
        yield 'atomic' => ['<span id="empty" style="display:inline-block"></span>', 16.0];
        yield 'break' => ['<br>', 16.0];
        yield 'hidden text still contributes' => ['<span style="visibility:hidden">X</span>', 16.0];
        yield 'combining source is not empty' => ["<span>\u{0301}</span>", 16.0];
        yield 'preserved zero-width tab' => ["<span style=\"white-space:pre;tab-size:0\">\t</span>", 16.0];
        yield 'preserved space' => ['<span style="white-space:pre"> </span>', 16.0];
    }
}
