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

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class AtomicInlineOverflowTest extends TestCase
{
    public function testInlineBlockAutoHeightContainsItsFloatAtZeroFontSize()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0}#host{display:inline-block;font-size:0;line-height:0;border:1px solid}#float{float:left;width:16px;height:16px}</style><span id="host"><span id="float"></span></span>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $this->assertSame(18.0, $result->getBounds($document->getElementById('host'))[0]->height);
        $this->assertSame(16.0, $result->getBounds($document->getElementById('float'))[0]->height);
    }

    public function testAnOversizedWordMovesBelowTheFloatBeforeOverflowing()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0}p{font:16px/20px monospace}#box{display:inline-block;width:20px;height:20px;border:1px solid}i{float:left;width:16px;height:16px}</style><p><span id="box"><i></i><span>one two three four</span></span>Z</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(96, 160));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && 'one' === $operation['text']));
        $this->assertCount(1, $text);
        $this->assertSame([1.0, 17.0], [$text[0]['x'], $text[0]['y']]);
    }

    public function testNoWrapTextOverflowsBesideItsFloat()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0}p{font:16px/20px monospace}#box{display:inline-block;white-space:nowrap;border:1px solid}i{float:left;width:16px;height:16px}</style><p><span id="box"><i></i><span>one two three four</span></span>Z</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(96, 160));
        $this->assertSame(22.0, $result->getBounds($document->getElementById('box'))[0]->height);
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && 'one two three four' === $operation['text']));
        $this->assertCount(1, $text);
        $this->assertSame([17.0, 1.0], [$text[0]['x'], $text[0]['y']]);
    }

    public function testAtomicInternalNoWrapDoesNotPreventTheParentLineBreak()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0}p{font:16px/20px monospace}span{display:inline-block;white-space:nowrap;width:175px;height:20px}</style><p>A <span id="box">X</span>Z</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(96, 160));
        $bounds = $result->getBounds($document->getElementById('box'))[0];
        $this->assertSame([0.0, 20.0], [$bounds->x, $bounds->y]);
    }

    public function testPreservedBreakResetsTheIntrinsicInlineContributionOfAnEarlierFloat()
    {
        foreach ([16, 40] as $floatHeight) {
            foreach (["one\ntwo three" => 74.0, "two three\none" => 90.0] as $text => $width) {
                $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0}p{font:16px/20px monospace}#box{display:inline-block;white-space:pre;border:1px solid}i{float:left;width:16px;height:'.$floatHeight.'px}</style><p><span id="box"><i></i><span>'.$text.'</span></span>Z</p>');
                $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
                $bounds = $result->getBounds($document->getElementById('box'))[0];
                $this->assertSame($width, $bounds->width);
                $this->assertEqualsWithDelta(42.0, $bounds->height, 1e-9);
            }
        }
    }

    #[RunInSeparateProcess]
    public function testIntrinsicPreparationDoesNotChargePreservedFragmentsRepeatedly()
    {
        $text = new Box(null, 'inline', ['white-space' => 'pre', '-renderer-preserved-breaks' => '1'], [], str_repeat("a\n", 15000));
        $box = new Box(null, 'block', ['font-size' => '16px', 'line-height' => '20px'], [new Box(null, 'inline-block', ['white-space' => 'pre'], [$text])]);
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 160, 160);
        $this->assertSame(300000.0, $fragment->children[0]->bounds->height);
    }

    #[RunInSeparateProcess]
    public function testPlacementReusesAnExpansionAboveHalfTheExistingLimit()
    {
        $text = new Box(null, 'inline', ['white-space' => 'pre', '-renderer-preserved-breaks' => '1'], [], str_repeat("\n", 50001));
        $box = new Box(null, 'block', ['font-size' => '16px', 'line-height' => '20px'], [new Box(null, 'inline-block', ['white-space' => 'pre'], [$text])]);
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 160, 160);
        $this->assertSame(1000020.0, $fragment->children[0]->bounds->height);
    }

    public function testPreservedExpansionStillRejectsTheExistingFragmentLimit()
    {
        $text = new Box(null, 'inline', ['white-space' => 'pre', '-renderer-preserved-breaks' => '1'], [], str_repeat("a\n", 50001));
        $box = new Box(null, 'block', ['font-size' => '16px', 'line-height' => '20px'], [new Box(null, 'inline-block', ['white-space' => 'pre'], [$text])]);
        $this->expectException(\LengthException::class);
        $this->expectExceptionMessage('Preserved text exceeds the inline fragment limit.');
        (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 160, 160);
    }

    public function testPreservedPreparationIsFreshOnEveryLayout()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><span>a</span>');
        $node = $document->querySelector('span')->firstChild;
        $node->textContent = "a\nb";
        $text = new Box($node, 'inline', ['white-space' => 'pre', '-renderer-preserved-breaks' => '1']);
        $box = new Box(null, 'block', ['font-size' => '16px', 'line-height' => '20px'], [new Box(null, 'inline-block', ['white-space' => 'pre'], [$text])]);
        $engine = new LayoutEngine(new MonospaceTextMeasurer());
        foreach (["a\nb", "ccc\nddd", '', "a\nb", ''] as $value) {
            $node->textContent = $value;
            $fragment = $engine->layout($box, 160, 160);
            $this->assertSame('' === $value ? 0.0 : (str_starts_with($value, 'a') ? 8.0 : 24.0), $fragment->children[0]->bounds->width);
        }
    }

    public function testClipUsesTheLastContentBaselineWhileHiddenUsesTheBottomEdge()
    {
        $positions = [];
        foreach (['visible', 'clip', 'hidden'] as $overflow) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0}p{margin:0;font:16px/20px monospace}span{display:inline-block;width:20px;height:20px;border:1px solid;overflow:'.$overflow.'}</style><p>A<span>one two three four</span>Z</p>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160, null, null, null, new FontStyle('monospace', 16, 20)));
            $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && 'Z' === $operation['text']));
            $this->assertCount(1, $text);
            $positions[$overflow] = $text[0]['y'];
        }
        $this->assertSame($positions['visible'], $positions['clip']);
        $this->assertGreaterThan($positions['hidden'], $positions['clip']);
    }
}
