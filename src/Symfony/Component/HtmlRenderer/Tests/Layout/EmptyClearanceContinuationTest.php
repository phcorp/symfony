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
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class EmptyClearanceContinuationTest extends TestCase
{
    #[DataProvider('provideMargins')]
    public function testContentAfterAnEmptyClearingPseudoKeepsTheEstablishedClearance(int $margin, bool $nested)
    {
        $child = '<p id="child" style="margin-top:'.$margin.'px">C</p>';
        if ($nested) {
            $child = '<section>'.$child.'</section>';
        }
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}.c::before{content:"";display:block;clear:left}</style><div style="float:left;width:8px;height:48px">F</div><div id="owner" class="c">'.$child.'</div>');
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $this->assertSame(48.0 + $margin, $result->getBounds($document->getElementById('child'))[0]->y);
        $this->assertSame(max(48.0, 64.0 + $margin), $result->getBounds($document->getElementById('owner'))[0]->height);
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('provideMatchingControls')]
    public function testOnlyMatchingInFlowFloatsCutTheDescendantMarginContribution(string $floatStyle, string $clear, int $ownMargin, ?float $floatY, float $ownerY, float $ownerHeight, float $childY)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}.c::before{content:"";display:block;clear:'.$clear.'}</style>'.('' === $floatStyle ? '' : '<div id="float" style="'.$floatStyle.'">F</div>').'<div id="owner" class="c" style="margin-top:'.$ownMargin.'px"><p id="child" style="margin-top:16px">C</p></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $owner = $result->getBounds($document->getElementById('owner'))[0];
        $this->assertSame([$ownerY, $ownerHeight], [$owner->y, $owner->height]);
        $this->assertSame($childY, $result->getBounds($document->getElementById('child'))[0]->y);
        if (null !== $floatY) {
            $this->assertSame($floatY, $result->getBounds($document->getElementById('float'))[0]->y);
        } elseif (null !== $float = $document->getElementById('float')) {
            $this->assertSame([], $result->getBounds($float));
        }
    }

    public static function provideMatchingControls(): iterable
    {
        yield 'no float' => ['', 'left', 0, null, 16.0, 16.0, 16.0];
        yield 'wrong side' => ['float:right;width:8px;height:48px', 'left', 0, 16.0, 16.0, 16.0, 16.0];
        yield 'clear none' => ['float:left;width:8px;height:48px', 'none', 0, 16.0, 16.0, 16.0, 16.0];
        yield 'zero-height matching float' => ['float:left;width:8px;height:0', 'left', 0, 0.0, 0.0, 32.0, 16.0];
        yield 'natural-height matching float' => ['float:left;width:8px;height:auto', 'left', 0, 0.0, 0.0, 48.0, 32.0];
        yield 'own margin remains collapsible' => ['float:left;width:8px;height:48px', 'left', 16, 16.0, 16.0, 80.0, 80.0];
        yield 'larger own margin remains collapsible' => ['float:left;width:8px;height:48px', 'left', 80, 80.0, 80.0, 80.0, 144.0];
        yield 'hidden source does not count' => ['display:none;float:left;width:8px;height:48px', 'left', 0, null, 16.0, 16.0, 16.0];
        yield 'positioned source does not count' => ['position:absolute;float:left;width:8px;height:48px', 'left', 0, 16.0, 16.0, 16.0, 16.0];
        yield 'relative painting does not move the exclusion' => ['position:relative;top:16px;float:left;width:8px;height:48px', 'left', 0, 16.0, 0.0, 80.0, 64.0];
    }

    public function testTheSameClearanceAppliesToOrdinaryEmptyElements()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}</style><div id="float" style="float:left;width:8px;height:48px">F</div><div id="owner"><div style="clear:left"></div><p id="child" style="margin-top:16px">C</p></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $this->assertSame(0.0, $result->getBounds($document->getElementById('float'))[0]->y);
        $this->assertSame(64.0, $result->getBounds($document->getElementById('child'))[0]->y);
        $this->assertSame(80.0, $result->getBounds($document->getElementById('owner'))[0]->height);
    }

    public function testAFormattingRootDoesNotClearFloatsOutsideItsOwnContext()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}.c::before{content:"";display:block;clear:left}</style><div style="float:left;width:8px;height:48px">F</div><div id="owner" class="c" style="display:flow-root"><p id="child" style="margin-top:16px">C</p></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $owner = $result->getBounds($document->getElementById('owner'))[0];
        $this->assertSame([8.0, 0.0, 152.0, 32.0], [$owner->x, $owner->y, $owner->width, $owner->height]);
        $this->assertSame(16.0, $result->getBounds($document->getElementById('child'))[0]->y);
    }

    #[DataProvider('provideClearerOrders')]
    public function testTheFirstMatchingClearerKeepsItsSourceOrder(string $first, string $second)
    {
        $document = \Dom\HTMLDocument::createFromString(
            '<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}</style>'
            .'<div id="left" style="float:left;width:8px;height:48px">L</div>'
            .'<div id="right" style="float:right;width:8px;height:80px">R</div><div id="owner"><div style="clear:'
            .$first
            .';margin-top:8px"></div><div style="clear:'
            .$second
            .'"></div><p id="child" style="margin-top:16px">C</p></div>',
        );
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $this->assertSame(0.0, $result->getBounds($document->getElementById('left'))[0]->y);
        $this->assertSame(0.0, $result->getBounds($document->getElementById('right'))[0]->y);
        $this->assertSame(96.0, $result->getBounds($document->getElementById('child'))[0]->y);
        $this->assertSame(112.0, $result->getBounds($document->getElementById('owner'))[0]->height);
    }

    public static function provideClearerOrders(): iterable
    {
        yield 'left then right' => ['left', 'right'];
        yield 'right then left' => ['right', 'left'];
    }

    #[DataProvider('provideEmptyOwners')]
    public function testAnOtherwiseEmptyOwnerRetainsUsedClearanceAndTrailingMargins(int $top, int $bottom, int $depth)
    {
        $content = '<div style="clear:left;margin-top:'.$top.'px;margin-bottom:'.$bottom.'px"></div>';
        for ($level = 0; $level < $depth; ++$level) {
            $content = '<section>'.$content.'</section>';
        }
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}</style><div id="float" style="float:left;width:8px;height:48px">F</div><div id="owner">'.$content.'</div><p id="child">C</p>');
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $this->assertSame(0.0, $result->getBounds($document->getElementById('float'))[0]->y);
        $this->assertSame(48.0 + $bottom, $result->getBounds($document->getElementById('owner'))[0]->height);
        $this->assertSame(48.0 + $bottom, $result->getBounds($document->getElementById('child'))[0]->y);
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideEmptyOwners(): iterable
    {
        foreach ([0, 1, 2] as $depth) {
            foreach ([[-16, 0], [0, 0], [16, 0], [0, -16], [0, 16]] as [$top, $bottom]) {
                yield $depth.' wrappers top '.$top.' bottom '.$bottom => [$top, $bottom, $depth];
            }
        }
    }

    #[DataProvider('providePreclearMargins')]
    public function testMarginsBeforeTheClearerRemainCollapsible(int $margin)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}</style><div id="float" style="float:left;width:8px;height:48px">F</div><div id="owner"><div style="margin-top:'.$margin.'px"></div><div style="clear:left"></div><p id="child" style="margin-top:16px">C</p></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $this->assertSame((float) $margin, $result->getBounds($document->getElementById('float'))[0]->y);
        $this->assertSame(80.0, $result->getBounds($document->getElementById('owner'))[0]->height);
        $this->assertSame(64.0 + $margin, $result->getBounds($document->getElementById('child'))[0]->y);
    }

    public static function providePreclearMargins(): iterable
    {
        yield 'positive' => [8];
        yield 'negative' => [-8];
    }

    #[DataProvider('provideTrailingMargins')]
    public function testANonemptyLastChildStillCollapsesItsBottomMargin(int $margin)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}</style><div id="float" style="float:left;width:8px;height:48px">F</div><div id="owner"><div style="clear:left"></div><p style="margin-bottom:'.$margin.'px">C</p></div><p id="after">D</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $this->assertSame(0.0, $result->getBounds($document->getElementById('float'))[0]->y);
        $this->assertSame(64.0, $result->getBounds($document->getElementById('owner'))[0]->height);
        $this->assertSame(64.0 + $margin, $result->getBounds($document->getElementById('after'))[0]->y);
    }

    public static function provideTrailingMargins(): iterable
    {
        yield 'positive' => [16];
        yield 'negative' => [-16];
    }

    public function testRemovingTheFloatRestoresNormalCollapseInTheSameSession()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}</style><div id="float" style="float:left;width:8px;height:48px">F</div><div id="owner"><div style="clear:left;margin-top:16px"></div></div><p id="after">C</p>', new RenderingContext(160, 160));
        $owner = $session->getDocument()->getElementById('owner');
        $after = $session->getDocument()->getElementById('after');
        $first = $session->render();
        $this->assertSame(48.0, $first->getBounds($owner)[0]->height);
        $this->assertSame(48.0, $first->getBounds($after)[0]->y);
        $session->getDocument()->getElementById('float')->remove();
        $session->setContext($session->getContext()->withViewport(200, 160));
        $second = $session->render();
        $this->assertSame(0.0, $second->getBounds($owner)[0]->height);
        $this->assertSame(16.0, $second->getBounds($after)[0]->y);
        $this->assertSame(48.0, $first->getBounds($owner)[0]->height, 'The retained earlier result stays immutable.');
    }

    public function testReusingTheLayoutEngineDoesNotReuseAUsedClearanceBoundary()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><main><div id="float">F</div><section id="owner"><div id="clear"></div></section><p id="after">C</p></main>');
        $float = new Box($document->getElementById('float'), 'block', ['float' => 'left', 'width' => '8px', 'height' => '48px'], [], 'F');
        $owner = new Box($document->getElementById('owner'), 'block', [], [new Box($document->getElementById('clear'), 'block', ['clear' => 'left'])]);
        $after = new Box($document->getElementById('after'), 'block', [], [], 'C');
        $style = ['font-size' => '16px', 'line-height' => '16px'];
        $engine = new LayoutEngine(new MonospaceTextMeasurer());
        $first = $engine->layout(new Box($document->querySelector('main'), 'block', $style, [$float, $owner, $after]), 160, 160);
        $second = $engine->layout(new Box($document->querySelector('main'), 'block', $style, [$owner, $after]), 200, 160);
        $this->assertSame(48.0, array_find($first->children, static fn ($fragment): bool => $fragment->node === $owner->node)->bounds->height);
        $this->assertSame(48.0, array_find($first->children, static fn ($fragment): bool => $fragment->node === $after->node)->bounds->y);
        $this->assertSame(0.0, array_find($second->children, static fn ($fragment): bool => $fragment->node === $owner->node)->bounds->height);
        $this->assertSame(0.0, array_find($second->children, static fn ($fragment): bool => $fragment->node === $after->node)->bounds->y);
    }

    public function testZeroClearanceSeparatesMarginsWithoutInflatingAnEmptyOwner()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}</style><div id="float" style="float:left;width:8px;height:0">F</div><div id="owner"><div style="clear:left;margin-top:16px"></div></div><p id="after">C</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $this->assertSame(0.0, $result->getBounds($document->getElementById('float'))[0]->y);
        $this->assertSame(0.0, $result->getBounds($document->getElementById('owner'))[0]->height);
        $this->assertSame(0.0, $result->getBounds($document->getElementById('after'))[0]->y);
    }

    public function testAnEmptyFormattingRootDoesNotInheritOutsideClearance()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}</style><div id="float" style="float:left;width:8px;height:48px">F</div><div id="owner" style="display:flow-root"><div style="clear:left;margin-top:16px"></div></div><p id="after">C</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $owner = $result->getBounds($document->getElementById('owner'))[0];
        $this->assertSame([8.0, 0.0, 152.0, 16.0], [$owner->x, $owner->y, $owner->width, $owner->height]);
        $this->assertSame(16.0, $result->getBounds($document->getElementById('after'))[0]->y);
        $this->assertSame(0.0, $result->getBounds($document->getElementById('float'))[0]->y);
    }

    public function testAFloatEndingBeforeTheHypotheticalClearerDoesNotSeparateMargins()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}#owner{margin-top:80px}#clear{clear:left}p{margin-top:-16px}</style><div style="height:1px"></div><div id="float" style="float:left;width:8px;height:48px">F</div><div id="owner"><div id="clear"></div><p id="p">C</p></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(300, 300));
        $this->assertSame([1.0, 65.0, 65.0, 65.0], \array_map(static fn (string $id): float => $result->getBounds($document->getElementById($id))[0]->y, ['float', 'owner', 'clear', 'p']));
        $this->assertSame(16.0, $result->getBounds($document->getElementById('owner'))[0]->height);
    }

    public static function provideMargins(): iterable
    {
        foreach ([-16, 0, 16, 32] as $margin) {
            yield 'direct '.$margin => [$margin, false];
            yield 'nested '.$margin => [$margin, true];
        }
    }
}
